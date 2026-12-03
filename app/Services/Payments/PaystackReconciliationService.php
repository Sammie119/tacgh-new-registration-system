<?php

namespace App\Services\Payments;

use App\Helpers\PayStackPayment;
use App\Models\Admin\Dropdown;
use App\Models\Admin\Event;
use App\Models\Admin\OnlinePayment;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Spatie\Activitylog\Models\Activity;

/**
 * Compares what Paystack received with what the app recorded, for the
 * active event and a date range. Read-only apart from filling in missing
 * Paystack references on payments it can match by transaction id.
 */
class PaystackReconciliationService
{
    /** Only this app's checkouts (see PaymentService::makePayment). */
    public const REFERENCE_PREFIX = 'APOSA-';

    private const MAX_PAGES = 50; // 5,000 transactions

    public function build(int $eventId, ?string $from, ?string $to): array
    {
        [$from, $to] = $this->range($eventId, $from, $to);

        $paystack = $this->paystackTransactions($from, $to);           // id => tx
        $references = $paystack->pluck('reference');
        $attempts = PaymentAttempt::whereIn('reference', $references)->get()->keyBy('reference');

        // Our recorded online payments for the event in the range (real money only).
        $recorded = OnlinePayment::where('event_id', $eventId)->actualPayments()
            ->where('amount_paid', '>', 0)
            ->whereBetween('date_paid', [$from->toDateString(), $to->toDateString()])
            ->get();
        // ...plus any row recorded for a Paystack transaction in the range, whatever its date.
        $byToken = OnlinePayment::whereIn('payment_token', $paystack->keys()->map(fn ($id) => (string) $id))
            ->get()->groupBy(fn ($p) => (string) $p->payment_token);

        $this->backfillReferences($paystack, $byToken);

        // Paystack transactions that belong to this event: via an attempt, or via recorded rows.
        $eventTx = $paystack->filter(function ($tx) use ($attempts, $byToken, $eventId) {
            $attempt = $attempts->get($tx['reference']);
            if ($attempt) {
                return (int) $attempt->event_id === $eventId;
            }
            $rows = $byToken->get((string) $tx['id']);

            return $rows ? $rows->contains(fn ($p) => (int) $p->event_id === $eventId) : true; // unknown: show it
        });

        // 1. Paid on Paystack, not recorded.
        $notRecorded = $eventTx->filter(fn ($tx) => ! $byToken->has((string) $tx['id']))->values()
            ->map(fn ($tx) => $this->txRow($tx, $attempts->get($tx['reference'])));

        // 2. Recorded, not found on Paystack (excluding cash and logged manual corrections).
        $corrections = Activity::where('description', 'Online payment correction recorded')
            ->where('subject_type', OnlinePayment::class)->pluck('subject_id');
        $paystackIds = $paystack->keys()->map(fn ($id) => (string) $id);
        $notOnPaystack = $recorded->filter(fn ($p) => $p->payment_mode !== CashPaymentService::MODE
            && ! $paystackIds->contains((string) $p->payment_token) && ! $corrections->contains($p->id))->values();

        // 3. Amount differs: Paystack's amount vs what we recorded for that transaction.
        $amountDiffers = $eventTx->filter(function ($tx) use ($byToken) {
            $rows = $byToken->get((string) $tx['id']);

            return $rows && abs($rows->sum('amount_paid') - $tx['amount'] / 100) > 0.009;
        })->values()->map(fn ($tx) => $this->txRow($tx, $attempts->get($tx['reference'])) + [
            'recorded' => (float) $byToken->get((string) $tx['id'])->sum('amount_paid'),
        ]);

        // 4. Overpaid: paid more than their fee (e.g. paid twice from two attempts).
        $overpaid = $this->overpaid($eventId);

        // 5. Unfinished attempts.
        $unfinished = PaymentAttempt::where('event_id', $eventId)
            ->whereIn('status', [PaymentAttempt::PENDING, PaymentAttempt::ABANDONED, PaymentAttempt::EXPIRED])
            ->selectRaw('status, COUNT(*) as c, SUM(amount) as amount')->groupBy('status')->get()->keyBy('status');

        $names = $this->names($notOnPaystack->pluck('reg_id')->merge($overpaid->pluck('stage_id')), $eventId);

        return [
            'from' => $from, 'to' => $to,
            'paystack_count' => $eventTx->count(),
            'paystack_total' => $eventTx->sum(fn ($tx) => $tx['amount'] / 100),
            'not_recorded' => $notRecorded,
            'not_on_paystack' => $notOnPaystack,
            'amount_differs' => $amountDiffers,
            'overpaid' => $overpaid,
            'unfinished' => $unfinished,
            'names' => $names,
        ];
    }

