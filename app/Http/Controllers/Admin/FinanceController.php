<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\FinanceService;
use Illuminate\Http\Request;

class FinanceController extends Controller
{
    private FinanceService $financeService;

    public function __construct(FinanceService $financeService)
    {
        $this->financeService = $financeService;
    }

    public function index(Request $request)
    {
        return $this->financeService->index(get_logged_in_user_event_id(), $request->get('search'), $request->get('status'));
    }

    public function export(Request $request)
    {
        return $this->financeService->export(get_logged_in_user_event_id(), $request->get('search'), $request->get('status'));
    }

    public function outstandingBalances(Request $request)
    {
        return $this->financeService->outstandingBalances(get_logged_in_user_event_id(), $request->get('search'));
    }

    public function financialClearance(Request $request)
    {
        return $this->financeService->financialClearance($request->all());
    }

    /** Finances > No fee > Clear all. */
    public function clearAllNoFee(Request $request)
    {
        $data = $request->validate(['comment' => 'nullable|string|max:200']);
        $count = $this->financeService->clearAllNoFee(get_logged_in_user_event_id(), $data['comment'] ?? null);

        return back()->with('success', $count
            ? "Cleared {$count} no-fee ".\Illuminate\Support\Str::plural('registrant', $count).'. Assign their rooms from Room Allocation / Batch Room Allocation.'
            : 'Every no-fee registrant is already cleared.');
    }

    public function financialEntryIndex()
    {
        return $this->financeService->financialEntryIndex();
    }

    public function financialEntry(Request $request)
    {
        $request->validate([
            'entry_type' => 'required|in:Income,Expense',
            'transaction_type' => 'required|exists:lookups,id',
            'description' => 'required|max:255|string',
            'transaction_date' => 'required|date',
            'amount' => 'required|numeric|min:0.01',
        ]);

        return $this->financeService->financialEntry($request->all());
    }

    public function financialEntryUpdate(Request $request)
    {
        $request->validate([
            'entry_type' => 'required|in:Income,Expense',
            'transaction_type' => 'required|exists:lookups,id',
            'description' => 'required|max:255|string',
            'transaction_date' => 'required|date',
            'amount' => 'required|numeric|min:0.01',
        ]);

        return $this->financeService->financialEntryUpdate($request->all());
    }

    public function financialReport(Request $request)
    {
        return $this->financeService->financialReport($request->all());
    }

    public function printFinancialReport($report)
    {
        $request['report'] = $report;

        return $this->financeService->printFinancialReport($request);
    }

    public static function financialEntryDelete($id)
    {
        return FinanceService::financialEntryDelete($id);
    }

    public function onlinePaymentCorrectionStore(Request $request)
    {
        $request->validate([
            'registration_no' => 'required',
            'payment_mode' => 'required',
            'transaction_no' => 'required',
            'amount_paid' => 'required',
            'date_paid' => 'required|date',
        ]);

        return $this->financeService->onlinePaymentCorrectionStore($request->all());
    }

    public function checkPaymentConfirmation(Request $request)
    {
        return $this->financeService->checkPaymentConfirmation($request->all());
    }
}
