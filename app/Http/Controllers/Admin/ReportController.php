<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\Admin\ReportService;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    private ReportService $reportService;

    public function __construct(ReportService $reportService)
    {
        $this->reportService = $reportService;
    }

    public function demographics()
    {
        return $this->reportService->demographics(get_logged_in_user_event_id());
    }

    /** The registrants behind one count on the Demographics report (modal body). */
    public function demographicRegistrants(Request $request)
    {
        return view('admin.reports.demographic_registrants', $this->demographicRegistrantsData($request));
    }

    /** The same list as a page to print; ?search= narrows it like the modal's search box. */
    public function printDemographicRegistrants(Request $request)
    {
        $data = $this->demographicRegistrantsData($request);
        $data['search'] = trim((string) $request->query('search'));
        if ($data['search'] !== '') {
            $data['rows'] = $data['rows']->filter(fn ($row) => self::matches($row, $data['search']))->values();
        }

        return view('admin.reports.demographic_registrants_print', $data);
    }

    private function demographicRegistrantsData(Request $request): array
    {
        $request->validate(['category' => 'required|string', 'value' => 'required|string']);

        return $this->reportService->demographicRegistrants(get_logged_in_user_event_id(), $request->query('category'), $request->query('value'));
    }

    /**
     * Name contains the text, or the phone contains its digits (spaces, + and
     * a leading 0 ignored, so 0244… finds +233244…). Same rule as the modal's search box.
     */
    private static function matches(object $row, string $search): bool
    {
        $digits = ltrim(preg_replace('/\D/', '', $search), '0');

        return str_contains(mb_strtolower($row->name), mb_strtolower($search))
            || ($digits !== '' && str_contains(preg_replace('/\D/', '', (string) $row->phone), $digits));
    }

    public function tokens(Request $request)
    {
        $activeTab = 'individual';
        if ($request->filled('batch_search') || $request->filled('batch_page')) {
            $activeTab = 'batch';
        } elseif ($request->filled('member_search') || $request->filled('member_page')) {
            $activeTab = 'member';
        }

        return $this->reportService->tokens(
            get_logged_in_user_event_id(),
            $request->input('individual_search'),
            $request->input('batch_search'),
            $request->input('member_search'),
        )->with('active_tab', $activeTab);
    }
}
