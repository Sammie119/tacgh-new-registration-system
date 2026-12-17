<?php

namespace App\Services\Payments;

use App\Helpers\Utils;
use App\Models\Admin\OnlinePayment;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use App\Pipelines\Registration\RoomAllocationPipe;
use App\Services\Admin\PaymentService;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * The one place a Paystack-confirmed payment is recorded - from the
 * webhook, the registrant returning to the site, the scheduled check, or
 * finance's "Record now". Recording is idempotent: the same Paystack
 * transaction is recorded once however many of those arrive.
 */
class PaymentRecorder
{
    public const RECORDED = 'recorded';

    public const ALREADY_RECORDED = 'already_recorded';

    public const UNKNOWN = 'unknown'; // no attempt and no context - can't tell who paid

    /**
     * @param  array  $tx  Paystack's transaction ("data" of verify / webhook)
     * @param  array|null  $legacyContext  for checkouts started before attempts existed: the
     *                                     page's own context (registrant/confirmed_registrant, or batch)
     */
    public function recordSuccess(array $tx, ?array $legacyContext = null, ?array $response = null): string
    {
        $reference = (string) ($tx['reference'] ?? '');
        $transactionId = (string) ($tx['id'] ?? '');
        $attempt = $reference !== '' ? PaymentAttempt::where('reference', $reference)->first() : null;

        if (! $attempt && ! $legacyContext) {
            Log::warning('Paystack payment with no matching attempt', ['reference' => $reference, 'id' => $transactionId]);

            return self::UNKNOWN;
        }

        try {
            return Cache::lock('payment-token:'.$transactionId, 30)->block(10, function () use ($tx, $attempt, $legacyContext, $response, $transactionId) {
                if (OnlinePayment::where('payment_token', $transactionId)->exists()) {
                    $this->markPaid($attempt, $tx);

                    return self::ALREADY_RECORDED;
                }

                $context = $attempt ? $this->contextFor($attempt) : $legacyContext;
                if (! $context) {
                    return self::UNKNOWN;
                }

                DB::transaction(function () use ($context, $tx, $attempt, $response) {
                    (new PaymentService)->paymentReceipt(
                        $context,
                        $tx,
                        $response ?? ['status' => true, 'message' => 'Verification successful'],
                        $attempt?->allocation
                    );
                    $this->markPaid($attempt, $tx);
                });

                $this->allocateRooms($context);

                return self::RECORDED;
            });
        } catch (LockTimeoutException) {
            // Another request is recording this exact transaction right now.
            return self::ALREADY_RECORDED;
        }
    }

    /** The data PaymentService::paymentReceipt() expects, rebuilt from the attempt (no session needed). */
    private function contextFor(PaymentAttempt $attempt): ?array
    {
        if ($attempt->isBatch()) {
            $batchLog = $attempt->batchLog;

            // Its own members and the already-registered people it includes.
            return $batchLog ? ['batch' => $batchLog->memberStages(), 'batch_no' => $batchLog->batch_no] : null;
        }

        $stage = $attempt->stage;
        $record = $stage ? Registrant::primaryFor($stage->id, $attempt->event_id) : null;
        if (! $stage || ! $record) {
            Log::warning('Paystack payment for a registrant with no registration record', ['reference' => $attempt->reference]);

            return null;
        }

        return ['registrant' => $stage, 'confirmed_registrant' => $record];
    }

    private function markPaid(?PaymentAttempt $attempt, array $tx): void
    {
        if (! $attempt || $attempt->status === PaymentAttempt::PAID) {
            return;
        }

        // Paid wins over abandoned/expired: money received always counts.
        $attempt->update([
            'status' => PaymentAttempt::PAID,
            'paystack_status' => $tx['status'] ?? 'success',
            'paid_amount' => isset($tx['amount']) ? $tx['amount'] / 100 : null,
            'paystack_transaction_id' => (string) ($tx['id'] ?? ''),
            'paid_at' => isset($tx['paid_at']) ? date('Y-m-d H:i:s', strtotime($tx['paid_at'])) : now(),
            'last_checked_at' => now(),
            'failure_reason' => null,
        ]);
    }

    /** Same rules as before: place anyone now paid in full or cleared (RoomAllocationPipe decides the rest). */
    private function allocateRooms(array $context): void
    {
        $this->allocateRoomsFor(isset($context['batch']) ? collect($context['batch']) : collect([$context['registrant']]));
    }

    /** Also used after cash payments (CashPaymentService). */
    public function allocateRoomsFor($stages): void
    {

        foreach ($stages as $stage) {
            $stage = $stage instanceof RegistrantStage ? $stage : RegistrantStage::find($stage['id'] ?? 0);
            // Batch members are never placed on payment: an admin places a
            // whole batch together from Batch Room Allocation instead.
            if (! $stage || (int) $stage->batch_no !== 0) {
                continue;
            }
            $record = Registrant::primaryFor($stage->id, $stage->event_id);
            if (! $record) {
                continue;
            }

            $paid = OnlinePayment::where('reg_id', $stage->id)->sum('amount_paid');
            $approved = OnlinePayment::where('reg_id', $stage->id)->max('approved');

            if (Utils::isEligibleForRoomAllocation($record->total_fee, $paid, $approved)) {
                (new RoomAllocationPipe)->autoRoomAllocation(['registrant' => $stage, 'confirmed_registrant' => $record]);
            }
        }
    }
}
