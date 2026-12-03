<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Follow up Paystack checkouts nobody heard back about. Optional: the
        // site already does this from its own traffic (PendingPaymentSweeper,
        // config/payments.php), so no cron is required. If a cron running
        // `php artisan schedule:run` is ever added, this shares the same lock.
        $schedule->command('payments:check-pending')->everyFifteenMinutes()->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
