<?php

namespace App\Services\Payments;

use App\Jobs\SmsNotificationJob;
use App\Models\Admin\OnlinePayment;
use App\Models\BatchLog;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cash paid by someone who registered online, recorded by finance.
 *
 * Saved in online_payments (payment_mode "cash") so balances, Finances,
 * Outstanding Balances, Payment History, the slip and room eligibility all
 * count it like any other payment. Each recording gets an app-issued receipt
 * number (CASH-26-0001...), shared by a batch's member rows, and the payer
 * gets an SMS.
 */
class CashPaymentService
{
    public const MODE = 'cash';

    /** Balance still owed by one person (fee - real payments). */
    public function balanceFor(RegistrantStage $stage, int $eventId): array
    {
        $record = Registrant::primaryFor($stage->id, $eventId);
        $fee = (float) ($record->total_fee ?? 0);
        $paid = (float) OnlinePayment::where('reg_id', $stage->id)->actualPayments()->sum('amount_paid');

        return ['record' => $record, 'fee' => $fee, 'paid' => $paid, 'balance' => max($fee - $paid, 0)];
    }

    /** @return string the receipt number */
    public function recordIndividual(int $stageId, float $amount, string $dateReceived, ?string $note, int $eventId): string
    {
        $stage = RegistrantStage::where(['id' => $stageId, 'event_id' => $eventId])->first();
        if (! $stage || ! Registrant::primaryFor($stageId, $eventId)) {
            throw ValidationException::withMessages(['registrant' => 'That registrant was not found for this event.']);
        }

        return $this->record([$stageId => $amount], $dateReceived, $note, $eventId, null);
    }

    /** @param array<int, float|string|null> $amounts stage id => amount (0/blank skips that member) */
    public function recordBatch(string $batchNo, array $amounts, string $dateReceived, ?string $note, int $eventId): string
    {
        $batch = BatchLog::where(['batch_no' => $batchNo, 'event_id' => $eventId])->first();
        if (! $batch) {
            throw ValidationException::withMessages(['batch_no' => 'That batch was not found for this event.']);
        }

        // Its own members and the already-registered people it includes.
        $memberIds = $batch->memberStageIds()->all();
        $amounts = collect($amounts)
            ->mapWithKeys(fn ($amount, $stageId) => [(int) $stageId => (float) $amount])
            ->filter(fn ($amount) => $amount > 0);

        if ($amounts->isEmpty()) {
            throw ValidationException::withMessages(['amounts' => 'Enter an amount for at least one member.']);
        }
        if ($amounts->keys()->diff($memberIds)->isNotEmpty()) {
            throw ValidationException::withMessages(['amounts' => 'Some of those people are not in this batch.']);
        }

        return $this->record($amounts->all(), $dateReceived, $note, $eventId, $batch);
    }

