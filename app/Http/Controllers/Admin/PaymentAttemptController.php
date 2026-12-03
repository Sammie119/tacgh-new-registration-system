<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentAttemptChecker;
use App\Services\Payments\PaymentAttemptService;
use Illuminate\Http\Request;

class PaymentAttemptController extends Controller
{
    public function __construct(private PaymentAttemptService $service) {}

    public function index(Request $request)
    {
        return $this->service->index(get_logged_in_user_event_id(), $request->only(['status', 'search', 'from', 'to']));
    }

    public function export(Request $request)
    {
        return $this->service->export(get_logged_in_user_event_id(), $request->only(['status', 'search', 'from', 'to']));
    }

    /** "Check with Paystack now" for one attempt. */
    public function check(PaymentAttempt $attempt, PaymentAttemptChecker $checker)
    {
        abort_unless((int) $attempt->event_id === get_logged_in_user_event_id(), 404);

        if ($attempt->status === PaymentAttempt::PAID) {
            return back()->with('success', "{$attempt->reference} is already recorded as paid.");
        }

        $status = $checker->check($attempt);

        return back()->with('success', "{$attempt->reference}: Paystack says ".($attempt->fresh()->paystack_status ?: 'no payment yet').' – now '.(PaymentAttempt::STATUSES[$status] ?? $status).'.');
    }
}
