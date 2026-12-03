<?php

return [
    /*
    | Follow up pending Paystack checkouts from the site's own traffic, so no
    | server cron is needed: after a page has been sent, at most once every
    | `sweep_minutes`, up to `sweep_batch` pending attempts are checked with
    | Paystack (App\Services\Payments\PendingPaymentSweeper).
    */
    'web_sweep' => (bool) env('PAYMENTS_WEB_SWEEP', true),
    'sweep_minutes' => (int) env('PAYMENTS_SWEEP_MINUTES', 15),
    'sweep_batch' => (int) env('PAYMENTS_SWEEP_BATCH', 10),

    // Only attempts at least this old are followed up (gives the webhook time to arrive).
    'pending_after_minutes' => 30,
];
