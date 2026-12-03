<?php

namespace App\Services\Payments;

use App\Exceptions\PaystackException;
use App\Helpers\PayStackPayment;
use App\Models\PaymentAttempt;

/**
 * Asks Paystack what happened to a checkout: record it if it was paid
 * (catches missed webhooks), mark it abandoned/failed, or expire it after
 * a day. Used by `payments:check-pending` and finance's "Check now".
 */
class PaymentAttemptChecker
{
    public const EXPIRE_AFTER_HOURS = 24;

    public function __construct(private int $timeout = 30) {}

    public function check(PaymentAttempt $attempt): string
    {
        try {
            $reply = (new PayStackPayment($this->timeout))->verifyTransaction($attempt->reference);
        } catch (PaystackException $e) {
            // Usually "Transaction reference not found": the checkout page
            // was never opened. Keep waiting until it expires.
            return $this->stillWaiting($attempt, null, $e->getMessage());
        }

        $tx = $reply['data'] ?? [];
        $paystackStatus = (string) ($tx['status'] ?? '');

        if ($paystackStatus === 'success') {
            (new PaymentRecorder)->recordSuccess($tx, null, $reply);

            return PaymentAttempt::PAID;
        }

        if (in_array($paystackStatus, ['abandoned', 'failed', 'reversed'], true)) {
            $status = $paystackStatus === 'abandoned' ? PaymentAttempt::ABANDONED : PaymentAttempt::FAILED;
            $attempt->update([
                'status' => $status,
                'paystack_status' => $paystackStatus,
                'last_checked_at' => now(),
                'failure_reason' => $tx['gateway_response'] ?? null,
            ]);

            return $status;
        }

        // ongoing / pending / processing / queued
        return $this->stillWaiting($attempt, $paystackStatus ?: null, null);
    }

    private function stillWaiting(PaymentAttempt $attempt, ?string $paystackStatus, ?string $note): string
    {
        $expired = $attempt->created_at->lte(now()->subHours(self::EXPIRE_AFTER_HOURS));

        $attempt->update([
            'status' => $expired ? PaymentAttempt::EXPIRED : PaymentAttempt::PENDING,
            'paystack_status' => $paystackStatus ?? $attempt->paystack_status,
            'last_checked_at' => now(),
            'failure_reason' => $note,
        ]);

        return $attempt->status;
    }
}