    private function record(array $amounts, string $dateReceived, ?string $note, int $eventId, ?BatchLog $batch): string
    {
        $date = Carbon::parse($dateReceived);
        if ($date->isAfter(today())) {
            throw ValidationException::withMessages(['date_received' => 'The date received cannot be in the future.']);
        }

        $stages = RegistrantStage::whereIn('id', array_keys($amounts))->get()->keyBy('id');
        $user = auth()->user();

        // One lock per event: receipt numbers stay unique and balances can't
        // be double-paid by two finance users at the same moment.
        [$receipt, $lines] = Cache::lock('cash-receipt:'.$eventId, 30)->block(10, function () use ($amounts, $stages, $eventId, $date, $note, $user, $batch) {
            return DB::transaction(function () use ($amounts, $stages, $eventId, $date, $note, $user, $batch) {
                $lines = [];
                foreach ($amounts as $stageId => $amount) {
                    $stage = $stages[$stageId];
                    $owed = $this->balanceFor($stage, $eventId);
                    if (! $owed['record']) {
                        throw ValidationException::withMessages(['amounts' => $this->name($stageId).' has not confirmed their registration yet.']);
                    }
                    if ($amount - $owed['balance'] > 0.009) {
                        throw ValidationException::withMessages(['amounts' => $this->name($stageId).': only GHS '.number_format($owed['balance'], 2).' is due.']);
                    }
                    $lines[$stageId] = $owed + ['amount' => round((float) $amount, 2)];
                }

                $receipt = $this->nextReceiptNumber($eventId, $date);

                foreach ($lines as $stageId => $line) {
                    OnlinePayment::create([
                        'reg_id' => $stageId,
                        'event_id' => $eventId,
                        'payment_mode' => self::MODE,
                        'transaction_no' => $receipt,
                        'payment_token' => $receipt,
                        'amount_to_pay' => $line['fee'],
                        'amount_paid' => $line['amount'],
                        'date_paid' => $date->toDateString(),
                        'comment' => mb_substr('Cash received by '.($user->name ?? 'finance').($note ? ' – '.$note : ''), 0, 250),
                        'approved' => 1,
                        'approved_at' => $date->toDateString(),
                        // A batch receipt stays with the batch, also for included people.
                        'batch_no' => $batch ? $batch->batch_no : ($stages[$stageId]->batch_no ?: null),
                        'event_total_fee' => $line['fee'],
                        'payment_status' => 1,
                    ]);
                }

                return [$receipt, $lines];
            });
        });

        activity('finance')
            ->causedBy($user)
            ->withProperties([
                'receipt' => $receipt,
                'amounts' => collect($lines)->map(fn ($l) => $l['amount'])->all(),
                'note' => $note,
            ])
            ->log('Cash payment recorded');

        (new PaymentRecorder)->allocateRoomsFor($stages->only(array_keys($lines))->values());
        $this->sendSms($receipt, $lines, $stages);

        return $receipt;
    }

    /** CASH-{yy}-0001, the next number for this event. Call under the event's lock. */
    private function nextReceiptNumber(int $eventId, Carbon $date): string
    {
        $last = OnlinePayment::where('event_id', $eventId)
            ->where('payment_mode', self::MODE)
            ->where('payment_token', 'like', 'CASH-%')
            ->pluck('payment_token')
            ->map(fn ($token) => (int) substr((string) $token, strrpos((string) $token, '-') + 1))
            ->max() ?? 0;

        return sprintf('CASH-%s-%04d', $date->format('y'), $last + 1);
    }

    /** One SMS per phone number: people sharing a phone (often a family) get one combined message. */
    private function sendSms(string $receipt, array $lines, $stages): void
    {
        $byPhone = collect($lines)->groupBy(fn ($line, $stageId) => (string) $stages[$stageId]->phone_number, true);

        foreach ($byPhone as $phone => $group) {
            if ($phone === '') {
                continue;
            }

            $parts = $group->map(function ($line, $stageId) {
                $name = $this->name($stageId);
                $regNo = $line['record']->registration_no;
                $balance = max($line['balance'] - $line['amount'], 0);

                return 'GHS '.number_format($line['amount'], 2)." for {$name} ({$regNo}), balance GHS ".number_format($balance, 2);
            });

            $msg = 'TAC-GH: Cash payment received: '.$parts->implode('; ').". Receipt {$receipt}. Thank you.";

            SmsNotificationJob::dispatch($phone, $msg, (int) $group->keys()->first());
        }
    }

    private function name(int $stageId): string
    {
        return trim(preg_replace('/\s+/', ' ', (string) event_registrant_name($stageId)));
    }

    /** Undo a cash recording made in error (cash rows only). */
    public function voidCash(string $receipt, string $reason, int $eventId): int
    {
        $rows = OnlinePayment::where(['event_id' => $eventId, 'payment_mode' => self::MODE, 'payment_token' => $receipt])->get();
        if ($rows->isEmpty()) {
            throw ValidationException::withMessages(['receipt' => "No cash payment {$receipt} in this event."]);
        }

        DB::transaction(fn () => OnlinePayment::whereIn('id', $rows->pluck('id'))->delete());

        activity('finance')
            ->causedBy(auth()->user())
            ->withProperties([
                'receipt' => $receipt,
                'reason' => $reason,
                'amounts' => $rows->mapWithKeys(fn ($r) => [$r->reg_id => (float) $r->amount_paid])->all(),
            ])
            ->log('Cash payment voided');

        return $rows->count();
    }
}
