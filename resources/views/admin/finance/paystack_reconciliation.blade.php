@extends('layouts.app')

@section('title', 'TAC-GH | Paystack Reconciliation')

@php use App\Models\PaymentAttempt; @endphp

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Paystack Reconciliation" />

        <section class="section">
            <div class="card">
                <div class="card-body pt-3">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <h5 class="card-title p-0 mb-1">Paystack Reconciliation</h5>
                            <p class="small text-muted mb-0">
                                Compares the successful payments Paystack received (references starting <code>APOSA-</code>) with the payments recorded here.
                            </p>
                        </div>
                        @isset($not_recorded)
                            <a href="{{ route('paystack_reconciliation.export', array_filter(['from' => request('from'), 'to' => request('to')])) }}" class="btn btn-outline-success">
                                <i class="bi bi-file-earmark-excel"></i> Export to Excel
                            </a>
                        @endisset
                    </div>

                    <form method="GET" action="{{ route('paystack_reconciliation') }}" class="row g-2 mt-2 align-items-end">
                        <div class="col-auto">
                            <label class="form-label small text-muted mb-0">From</label>
                            <input type="date" name="from" class="form-control" value="{{ request('from', $from?->toDateString()) }}">
                        </div>
                        <div class="col-auto">
                            <label class="form-label small text-muted mb-0">To</label>
                            <input type="date" name="to" class="form-control" value="{{ request('to', $to?->toDateString()) }}">
                        </div>
                        <div class="col-auto"><button type="submit" class="btn btn-primary">Compare</button></div>
                    </form>
                </div>
            </div>

            <x-notify-error :messages="$errors->all()" />

            @isset($error)
                <div class="alert alert-danger">Couldn't reach Paystack: {{ $error }}. Please try again shortly.</div>
            @else
                @php
                    $sections = [
                        ['Paid on Paystack, not recorded', $not_recorded->count(), 'text-danger'],
                        ['Recorded, not found on Paystack', $not_on_paystack->count(), 'text-warning'],
                        ['Amount differs', $amount_differs->count(), 'text-warning'],
                        ['Overpaid registrants', $overpaid->count(), 'text-warning'],
                    ];
                @endphp
                <div class="row g-3 mb-3">
                    <div class="col-md-4">
                        <div class="card h-100 mb-0"><div class="card-body pt-3">
                            <div class="small text-muted">Paystack, this period</div>
                            <div class="fs-4 fw-bold">GHS {{ number_format($paystack_total, 2) }}</div>
                            <div class="small text-muted">{{ number_format($paystack_count) }} successful payments</div>
                        </div></div>
                    </div>
                    @foreach($sections as [$label, $count, $class])
                        <div class="col-6 col-md-2">
                            <div class="card h-100 mb-0"><div class="card-body pt-3">
                                <div class="small text-muted">{{ $label }}</div>
                                <div class="fs-4 fw-bold {{ $count ? $class : 'text-success' }}">{{ $count }}</div>
                            </div></div>
                        </div>
                    @endforeach
                </div>

                {{-- 1 --}}
                <div class="card" data-section="not-recorded">
                    <div class="card-body">
                        <h5 class="card-title">1. Paid on Paystack, not recorded</h5>
                        @if($not_recorded->isEmpty())
                            <p class="text-success mb-0"><i class="bi bi-check-circle-fill"></i> Every Paystack payment in this period is recorded.</p>
                        @else
                            <div class="table-responsive"><table class="table table-sm align-middle">
                                <thead><tr><th>Paid</th><th>Paystack Reference</th><th>Payer (from Paystack)</th><th class="text-end">Amount</th><th>Attempt</th><th></th></tr></thead>
                                <tbody>
                                @foreach($not_recorded as $tx)
                                    <tr>
                                        <td class="small text-nowrap">{{ $tx['paid_at']?->format('j M Y, g:i a') }}</td>
                                        <td><code>{{ $tx['reference'] }}</code><div class="small text-muted">ID {{ $tx['id'] }}</div></td>
                                        <td class="small">{{ $tx['name'] }}<div class="text-muted">{{ $tx['email'] }} {{ $tx['phone'] }}</div></td>
                                        <td class="text-end">{{ number_format($tx['amount'], 2) }}</td>
                                        <td class="small">{{ $tx['attempt'] ? PaymentAttempt::STATUSES[$tx['attempt']->status] ?? $tx['attempt']->status : 'None' }}</td>
                                        <td class="text-end">
                                            @if($tx['attempt'] && page_writable())
                                                <form method="POST" action="{{ route('paystack_reconciliation.record') }}">
                                                    @csrf
                                                    <input type="hidden" name="reference" value="{{ $tx['reference'] }}">
                                                    <button type="submit" class="btn btn-sm btn-success text-nowrap">Record now</button>
                                                </form>
                                            @else
                                                <span class="small text-muted">Started before attempts were tracked – record via Confirm Payment</span>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </div>
                </div>

                {{-- 2 --}}
                <div class="card" data-section="not-on-paystack">
                    <div class="card-body">
                        <h5 class="card-title">2. Recorded, not found on Paystack</h5>
                        <p class="small text-muted">Online payments recorded here whose transaction isn't among Paystack's successful payments for this period. Manual entries made with "Confirm Payment" are left out when they were logged; older manual entries may still appear.</p>
                        @if($not_on_paystack->isEmpty())
                            <p class="text-success mb-0"><i class="bi bi-check-circle-fill"></i> Nothing to check.</p>
                        @else
                            <div class="table-responsive"><table class="table table-sm align-middle">
                                <thead><tr><th>Date</th><th>Registrant</th><th>Transaction No.</th><th>Paystack Ref.</th><th>Mode</th><th class="text-end">Amount</th></tr></thead>
                                <tbody>
                                @foreach($not_on_paystack as $p)
                                    <tr>
                                        <td class="small">{{ $p->date_paid }}</td>
                                        <td>{{ $names[$p->reg_id]['name'] ?? '—' }}<div class="small text-muted">{{ $names[$p->reg_id]['reg_no'] ?? '' }}</div></td>
                                        <td class="small">{{ $p->payment_token }}</td>
                                        <td><code class="small">{{ $p->paystack_reference ?? '—' }}</code></td>
                                        <td class="small">{{ $p->payment_mode }}</td>
                                        <td class="text-end">{{ number_format($p->amount_paid, 2) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </div>
                </div>

                {{-- 3 --}}
                <div class="card" data-section="amount-differs">
                    <div class="card-body">
                        <h5 class="card-title">3. Amount differs</h5>
                        @if($amount_differs->isEmpty())
                            <p class="text-success mb-0"><i class="bi bi-check-circle-fill"></i> Recorded amounts match Paystack.</p>
                        @else
                            <div class="table-responsive"><table class="table table-sm align-middle">
                                <thead><tr><th>Paystack Reference</th><th>Payer</th><th class="text-end">Paystack</th><th class="text-end">Recorded</th><th class="text-end">Difference</th></tr></thead>
                                <tbody>
                                @foreach($amount_differs as $tx)
                                    <tr>
                                        <td><code>{{ $tx['reference'] }}</code></td>
                                        <td class="small">{{ $tx['name'] ?: $tx['email'] }}</td>
                                        <td class="text-end">{{ number_format($tx['amount'], 2) }}</td>
                                        <td class="text-end">{{ number_format($tx['recorded'], 2) }}</td>
                                        <td class="text-end fw-semibold">{{ number_format($tx['amount'] - $tx['recorded'], 2) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </div>
                </div>

                {{-- 4 --}}
                <div class="card" data-section="overpaid">
                    <div class="card-body">
                        <h5 class="card-title">4. Overpaid registrants</h5>
                        @if($overpaid->isEmpty())
                            <p class="text-success mb-0"><i class="bi bi-check-circle-fill"></i> No one has paid more than their fee.</p>
                        @else
                            <div class="table-responsive"><table class="table table-sm align-middle">
                                <thead><tr><th>Registrant</th><th class="text-end">Fee</th><th class="text-end">Paid</th><th class="text-end">Overpaid by</th></tr></thead>
                                <tbody>
                                @foreach($overpaid as $o)
                                    <tr>
                                        <td>{{ $names[$o['stage_id']]['name'] ?? '—' }}<div class="small text-muted">{{ $names[$o['stage_id']]['reg_no'] ?? '' }}</div></td>
                                        <td class="text-end">{{ number_format($o['fee'], 2) }}</td>
                                        <td class="text-end">{{ number_format($o['paid'], 2) }}</td>
                                        <td class="text-end fw-semibold text-danger">{{ number_format($o['over'], 2) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table></div>
                        @endif
                    </div>
                </div>

                {{-- 5 --}}
                <div class="card" data-section="unfinished">
                    <div class="card-body">
                        <h5 class="card-title">5. Unfinished payment attempts</h5>
                        <div class="d-flex flex-wrap gap-3">
                            @foreach([PaymentAttempt::PENDING, PaymentAttempt::ABANDONED, PaymentAttempt::EXPIRED] as $s)
                                <a class="btn btn-outline-secondary" href="{{ route('payment_attempts', ['status' => $s]) }}">
                                    {{ PaymentAttempt::STATUSES[$s] }}: <strong>{{ $unfinished[$s]->c ?? 0 }}</strong>
                                    <span class="small">(GHS {{ number_format($unfinished[$s]->amount ?? 0, 2) }})</span>
                                </a>
                            @endforeach
                        </div>
                    </div>
                </div>
            @endisset
        </section>

    </main>
@endsection
