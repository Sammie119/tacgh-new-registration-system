<?php

namespace App\Services\Payments;

use App\Exports\RowsExport;
use App\Models\Admin\Dropdown;
use App\Models\PaymentAttempt;
use App\Models\Registrant;
use Maatwebsite\Excel\Facades\Excel;

/** Finance's "Payment Attempts" page: every Paystack checkout started for the event. */
class PaymentAttemptService
{
    public function index($eventId, array $filters)
    {
        $status = array_key_exists($filters['status'] ?? '', PaymentAttempt::STATUSES) ? $filters['status'] : 'all';

        $data['attempts'] = $this->query($eventId, $filters)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->with(['stage', 'batchLog', 'payments:id,paystack_reference,reg_id,amount_paid'])
            ->orderByDesc('id')
            ->paginate(50)->withQueryString();

        $counts = $this->query($eventId, $filters)->selectRaw('status, COUNT(*) as c')->groupBy('status')->pluck('c', 'status');
        $data['status_counts'] = collect(['all' => $counts->sum()] + collect(PaymentAttempt::STATUSES)->map(fn ($l, $k) => (int) ($counts[$k] ?? 0))->all());
        $data['status'] = $status;
        $data['filters'] = $filters;
        $data += $this->labels($data['attempts']->getCollection(), $eventId);

        return view('admin.finance.payment_attempts', $data);
    }

    public function export($eventId, array $filters)
    {
        $status = array_key_exists($filters['status'] ?? '', PaymentAttempt::STATUSES) ? $filters['status'] : 'all';
        $attempts = $this->query($eventId, $filters)
            ->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->with(['stage', 'batchLog'])->orderByDesc('id')->get();
        $labels = $this->labels($attempts, $eventId);

        $rows = $attempts->map(fn ($a) => [
            $a->created_at->format('Y-m-d H:i'),
            $a->reference,
            $labels['payer_names'][$a->id] ?? '',
            $labels['payer_numbers'][$a->id] ?? '',
            $a->amount,
            $a->paid_amount,
            PaymentAttempt::STATUSES[$a->status] ?? $a->status,
            $a->paystack_status,
            $a->paid_at?->format('Y-m-d H:i'),
            $a->last_checked_at?->format('Y-m-d H:i'),
            $a->failure_reason,
        ])->all();

        return Excel::download(
            new RowsExport(['Started', 'Paystack Reference', 'Payer', 'Reg. No. / Batch', 'Requested (GHS)', 'Paid (GHS)', 'Status', 'Paystack Status', 'Paid At', 'Last Checked', 'Note'], $rows),
            'payment-attempts-'.now()->format('Y-m-d').'.xlsx'
        );
    }

    private function query($eventId, array $filters)
    {
        $search = trim((string) ($filters['search'] ?? ''));

        return PaymentAttempt::where('event_id', $eventId)
            ->when(! empty($filters['from']), fn ($q) => $q->whereDate('created_at', '>=', $filters['from']))
            ->when(! empty($filters['to']), fn ($q) => $q->whereDate('created_at', '<=', $filters['to']))
            ->when($search !== '', function ($q) use ($search, $eventId) {
                $like = "%{$search}%";
                $q->where(function ($q) use ($like, $eventId) {
                    $q->where('reference', 'like', $like)
                        ->orWhereHas('stage', fn ($s) => $s->where('first_name', 'like', $like)->orWhere('surname', 'like', $like)->orWhere('other_names', 'like', $like)->orWhere('phone_number', 'like', $like))
                        ->orWhereHas('batchLog', fn ($b) => $b->where('batch_no', 'like', $like)->orWhere('email', 'like', $like))
                        ->orWhereIn('stage_id', Registrant::where('event_id', $eventId)->where('registration_no', 'like', $like)->select('stage_id'));
                });
            });
    }

    /** Payer names and reg./batch numbers for a set of attempts, in a fixed number of queries. */
    private function labels($attempts, $eventId): array
    {
        $stages = $attempts->pluck('stage')->filter();
        $titles = Dropdown::whereIn('id', $stages->pluck('title')->flatMap(fn ($t) => title_ids($t))->unique())->pluck('full_name', 'id');
        $regNos = Registrant::whereIn('id', Registrant::primaryIdsFor($eventId))->whereIn('stage_id', $stages->pluck('id'))->pluck('registration_no', 'stage_id');

        $names = [];
        $numbers = [];
        foreach ($attempts as $a) {
            if ($a->stage) {
                $names[$a->id] = strtoupper(trim(preg_replace('/\s+/', ' ', title_names($a->stage->title, $titles).' '.$a->stage->first_name.' '.$a->stage->other_names.' '.$a->stage->surname)));
                $numbers[$a->id] = $regNos[$a->stage_id] ?? '';
            } elseif ($a->batchLog) {
                $names[$a->id] = 'Batch – '.$a->batchLog->email;
                $numbers[$a->id] = 'Batch '.$a->batchLog->batch_no;
            }
        }

        return ['payer_names' => $names, 'payer_numbers' => $numbers];
    }
}
