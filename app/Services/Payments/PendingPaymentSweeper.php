<?php

namespace App\Services\Payments;

use App\Models\PaymentAttempt;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Follows up pending Paystack checkouts without a cron job: runs after a
 * page has been sent (AppServiceProvider), at most once per window, a small
 * batch at a time. `payments:check-pending` uses the same sweep and lock.
 */
class PendingPaymentSweeper
{
    private const DUE_KEY = 'payments:sweep-due';

    private const LOCK_KEY = 'payments:sweep';

    /** From web traffic: only if the window has passed. Never throws. */
    public function runIfDue(): void
    {
        $minutes = max(1, (int) config('payments.sweep_minutes', 15));

        // Atomic: only the first request in each window gets past this line.
        if (! Cache::add(self::DUE_KEY, now()->timestamp, now()->addMinutes($minutes))) {
            return;
        }

        try {
            if (function_exists('set_time_limit')) {
                @set_time_limit(60);
            }
            $this->sweep((int) config('payments.sweep_batch', 10), 15);
        } catch (\Throwable $e) {
            Log::warning('Pending payment sweep failed', ['error' => $e->getMessage()]);
        }
    }

    /**
     * Check pending attempts old enough to have missed their webhook.
     *
     * @return array<string, int>|null outcome counts, or null if another sweep is running
     */
    public function sweep(?int $limit = null, int $timeout = 30): ?array
    {
        return Cache::lock(self::LOCK_KEY, 120)->get(function () use ($limit, $timeout) {
            $checker = new PaymentAttemptChecker($timeout);

            return PaymentAttempt::where('status', PaymentAttempt::PENDING)
                ->where('created_at', '<=', now()->subMinutes((int) config('payments.pending_after_minutes', 30)))
                ->orderBy('id')
                ->when($limit, fn ($q) => $q->limit($limit))
                ->get()
                ->map(fn ($attempt) => $checker->check($attempt))
                ->countBy()
                ->all();
        }) ?: ($this->isLocked() ? null : []);
    }

    private function isLocked(): bool
    {
        $lock = Cache::lock(self::LOCK_KEY, 1);
        if ($lock->get()) {
            $lock->release();

            return false;
        }

        return true;
    }
}