    /** Default range: from the event's first payment/attempt (or 3 months before it starts) to today. */
    private function range(int $eventId, ?string $from, ?string $to): array
    {
        $firstPayment = OnlinePayment::where('event_id', $eventId)->min('date_paid');
        $firstAttempt = PaymentAttempt::where('event_id', $eventId)->min('created_at');
        $eventStart = Event::find($eventId)?->start_date;
        $defaultFrom = collect([$firstPayment, $firstAttempt])->filter()->map(fn ($d) => Carbon::parse($d))->min()
            ?? ($eventStart ? Carbon::parse($eventStart)->subMonths(3) : now()->subMonths(3));

        return [
            ($from ? Carbon::parse($from) : $defaultFrom)->startOfDay(),
            ($to ? Carbon::parse($to) : now())->endOfDay(),
        ];
    }

    /** Successful transactions from Paystack in the range, this app's only, keyed by Paystack id. */
    private function paystackTransactions(Carbon $from, Carbon $to): Collection
    {
        $client = new PayStackPayment;
        $all = collect();
        $page = 1;

        do {
            $reply = $client->listTransactions([
                'status' => 'success', 'perPage' => 100, 'page' => $page,
                'from' => $from->toDateString(), 'to' => $to->copy()->addDay()->toDateString(),
            ]);
            $all = $all->merge($reply['data'] ?? []);
            $pageCount = (int) ($reply['meta']['pageCount'] ?? 1);
            $page++;
        } while ($page <= $pageCount && $page <= self::MAX_PAGES);

        return $all
            ->filter(fn ($tx) => str_starts_with((string) ($tx['reference'] ?? ''), self::REFERENCE_PREFIX))
            ->keyBy(fn ($tx) => (string) $tx['id']);
    }

    /** Older payments were stored without the Paystack reference; fill it in where the transaction id matches. */
    private function backfillReferences(Collection $paystack, Collection $byToken): void
    {
        foreach ($byToken as $token => $rows) {
            $reference = $paystack->get($token)['reference'] ?? null;
            if ($reference) {
                OnlinePayment::whereIn('id', $rows->whereNull('paystack_reference')->pluck('id'))->update(['paystack_reference' => $reference]);
            }
        }
    }

    private function txRow(array $tx, ?PaymentAttempt $attempt): array
    {
        $metadata = is_array($tx['metadata'] ?? null) ? $tx['metadata'] : (json_decode((string) ($tx['metadata'] ?? ''), true) ?: []);

        return [
            'id' => (string) $tx['id'],
            'reference' => $tx['reference'],
            'amount' => $tx['amount'] / 100,
            'paid_at' => isset($tx['paid_at']) ? Carbon::parse($tx['paid_at']) : null,
            'channel' => $tx['channel'] ?? '',
            'name' => $metadata['name'] ?? '',
            'phone' => $metadata['phone'] ?? '',
            'email' => $tx['customer']['email'] ?? '',
            'attempt' => $attempt,
        ];
    }

    private function overpaid(int $eventId): Collection
    {
        $fees = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))->pluck('total_fee', 'stage_id');
        $paid = OnlinePayment::where('event_id', $eventId)->actualPayments()
            ->selectRaw('reg_id, SUM(amount_paid) as paid')->groupBy('reg_id')->pluck('paid', 'reg_id');

        return $paid->filter(fn ($amount, $stageId) => $fees->has($stageId) && (float) $amount - (float) $fees[$stageId] > 0.009)
            ->map(fn ($amount, $stageId) => ['stage_id' => (int) $stageId, 'fee' => (float) $fees[$stageId], 'paid' => (float) $amount, 'over' => (float) $amount - (float) $fees[$stageId]])
            ->values();
    }

    private function names(Collection $stageIds, int $eventId): array
    {
        $stages = RegistrantStage::whereIn('id', $stageIds->filter()->unique())->get();
        $titles = Dropdown::whereIn('id', $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');
        $regNos = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))->whereIn('stage_id', $stages->pluck('id'))->pluck('registration_no', 'stage_id');

        return $stages->mapWithKeys(fn ($s) => [$s->id => [
            'name' => strtoupper(trim(preg_replace('/\s+/', ' ', title_names($s->title, $titles).' '.$s->first_name.' '.$s->other_names.' '.$s->surname))),
            'reg_no' => $regNos[$s->id] ?? '',
        ]])->all();
    }
}
