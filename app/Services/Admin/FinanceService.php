<?php

namespace App\Services\Admin;

use App\Exports\RowsExport;
use App\Models\Admin\Dropdown;
use App\Models\Admin\OnlinePayment;
use App\Models\FinancialEpisode;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\DB;
use Maatwebsite\Excel\Facades\Excel;

class FinanceService
{
    /** Tabs on the Finances page, in display order. */
    public const STATUS_FILTERS = [
        'all' => 'All',
        'unpaid' => 'Not Paid',
        'partial' => 'Part-paid',
        'paid' => 'Fully Paid',
        'approved' => 'Approved',
    ];

    public function index($id, ?string $search = null, ?string $status = null)
    {
        // One row per confirmed registrant with a fee to pay - including
        // those who have not paid anything yet, so finance can review them
        // and grant clearance. approved is included via MAX() as a summary
        // value: financialClearance() always updates every row for a
        // reg_id together, so they're already uniform whenever this is read.
        $status = array_key_exists((string) $status, self::STATUS_FILTERS) ? $status : 'all';

        $totals = OnlinePayment::where('event_id', $id)
            ->selectRaw('reg_id, SUM(amount_paid) as amount_paid, MAX(approved) as approved')
            ->groupBy('reg_id')
            ->get()
            ->keyBy('reg_id');

        $query = $this->financeRows($id, $search)
            ->select('registrants_stage.*')
            ->with('stage:id,stage_id,registration_no,total_fee')
            ->orderByDesc('registrants_stage.id');

        $this->applyStatusFilter($query, $status);

        // Tab counts follow the search, so "Not Paid (3)" matches what the
        // tab will show.
        $paid = 'COALESCE(pay.paid_total, 0)';
        $counts = $this->financeRows($id, $search)->toBase()->selectRaw("
            COUNT(*) as all_count,
            SUM(CASE WHEN {$paid} <= 0 THEN 1 ELSE 0 END) as unpaid_count,
            SUM(CASE WHEN {$paid} > 0 AND {$paid} < registrants.total_fee THEN 1 ELSE 0 END) as partial_count,
            SUM(CASE WHEN {$paid} >= registrants.total_fee THEN 1 ELSE 0 END) as paid_count,
            SUM(CASE WHEN COALESCE(pay.approved_max, 0) + 0 = 2 AND {$paid} < registrants.total_fee THEN 1 ELSE 0 END) as approved_count
        ")->first();

        $data['finances'] = $query->paginate(50)->withQueryString();
        $data['totals'] = $totals;
        $data['search'] = $search;
        $data['status'] = $status;
        $data['status_counts'] = collect(self::STATUS_FILTERS)->map(fn ($label, $key) => (int) ($counts->{$key.'_count'} ?? 0));

        $titleIds = $data['finances']->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $titleIds)->pluck('full_name', 'id');

        return view('admin.finance.index', $data);
    }

