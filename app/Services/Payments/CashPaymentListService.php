<?php

namespace App\Services\Payments;

use App\Exports\RowsExport;
use App\Models\Admin\Dropdown;
use App\Models\Admin\OnlinePayment;
use App\Models\Registrant;
use App\Models\RegistrantStage;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Activitylog\Models\Activity;

/** Finance > Cash Payments: every cash receipt recorded for the event. */
class CashPaymentListService
{
    public function index(int $eventId, array $filters)
    {
        $receipts = $this->receipts($eventId, $filters);
        $page = LengthAwarePaginator::resolveCurrentPage();
        $perPage = 50;

        $data['receipts'] = new LengthAwarePaginator(
            $receipts->forPage($page, $perPage)->values(), $receipts->count(), $perPage, $page,
            ['path' => LengthAwarePaginator::resolveCurrentPath(), 'query' => request()->query()]
        );
        $data['total_amount'] = $receipts->sum('amount');
        $data['people_count'] = $receipts->sum(fn ($r) => $r->lines->count());
        $data['today_amount'] = $receipts->filter(fn ($r) => $r->date === now()->toDateString())->sum('amount');
        $data['filters'] = $filters;

        return view('admin.finance.cash_payments', $data);
    }

    public function export(int $eventId, array $filters)
    {
        $rows = [];
        foreach ($this->receipts($eventId, $filters) as $receipt) {
            foreach ($receipt->lines as $line) {
                $rows[] = [$receipt->date, $receipt->receipt, $line->name, $line->reg_no, $line->amount, $receipt->recorded_by, $receipt->recorded_at, $receipt->note];
            }
        }

        return Excel::download(
            new RowsExport(['Date Received', 'Receipt', 'Paid For', 'Reg. No.', 'Amount (GHS)', 'Recorded By', 'Recorded At', 'Note'], $rows),
            'cash-payments-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    /** Popup: everyone on one receipt. */
    public function show(int $eventId, string $receipt)
    {
        $found = $this->receipts($eventId, ['receipt' => $receipt])->first();
        abort_if(! $found, 404, 'Cash receipt not found.');

        return view('admin.finance.cash.receipt', ['r' => $found]);
    }

    /** One entry per receipt (a batch receipt covers several people), newest first. */
    private function receipts(int $eventId, array $filters): Collection
    {
        $search = trim((string) ($filters['search'] ?? ''));

        $rows = OnlinePayment::where(['event_id' => $eventId, 'payment_mode' => CashPaymentService::MODE])
            ->when(! empty($filters['receipt']), fn ($q) => $q->where('payment_token', $filters['receipt']))
            ->when(! empty($filters['from']), fn ($q) => $q->whereDate('date_paid', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($q) => $q->whereDate('date_paid', '<=', $filters['to']))
            ->orderByDesc('id')
            ->get();

        $names = $this->names($rows->pluck('reg_id'), $eventId);
        $recorders = Activity::where('description', 'Cash payment recorded')->with('causer')->get()
            ->filter(fn ($a) => isset($a->properties['receipt']))
            ->keyBy(fn ($a) => $a->properties['receipt']);

        return $rows->groupBy('payment_token')->map(function ($group, $receipt) use ($names, $recorders) {
            $first = $group->first();
            $activity = $recorders->get($receipt);
            // Comment is "Cash received by {name}[ – {note}]".
            $note = str_contains((string) $first->comment, ' – ') ? trim(substr($first->comment, strpos($first->comment, ' – ') + strlen(' – '))) : '';

            return (object) [
                'receipt' => $receipt,
                'date' => (string) $first->date_paid,
                'amount' => (float) $group->sum('amount_paid'),
                'recorded_by' => $activity?->causer?->name ?? trim(str_replace('Cash received by', '', explode(' – ', (string) $first->comment)[0])),
                'recorded_at' => $activity?->created_at?->format('Y-m-d H:i') ?? $first->created_at?->format('Y-m-d H:i'),
                'note' => $note,
                'lines' => $group->sortBy('id')->map(fn ($p) => (object) [
                    'stage_id' => (int) $p->reg_id,
                    'name' => $names[$p->reg_id]['name'] ?? '(removed)',
                    'reg_no' => $names[$p->reg_id]['reg_no'] ?? '',
                    'amount' => (float) $p->amount_paid,
                ])->values(),
            ];
        })
            ->when($search !== '', fn ($receipts) => $receipts->filter(function ($r) use ($search) {
                $needle = mb_strtolower($search);

                return str_contains(mb_strtolower($r->receipt), $needle)
                    || $r->lines->contains(fn ($l) => str_contains(mb_strtolower($l->name), $needle) || str_contains(mb_strtolower($l->reg_no), $needle));
            }))
            ->values();
    }

    private function names(Collection $stageIds, int $eventId): array
    {
        $stages = RegistrantStage::withTrashed()->whereIn('id', $stageIds->unique())->get();
        $titles = Dropdown::whereIn('id', $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');
        $regNos = Registrant::where('event_id', $eventId)->whereIn('stage_id', $stages->pluck('id'))->orderByDesc('id')->pluck('registration_no', 'stage_id');

        return $stages->mapWithKeys(fn ($s) => [$s->id => [
            'name' => strtoupper(trim(preg_replace('/\s+/', ' ', title_names($s->title, $titles).' '.$s->first_name.' '.$s->other_names.' '.$s->surname))),
            'reg_no' => $regNos[$s->id] ?? '',
        ]])->all();
    }
}
