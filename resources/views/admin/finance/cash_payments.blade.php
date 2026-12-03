@extends('layouts.app')

@section('title', 'TAC-GH | Cash Payments')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Cash Payments" />

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <h5 class="card-title mb-0">Cash Payments</h5>
                            <p class="small text-muted mb-0">
                                Every cash payment recorded for this event. Record new ones from <a href="{{ route('payments') }}">Finances</a>
                                (<strong>Cash</strong> on a registrant, or <strong>Record batch cash</strong>).
                            </p>
                        </div>
                        <a href="{{ route('cash_payments.export', array_filter($filters)) }}" class="btn btn-outline-success">
                            <i class="bi bi-file-earmark-excel"></i> Export to Excel
                        </a>
                    </div>

                    <x-notify-error :messages="$errors->all()" />

                    <div class="row g-3 my-2">
                        <div class="col-md-4">
                            <div class="p-3 rounded bg-light h-100">
                                <div class="small text-muted">Total cash{{ array_filter($filters) ? ' (filtered)' : '' }}</div>
                                <div class="fs-4 fw-bold text-success">GHS {{ number_format($total_amount, 2) }}</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="p-3 rounded bg-light h-100">
                                <div class="small text-muted">Receipts / people paid for</div>
                                <div class="fs-4 fw-bold">{{ number_format($receipts->total()) }} / {{ number_format($people_count) }}</div>
                            </div>
                        </div>
                        <div class="col-6 col-md-4">
                            <div class="p-3 rounded bg-light h-100">
                                <div class="small text-muted">Received today</div>
                                <div class="fs-4 fw-bold">GHS {{ number_format($today_amount, 2) }}</div>
                            </div>
                        </div>
                    </div>

                    <form method="GET" action="{{ route('cash_payments') }}" class="row g-2 mb-3 align-items-end">
                        <div class="col-auto">
                            <input type="text" name="search" class="form-control" placeholder="Name, reg. no. or receipt" value="{{ $filters['search'] ?? '' }}" style="min-width: 260px">
                        </div>
                        <div class="col-auto">
                            <label class="form-label small text-muted mb-0">From</label>
                            <input type="date" name="from" class="form-control" value="{{ $filters['from'] ?? '' }}">
                        </div>
                        <div class="col-auto">
                            <label class="form-label small text-muted mb-0">To</label>
                            <input type="date" name="to" class="form-control" value="{{ $filters['to'] ?? '' }}">
                        </div>
                        <div class="col-auto">
                            <button type="submit" class="btn btn-primary">Search</button>
                            @if(array_filter($filters))
                                <a href="{{ route('cash_payments') }}" class="btn btn-outline-secondary">Clear</a>
                            @endif
                        </div>
                    </form>

                    <div class="table-responsive">
                        <table class="table table-hover align-middle">
                            <thead>
                            <tr>
                                <th>Date Received</th>
                                <th>Receipt</th>
                                <th>Paid For</th>
                                <th class="text-end">Amount (GHS)</th>
                                <th>Recorded By</th>
                                <th>Note</th>
                                <th class="text-end">Details</th>
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($receipts as $r)
                                <tr>
                                    <td class="text-nowrap">{{ \Carbon\Carbon::parse($r->date)->format('j M Y') }}</td>
                                    <td class="text-nowrap"><code>{{ $r->receipt }}</code></td>
                                    <td class="text-nowrap">
                                        @php $first = $r->lines->first(); $others = $r->lines->count() - 1; @endphp
                                        {{ $first->name }}
                                        @if($others > 0)
                                            <span class="badge bg-info text-dark ms-1">+ {{ $others }} {{ \Illuminate\Support\Str::plural('other', $others) }}</span>
                                        @else
                                            <span class="small text-muted">{{ $first->reg_no }}</span>
                                        @endif
                                    </td>
                                    <td class="text-end fw-semibold">{{ number_format($r->amount, 2) }}</td>
                                    <td class="small text-nowrap">{{ $r->recorded_by }}</td>
                                    <td class="small text-truncate" style="max-width: 220px" title="{{ $r->note }}">{{ $r->note }}</td>
                                    <td class="text-end">
                                        <x-button
                                            type="button"
                                            class="btn-info btn-sm"
                                            icon="bi bi-eye"
                                            name="View"
                                            data-bs-size="modal-lg"
                                            data-bs-toggle="modal"
                                            data-bs-target="#exampleModal"
                                            data-bs-title="Cash receipt {{ $r->receipt }}"
                                            data-bs-url="/execute_form/view/cash_receipt/{{ $r->receipt }}"
                                        />
                                    </td>
                                </tr>
                            @empty
                                <tr><td colspan="7" class="text-center text-muted py-4">No cash payments{{ array_filter($filters) ? ' match this search' : ' recorded yet' }}.</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>

                    {{ $receipts->links() }}
                </div>
            </div>
        </section>
    </main>

    <x-modal />
@endsection
