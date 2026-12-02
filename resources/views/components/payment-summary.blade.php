@props(['total' => 0, 'paid' => 0, 'title' => 'Payment Status'])
@php
    $total = (float) $total;
    $paid = (float) $paid;
    $balance = max($total - $paid, 0);
    $percent = $total > 0 ? min(100, round($paid / $total * 100)) : 0;

    if ($total <= 0) {
        [$label, $badge, $icon, $bar] = ['No fees yet', 'bg-secondary', 'bi-hourglass-split', 'bg-secondary'];
    } elseif ($paid >= $total) {
        [$label, $badge, $icon, $bar] = ['Paid in full', 'bg-success', 'bi-check-circle-fill', 'bg-success'];
    } elseif ($paid > 0) {
        [$label, $badge, $icon, $bar] = ['Part-paid', 'bg-warning text-dark', 'bi-exclamation-circle-fill', 'bg-warning'];
    } else {
        [$label, $badge, $icon, $bar] = ['Not paid', 'bg-danger', 'bi-x-circle-fill', 'bg-danger'];
    }
@endphp
@once
    <style>
        /* Amounts shrink on narrow screens instead of wrapping "GHS" onto its own line. */
        .payment-summary .ps-amount { font-size: clamp(.85rem, 3.4vw, 1.25rem); white-space: nowrap; }
    </style>
@endonce
<div {{ $attributes->merge(['class' => 'card payment-summary']) }}>
    <div class="card-body pt-3">
        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <h5 class="mb-0 fw-semibold">{{ $title }}</h5>
            <span class="badge rounded-pill fs-6 px-3 py-2 {{ $badge }}" data-payment-status="{{ $label }}">
                <i class="bi {{ $icon }} me-1"></i>{{ $label }}
            </span>
        </div>

        <div class="row g-2 text-center">
            <div class="col-4">
                <div class="p-2 rounded bg-light h-100">
                    <div class="small text-muted">Total fee</div>
                    <div class="ps-amount fw-semibold">GHS {{ number_format($total, 2) }}</div>
                </div>
            </div>
            <div class="col-4">
                <div class="p-2 rounded bg-light h-100">
                    <div class="small text-muted">Paid</div>
                    <div class="ps-amount fw-semibold text-success">GHS {{ number_format($paid, 2) }}</div>
                </div>
            </div>
            <div class="col-4">
                <div class="p-2 rounded bg-light h-100">
                    <div class="small text-muted">Balance</div>
                    <div class="ps-amount fw-semibold {{ $balance > 0 ? 'text-danger' : '' }}">GHS {{ number_format($balance, 2) }}</div>
                </div>
            </div>
        </div>

        @if($total > 0)
            <div class="progress mt-3" style="height: 8px;" role="progressbar" aria-label="Amount paid" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
                <div class="progress-bar {{ $bar }}" style="width: {{ $percent }}%"></div>
            </div>
            <div class="small text-muted mt-1">{{ $percent }}% paid</div>
        @endif

        @if($balance > 0 && ! $slot->isEmpty())
            <div class="mt-3">{{ $slot }}</div>
        @endif
    </div>
</div>