    /** "Export to Excel" on Finances - the rows of the current tab and search. */
    public function export($id, ?string $search = null, ?string $status = null)
    {
        $status = array_key_exists((string) $status, self::STATUS_FILTERS) ? $status : 'all';

        $query = $this->financeRows($id, $search)
            ->select('registrants_stage.*', 'registrants.registration_no', 'registrants.total_fee')
            ->selectRaw('COALESCE(pay.paid_total, 0) as paid_total, COALESCE(pay.approved_max, 0) as approved_max')
            ->orderByDesc('registrants_stage.id');
        $this->applyStatusFilter($query, $status);
        $rows = $query->get();

        $titleIds = $rows->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique();
        $titles = Dropdown::whereIn('id', $titleIds)->pluck('full_name', 'id');

        $data = $rows->map(function ($row) use ($titles) {
            $fee = (float) $row->total_fee;
            $paid = (float) $row->paid_total;

            return [
                $row->registration_no,
                strtoupper(trim(title_names($row->title, $titles).' '.$row->first_name.' '.$row->other_names.' '.$row->surname)),
                $row->phone_number,
                $row->email,
                $fee,
                $paid,
                max($fee - $paid, 0),
                $paid >= $fee ? 'Fully Paid' : ($paid > 0 ? 'Part-paid' : 'Not Paid'),
                (int) $row->approved_max === 2 ? 'Yes' : 'No',
            ];
        })->all();

        $suffix = $status === 'all' ? '' : '-'.str_replace(' ', '-', strtolower(self::STATUS_FILTERS[$status]));

        return Excel::download(
            new RowsExport(['Reg. No.', 'Name', 'Phone', 'Email', 'Total Fee (GHS)', 'Paid (GHS)', 'Balance (GHS)', 'Status', 'Finance Approved'], $data),
            'finances'.$suffix.'-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    /**
     * Confirmed registrants of the event with a fee to pay, joined to their
     * payment totals (pay.paid_total, pay.approved_max) and narrowed by the
     * name / registration-number search.
     */
    private function financeRows($eventId, ?string $search)
    {
        $payTotals = OnlinePayment::where('event_id', $eventId)
            ->selectRaw('reg_id, SUM(amount_paid) as paid_total, MAX(approved) as approved_max')
            ->groupBy('reg_id');

        $query = RegistrantStage::query()
            ->join('registrants', function ($join) use ($eventId) {
                $join->on('registrants.stage_id', '=', 'registrants_stage.id')
                    ->where('registrants.event_id', $eventId)
                    ->where('registrants.total_fee', '>', 0)
                    ->whereNull('registrants.deleted_at');
            })
            ->leftJoinSub($payTotals, 'pay', 'pay.reg_id', '=', 'registrants_stage.id');

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('registrants_stage.first_name', 'like', "%{$search}%")
                    ->orWhere('registrants_stage.surname', 'like', "%{$search}%")
                    ->orWhere('registrants_stage.other_names', 'like', "%{$search}%")
                    ->orWhere('registrants.registration_no', 'like', "%{$search}%");
            });
        }

