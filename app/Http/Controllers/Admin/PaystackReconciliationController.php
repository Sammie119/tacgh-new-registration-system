<?php

namespace App\Http\Controllers\Admin;

use App\Exceptions\PaystackException;
use App\Exports\RowsExport;
use App\Helpers\PayStackPayment;
use App\Http\Controllers\Controller;
use App\Models\PaymentAttempt;
use App\Services\Payments\PaymentRecorder;
use App\Services\Payments\PaystackReconciliationService;
use Illuminate\Http\Request;
use Maatwebsite\Excel\Facades\Excel;

class PaystackReconciliationController extends Controller
{
    public function __construct(private PaystackReconciliationService $service) {}

    public function index(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        try {
            $data = $this->service->build(get_logged_in_user_event_id(), $request->get('from'), $request->get('to'));
        } catch (PaystackException $e) {
            return view('admin.finance.paystack_reconciliation', ['error' => $e->getMessage(), 'from' => null, 'to' => null]);
        }

        return view('admin.finance.paystack_reconciliation', $data);
    }

    public function export(Request $request)
    {
        $request->validate(['from' => 'nullable|date', 'to' => 'nullable|date']);

        try {
            $d = $this->service->build(get_logged_in_user_event_id(), $request->get('from'), $request->get('to'));
        } catch (PaystackException $e) {
            return back()->with('error', "Couldn't reach Paystack: {$e->getMessage()}");
        }

        $rows = [];
        foreach ($d['not_recorded'] as $tx) {
            $rows[] = ['Paid on Paystack, not recorded', $tx['reference'], $tx['id'], $tx['name'] ?: $tx['email'], $tx['amount'], null, $tx['paid_at']?->format('Y-m-d H:i'), $tx['attempt'] ? 'Attempt '.$tx['attempt']->status : 'No attempt'];
        }
        foreach ($d['not_on_paystack'] as $p) {
            $rows[] = ['Recorded, not found on Paystack', $p->paystack_reference, $p->payment_token, $d['names'][$p->reg_id]['name'] ?? '', null, (float) $p->amount_paid, $p->date_paid, $p->payment_mode];
        }
        foreach ($d['amount_differs'] as $tx) {
            $rows[] = ['Amount differs', $tx['reference'], $tx['id'], $tx['name'] ?: $tx['email'], $tx['amount'], $tx['recorded'], $tx['paid_at']?->format('Y-m-d H:i'), ''];
        }
        foreach ($d['overpaid'] as $o) {
            $rows[] = ['Overpaid', '', '', ($d['names'][$o['stage_id']]['name'] ?? '').' '.($d['names'][$o['stage_id']]['reg_no'] ?? ''), $o['fee'], $o['paid'], '', 'Over by '.number_format($o['over'], 2)];
        }

        return Excel::download(
            new RowsExport(['Section', 'Paystack Reference', 'Paystack Transaction ID', 'Payer', 'Paystack / Fee (GHS)', 'Recorded / Paid (GHS)', 'Date', 'Note'], $rows),
            'paystack-reconciliation-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    /** "Record now" for a Paystack payment the app never recorded. */
    public function record(Request $request)
    {
        $reference = (string) $request->validate(['reference' => 'required|string|max:100'])['reference'];

        $attempt = PaymentAttempt::where('reference', $reference)->first();
        if (! $attempt || (int) $attempt->event_id !== get_logged_in_user_event_id()) {
            return back()->with('error', "No payment attempt for {$reference} in this event, so the app can't tell who paid. Record it with Confirm Payment instead.");
        }

        try {
            $reply = (new PayStackPayment)->verifyTransaction($reference);
        } catch (PaystackException $e) {
            return back()->with('error', "Couldn't confirm {$reference} with Paystack: {$e->getMessage()}");
        }

        if (($reply['data']['status'] ?? null) !== 'success') {
            return back()->with('error', "Paystack says {$reference} is ".($reply['data']['status'] ?? 'not paid').', so it was not recorded.');
        }

        $outcome = (new PaymentRecorder)->recordSuccess($reply['data'], null, $reply);

        return back()->with('success', $outcome === PaymentRecorder::RECORDED
            ? "Recorded {$reference}: GHS ".number_format($reply['data']['amount'] / 100, 2).'.'
            : "{$reference} was already recorded.");
    }
}
