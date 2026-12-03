<?php

namespace App\Console\Commands;

use App\Services\Payments\PendingPaymentSweeper;
use Illuminate\Console\Command;

/**
 * Follow up checkouts nobody heard back about. Not required: the site does
 * this itself from its own traffic (PendingPaymentSweeper). Useful to run by
 * hand, or from a cron if one is ever added.
 */
class CheckPendingPayments extends Command
{
    protected $signature = 'payments:check-pending';

    protected $description = 'Ask Paystack about pending payment attempts: record paid ones, mark abandoned/failed, expire after a day';

    public function handle(PendingPaymentSweeper $sweeper): int
    {
        $results = $sweeper->sweep();

        if ($results === null) {
            $this->warn('Another check is already running.');

            return self::SUCCESS;
        }

        $checked = array_sum($results);
        $this->info("Checked {$checked} pending attempt(s): ".($checked ? collect($results)->map(fn ($n, $s) => "{$n} {$s}")->implode(', ') : 'nothing to do').'.');

        return self::SUCCESS;
    }
}