        return $query;
    }

    private function applyStatusFilter($query, string $status): void
    {
        $paid = 'COALESCE(pay.paid_total, 0)';

        match ($status) {
            'unpaid' => $query->whereRaw("{$paid} <= 0"),
            'partial' => $query->whereRaw("{$paid} > 0 AND {$paid} < registrants.total_fee"),
            'paid' => $query->whereRaw("{$paid} >= registrants.total_fee"),
            'approved' => $query->whereRaw("COALESCE(pay.approved_max, 0) + 0 = 2 AND {$paid} < registrants.total_fee"),
            default => null,
        };
    }

    public function outstandingBalances($id, ?string $search = null)
    {
        // Real GROUP BY + HAVING here (valid everywhere, unlike HAVING on a
        // non-aggregate query, which sqlite rejects when Eloquent wraps a
        // paginated query in a count(*) subquery).
        $balanceTotals = OnlinePayment::where('event_id', $id)
            ->actualPayments()
            ->selectRaw('reg_id, SUM(amount_to_pay) as total_to_pay, SUM(amount_paid) as total_paid')
            ->groupBy('reg_id')
            ->havingRaw('SUM(amount_to_pay) > SUM(amount_paid)')
            ->get()
            ->keyBy('reg_id');

        $query = RegistrantStage::whereIn('id', $balanceTotals->keys())->orderByDesc('id');

        if (! empty($search)) {
            $query->where(function ($q) use ($search) {
                $q->where('first_name', 'like', "%{$search}%")
                    ->orWhere('surname', 'like', "%{$search}%")
                    ->orWhere('other_names', 'like', "%{$search}%")
                    ->orWhereHas('stage', fn ($rq) => $rq->where('registration_no', 'like', "%{$search}%"));
            });
        }

        $data['balances'] = $query->paginate(50)->withQueryString();
        $data['balance_totals'] = $balanceTotals;
        $data['search'] = $search;

        $titleIds = $data['balances']->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $titleIds)->pluck('full_name', 'id');

        $stageIds = $data['balances']->pluck('id');
        $data['registration_numbers'] = Registrant::whereIn('stage_id', $stageIds)->pluck('registration_no', 'stage_id');

        return view('admin.finance.outstanding_balances', $data);
    }

    public function financialClearance(array $data)
    {
        // Cleared either from an existing payment row (payment_id) or, for a
        // registrant who hasn't paid anything yet, from the registrant
        // (reg_id = registrants_stage id).
        if (! empty($data['payment_id'])) {
            $payment = OnlinePayment::find($data['payment_id']);
            abort_if(! $payment, 404, 'Payment not found.');
            $regId = $payment->reg_id;
            $eventId = $payment->event_id;
        } else {
            $registrant = Registrant::where('stage_id', $data['reg_id'] ?? 0)
                ->where('event_id', get_logged_in_user_event_id())
                ->first();
            abort_if(! $registrant, 404, 'Registrant not found.');
            $regId = $registrant->stage_id;
            $eventId = $registrant->event_id;
        }

        // Only 1 (Disapproved) or 2 (Approved) are ever valid. Default to
        // 2 (Approved) when not submitted at all, matching this action's
        // sole prior behavior before the Disapproved option existed.
        $requestedApproved = (int) ($data['approved'] ?? 2);
        $approved = in_array($requestedApproved, [1, 2], true) ? $requestedApproved : 2;
        $comment = $data['comment'] ?? null;

        $rows = OnlinePayment::where(['reg_id' => $regId, 'event_id' => $eventId]);

        if ($rows->exists()) {
            $rows->update(['approved' => $approved, 'comment' => $comment]);
            $subject = $payment ?? OnlinePayment::where(['reg_id' => $regId, 'event_id' => $eventId])->latest('id')->first();
        } else {
            // No payment yet - keep the clearance on a zero-amount row so
            // every MAX(approved) reader (room allocation etc.) sees it.
            $subject = OnlinePayment::create([
                'reg_id' => $regId,
                'payment_mode' => OnlinePayment::CLEARANCE_MODE,
                'amount_to_pay' => 0,
                'amount_paid' => 0,
                'comment' => $comment,
                'approved' => $approved,
                'approved_at' => now()->toDateString(),
                'batch_no' => RegistrantStage::find($regId)?->batch_no,
                'event_total_fee' => $registrant->total_fee,
                'event_id' => $eventId,
            ]);
        }

        activity('finance')
            ->causedBy(auth()->user())
            ->performedOn($subject)
            ->withProperties(['reg_id' => $regId, 'event_id' => $eventId, 'comment' => $comment, 'approved' => $approved])
            ->log($approved === 2 ? 'Payment cleared' : 'Payment disapproved');

        return back()->with('success', 'Financial Clearance Successful!');
    }

    public function financialEntryIndex()
    {
        $data['finances'] = FinancialEpisode::where('event_id', get_logged_in_user_event_id())->orderByDesc('transaction_date')->get();

        $transactionTypeIds = $data['finances']->pluck('transaction_type')->filter()->unique();
        $data['dropdown_names'] = Dropdown::whereIn('id', $transactionTypeIds)->pluck('full_name', 'id');

        return view('admin.finance.financial_entries', $data);
    }

    public function financialEntry(array $data)
    {
        $results = FinancialEpisode::firstOrCreate([
            'transaction_id' => date('YmdHis'),
            'event_id' => get_logged_in_user_event_id(),
            'entry_type' => trim($data['entry_type']),
            'transaction_type' => $data['transaction_type'],
            'transaction_date' => $data['transaction_date'],
            'amount' => $data['amount'],
        ],
            [
                'description' => trim($data['description']),
                'active_flag' => isset($data['active_flag']) ? 1 : 0,
                'created_by' => get_logged_in_user_id(),
                'updated_by' => get_logged_in_user_id(),
            ]);

        if ($results) {
            activity('finance')
                ->causedBy(auth()->user())
                ->performedOn($results)
                ->withProperties(['entry_type' => $results->entry_type, 'transaction_type' => $results->transaction_type, 'amount' => $results->amount])
                ->log('Financial entry created');

            return redirect(route('financial_entries', absolute: false))->with('success', 'Financial Entry Created Successfully!!!');
        }

        return redirect(route('financial_entries', absolute: false))->with('error', 'Financial Entry Creation Unsuccessful!!!');
    }

    public function financialEntryUpdate(array $data)
    {
        $entry = FinancialEpisode::find($data['id']);
        if (! $entry) {
            return redirect(route('financial_entries', absolute: false))->with('error', 'Financial Entry not found!!!');
        }

        $before = $entry->only(['entry_type', 'transaction_type', 'amount', 'description']);

        $results = $entry->update([
            'entry_type' => trim($data['entry_type']),
            'transaction_type' => $data['transaction_type'],
            'transaction_date' => $data['transaction_date'],
            'amount' => $data['amount'],
            'description' => trim($data['description']),
            'updated_by' => get_logged_in_user_id(),
        ]);

        if ($results) {
            activity('finance')
                ->causedBy(auth()->user())
                ->performedOn($entry)
                ->withProperties(['before' => $before, 'after' => $entry->only(['entry_type', 'transaction_type', 'amount', 'description'])])
                ->log('Financial entry updated');

            return redirect(route('financial_entries', absolute: false))->with('success', 'Financial Entry Updated Successfully!!!');
        }

        return redirect(route('financial_entries', absolute: false))->with('error', 'Financial Entry Update Unsuccessful!!!');
    }

    public function financialReport(array $data)
    {
        $data = $this->getFinancialPrintData($data);

        return view('admin.finance.financial_report', $data);
    }

    public function printFinancialReport(array $data)
    {
        $data = $this->getFinancialPrintData($data);

        return view('admin.finance.print_financial_report', $data);
    }

    public static function financialEntryDelete($id)
    {
        $record = FinancialEpisode::find($id);
        if ($record) {
            activity('finance')
                ->causedBy(auth()->user())
                ->performedOn($record)
                ->withProperties(['entry_type' => $record->entry_type, 'transaction_type' => $record->transaction_type, 'amount' => $record->amount])
                ->log('Financial entry deleted');

            $record->delete();

            return 1;
        }

        return 0;
    }

    protected function getFinancialPrintData(array $data): array
    {
        if (! empty($data['report'])) {
            $eventId = get_logged_in_user_event_id();
            $event = get_event($eventId);
            abort_if(! $event, 404, 'Event not found.');

            $data['online_payments'] = OnlinePayment::where('event_id', $eventId)->actualPayments()->orderByDesc('date_paid')->get();
            $data['finance_income'] = FinancialEpisode::where(['event_id' => $eventId, 'entry_type' => 'Income'])->orderByDesc('transaction_date')->get();
            $data['finance_expense'] = FinancialEpisode::where(['event_id' => $eventId, 'entry_type' => 'Expense'])->orderByDesc('transaction_date')->get();
            $data['finance_income_group'] = FinancialEpisode::selectRaw('transaction_type, SUM(amount) AS amount')->where(['event_id' => $eventId, 'entry_type' => 'Income'])->groupBy('transaction_type')->orderByRaw('MAX(transaction_date) DESC')->get();
            $data['finance_expense_group'] = FinancialEpisode::selectRaw('transaction_type, SUM(amount) AS amount')->where(['event_id' => $eventId, 'entry_type' => 'Expense'])->groupBy('transaction_type')->orderByRaw('MAX(transaction_date) DESC')->get();
            $data['header'] = 'Financial Report for '.$event->name;
            $data['event_id'] = $eventId;

            $transactionTypeIds = collect([$data['finance_income'], $data['finance_expense'], $data['finance_income_group'], $data['finance_expense_group']])
                ->flatMap(fn ($collection) => $collection->pluck('transaction_type'))
                ->filter()
                ->unique();
            $data['dropdown_names'] = Dropdown::whereIn('id', $transactionTypeIds)->pluck('full_name', 'id');

            $regIds = $data['online_payments']->pluck('reg_id')->filter()->unique();
            $stages = RegistrantStage::whereIn('id', $regIds)->get(['id', 'title', 'first_name', 'other_names', 'surname']);
            $stageTitleIds = $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique();
            $stageTitleNames = Dropdown::whereIn('id', $stageTitleIds)->pluck('full_name', 'id');

            $data['registrant_names'] = $stages->mapWithKeys(function ($stage) use ($stageTitleNames) {
                $name = trim(title_names($stage->title, $stageTitleNames).' '.$stage->first_name.' '.$stage->other_names.' '.$stage->surname);

                return [$stage->id => strtoupper($name)];
            });
        } else {
            $data['report'] = [];
        }

        return $data;
    }

    public function onlinePaymentCorrectionStore(array $data)
    {
        $confirmed_registrant = DB::table('vw_registration')->where(['registration_no' => $data['registration_no'], 'event_id' => get_logged_in_user_event_id()])->first();
        if (! $confirmed_registrant) {
            return redirect(route('payments', absolute: false))->with('error', 'Registration No. was not found!!!');
        }

        $batch_no = RegistrantStage::find($confirmed_registrant->stage_id)?->batch_no;

        $results = OnlinePayment::create([
            'reg_id' => $confirmed_registrant->stage_id,
            'payment_mode' => $data['payment_mode'],
            'transaction_no' => $data['transaction_no'],
            'amount_to_pay' => $confirmed_registrant->total_fee,
            'amount_paid' => $data['amount_paid'],
            'date_paid' => $data['date_paid'],
            'comment' => 'Verification successful',
            'approved' => 1,
            'approved_at' => $data['date_paid'],
            'batch_no' => $batch_no,
            'event_total_fee' => $confirmed_registrant->total_fee,
            'payment_token' => $data['transaction_no'],
            'payment_status' => 1,
            'event_id' => get_logged_in_user_event_id(),
        ]);

        if ($results) {
            activity('finance')
                ->causedBy(auth()->user())
                ->performedOn($results)
                ->withProperties([
                    'registration_no' => $data['registration_no'],
                    'amount_paid' => $data['amount_paid'],
                    'payment_mode' => $data['payment_mode'],
                    'transaction_no' => $data['transaction_no'],
                ])
                ->log('Online payment correction recorded');

            return redirect(route('payments', absolute: false))->with('success', 'Online Payment Entry Created Successfully!!!');
        }

        return redirect(route('payments', absolute: false))->with('error', 'Online Payment Entry Creation Unsuccessful!!!');
    }

    public function checkPaymentConfirmation($reference)
    {
        $this->client = new Client([
            'base_uri' => 'https://api.paystack.co/transaction/verify/'.$reference['reference'],
            'headers' => [
                'Authorization' => 'Bearer '.config('services.paystack.secret_key'),
                'Content-Type' => 'application/json',
            ],
        ]);

        return json_decode($this->client->request('GET')->getBody(), true);

        //        if($response['status'] && $response['data']['status'] === 'success'){
        //            return $response['data'];
        //        }
        //        else {
        //            return "Payment Failed";
        //        }

        //        return json_decode($response->getBody(), true);
        //        $curl = curl_init();
        //
        //        curl_setopt_array($curl, array(
        //            CURLOPT_URL => "https://api.paystack.co/transaction/verify/".$reference['reference'],
        //            CURLOPT_RETURNTRANSFER => true,
        //            CURLOPT_ENCODING => "",
        //            CURLOPT_MAXREDIRS => 10,
        //            CURLOPT_TIMEOUT => 30,
        //            CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
        //            CURLOPT_CUSTOMREQUEST => "GET",
        //            CURLOPT_HTTPHEADER => array(
        //                "Authorization" => "Bearer ".config("services.paystack.secret_key"),
        //                "Cache-Control: no-cache",
        //            ),
        //        ));
        //
        //        $response = curl_exec($curl);
        //        $err = curl_error($curl);
        //
        //        curl_close($curl);
        //
        //        if ($err) {
        //            echo "cURL Error #:" . $err;
        //        } else {
        //            return $response;
        //        }
    }
}
