@extends('layouts.app')

@section('title', 'TAC-GH | Payment Attempts')

@php
    use App\Models\PaymentAttempt;
    $badges = [
        PaymentAttempt::PAID => 'bg-success', PaymentAttempt::PENDING => 'bg-info text-dark',
        PaymentAttempt::ABANDONED => 'bg-secondary', PaymentAttempt::FAILED => 'bg-danger', PaymentAttempt::EXPIRED => 'bg-dark',
    ];
    $keep = fn (array $extra = []) => array_filter(array_merge(['status' => $status === 'all' ? null : $status] + $filters, $extra), fn ($v) => $v !== null && $v !== '');
@endphp

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Payment Attempts" />

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                        <h5 class="card-title mb-0">Payment Attempts</h5>
                        @if(page_writable())
                            <x-button
                                type="button"
                                icon="bi bi-plus-lg"
                                class="btn-primary rounded-pill ms-auto"
                                title="Record Payment"
                                name="Record Payment"
                                data-bs-size="modal-lg"
                                data-bs-toggle="modal"
                                data-bs-target="#exampleModal"
                                data-bs-title="Record Payment"
                                data-bs-url="/execute_form/create/online_payment_correction"
                            />
                        @endif
                    </div>
                    <p class="small text-muted">
                        Every Paystack checkout started for this event. An attempt only counts as a payment once Paystack confirms it;
                        pending ones are checked automatically every 15 minutes and expire after 24 hours.
                    </p>

                    <x-notify-error :messages="$errors->all()" />

                    <ul class="nav nav-pills flex-wrap gap-1 mb-3">
                        @foreach(['all' => 'All'] + PaymentAttempt::STATUSES as $key => $label)
                            <li class="nav-item">
                                <a class="nav-link py-1 px-3 {{ $status === $key ? 'active' : '' }}"
                                   href="{{ route('payment_attempts', array_merge($keep(), ['status' => $key === 'all' ? null : $key])) }}">
                                    {{ $label }}
                                    <span class="badge rounded-pill {{ $status === $key ? 'bg-light text-primary' : 'bg-secondary' }} ms-1">{{ $status_counts[$key] ?? 0 }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>

                    <form method="GET" action="{{ route('payment_attempts') }}" class="row g-2 mb-3 align-items-end">
                        @if($status !== 'all')
                            <input type="hidden" name="status" value="{{ $status }}">
                        @endif
                        <div class="col-auto">
                            <input type="text" name="search" class="form-control" placeholder="Name, reg. no., batch or Paystack reference" value="{{ $filters['search'] ?? '' }}" style="min-width: 300px">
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
                                <a href="{{ route('payment_attempts', array_filter(['status' => $status === 'all' ? null : $status])) }}" class="btn btn-outline-secondary">Clear</a>
                            @endif
                        </div>
                        <div class="col-auto ms-auto">
                            <a href="{{ route('payment_attempts.export', $keep()) }}" class="btn btn-outline-success">
                                <i class="bi bi-file-earmark-excel"></i> Export to Excel
                            </a>
                        </div>
                    </form>

                    <x-result-count :paginator="$attempts" label="payment attempts" />
                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th>Started</th>
                                <th>Paystack Reference</th>
                                <th>Payer</th>
                                <th class="text-end">Requested</th>
                                <th class="text-end">Paid</th>
                                <th>Status</th>
                                <th>Last checked</th>
                                <th class="text-end">Action</th>
                            </tr>
                            </thead>
                            <tbody>
                            @forelse($attempts as $attempt)
                                <tr data-attempt="{{ $attempt->reference }}">
                                    <td class="small text-nowrap">{{ $attempt->created_at->format('j M Y, g:i a') }}</td>
                                    <td><code>{{ $attempt->reference }}</code></td>
                                    <td>
                                        <div class="fw-semibold">{{ $payer_names[$attempt->id] ?? '—' }}</div>
                                        <div class="small text-muted">{{ $payer_numbers[$attempt->id] ?? '' }}</div>
                                    </td>
                                    <td class="text-end">{{ number_format($attempt->amount, 2) }}</td>
                                    <td class="text-end">
                                        {{ $attempt->paid_amount !== null ? number_format($attempt->paid_amount, 2) : '—' }}
                                        @if($attempt->status === PaymentAttempt::PAID && $attempt->payments->count() > 1)
                                            <div class="small text-muted">split across {{ $attempt->payments->count() }} members</div>
                                        @endif
                                    </td>
                                    <td>
                                        <span class="badge {{ $badges[$attempt->status] ?? 'bg-secondary' }}">{{ PaymentAttempt::STATUSES[$attempt->status] ?? $attempt->status }}</span>
                                        @if($attempt->paystack_status && $attempt->paystack_status !== 'success')
                                            <div class="small text-muted">Paystack: {{ $attempt->paystack_status }}</div>
                                        @endif
                                        @if($attempt->failure_reason)
                                            <div class="small text-muted">{{ \Illuminate\Support\Str::limit($attempt->failure_reason, 60) }}</div>
                                        @endif
                                    </td>
                                    <td class="small text-nowrap">{{ $attempt->last_checked_at?->diffForHumans() ?? 'Not yet' }}</td>
                                    <td class="text-end">
                                        @if($attempt->status !== PaymentAttempt::PAID && page_writable())
                                            <form method="POST" action="{{ route('payment_attempts.check', $attempt) }}" class="d-inline">
                                                @csrf
                                                <button type="submit" class="btn btn-sm btn-outline-primary text-nowrap" title="Ask Paystack about this checkout now">
                                                    <i class="bi bi-arrow-repeat"></i> Check now
                                                </button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td colspan="8" class="text-muted">No payment attempts found.</td>
                                </tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>

                    {{ $attempts->links() }}
                </div>
            </div>
        </section>

    </main>

    <x-modal />
@endsection
