<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Payments\CashPaymentListService;
use App\Services\Payments\CashPaymentService;
use Illuminate\Http\Request;

/** Finance records cash paid by people who registered online. */
class CashPaymentController extends Controller
{
    public function __construct(private CashPaymentService $cash) {}

    /** Finance > Cash Payments: every cash receipt for the event. */
    public function index(Request $request, CashPaymentListService $list)
    {
        return $list->index(get_logged_in_user_event_id(), $request->only(['search', 'from', 'to']));
    }

    public function export(Request $request, CashPaymentListService $list)
    {
        return $list->export(get_logged_in_user_event_id(), $request->only(['search', 'from', 'to']));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'stage_id' => 'required|integer',
            'amount' => 'required|numeric|min:0.01',
            'date_received' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:200',
        ], [], ['date_received' => 'date received']);

        $receipt = $this->cash->recordIndividual((int) $data['stage_id'], (float) $data['amount'], $data['date_received'], $data['note'] ?? null, get_logged_in_user_event_id());

        return back()->with('success', "Cash payment recorded. Receipt {$receipt}. An SMS has been sent to the registrant.");
    }

    public function storeBatch(Request $request)
    {
        $data = $request->validate([
            'batch_no' => 'required|alpha_num|max:30',
            'amounts' => 'required|array',
            'amounts.*' => 'nullable|numeric|min:0',
            'date_received' => 'required|date|before_or_equal:today',
            'note' => 'nullable|string|max:200',
        ], [], ['date_received' => 'date received']);

        $receipt = $this->cash->recordBatch((string) $data['batch_no'], $data['amounts'], $data['date_received'], $data['note'] ?? null, get_logged_in_user_event_id());

        return back()->with('success', "Batch cash payment recorded. Receipt {$receipt}. SMS sent to the members.");
    }

    public function void(Request $request, string $receipt)
    {
        $data = $request->validate(['reason' => 'required|string|max:200']);

        $count = $this->cash->voidCash($receipt, $data['reason'], get_logged_in_user_event_id());

        return back()->with('success', "Cash payment {$receipt} voided ({$count} ".\Illuminate\Support\Str::plural('row', $count).').');
    }
}
