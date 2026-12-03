<?php

namespace App\Console\Commands;

use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentAttemptChecker;
use Illuminate\Console\Command;

/** Follow up checkouts nobody heard back about. Scheduled every 15 minutes. */
class CheckPendingPayments extends Command
{
    protected $signature = 'payments:check-pending {--minutes=30 : Only attempts started at least this long ago}';

    protected $description = 'Ask Paystack about pending payment attempts: record paid ones, mark abandoned/failed, expire after a day';

    public function handle(PaymentAttemptChecker $checker): int
    {
        $attempts = PaymentAttempt::where('status', PaymentAttempt::PENDING)
            ->where('created_at', '<=', now()->subMinutes((int) $this->option('minutes')))
            ->orderBy('id')
            ->get();

        $results = $attempts->map(fn ($attempt) => $checker->check($attempt))->countBy();

        $this->info("Checked {$attempts->count()} pending attempt(s): ".($results->isEmpty() ? 'nothing to do' : $results->map(fn ($n, $s) => "{$n} {$s}")->implode(', ')).'.');

        return self::SUCCESS;
    }
}
