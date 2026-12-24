@extends('layouts.app')

@section('title', 'TAC-GH | Confirm Payment Transfer')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Confirm Payment Transfer" />

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title mb-0">Confirm the transfer</h5>
                    <p class="small text-muted">Nothing has changed yet. Check the details, then confirm.</p>

                    @if($problems)
                        <div class="alert alert-danger">
                            <strong>This transfer can't be made:</strong>
                            <ul class="mb-0">@foreach($problems as $problem)<li>{{ $problem }}</li>@endforeach</ul>
                        </div>
                    @endif

                    <h6>Payment</h6>
                    @include('admin.finance.transfer._payment')

                    <div class="table-responsive">
                        <table class="table align-middle">
                            <thead>
                            <tr>
                                <th></th>
                                <th>Registrant</th>
                                <th>Registration No.</th>
                                <th class="text-end">Fee</th>
                                <th class="text-end">Balance now</th>
                                <th class="text-end">Balance after</th>
                            </tr>
                            </thead>
                            <tbody>
                            <tr>
                                <th>From</th>
                                <td>{{ event_registrant_name($from?->id) ?? '—' }}</td>
                                <td>{{ $from_account['record']->registration_no ?? 'Not confirmed' }}</td>
                                <td class="text-end">{{ $from_account['fee'] === null ? '—' : number_format($from_account['fee'], 2) }}</td>
                                <td class="text-end">{{ $from_account['balance'] === null ? '—' : number_format($from_account['balance'], 2) }}</td>
                                <td class="text-end fw-semibold">{{ $from_balance_after === null ? '—' : number_format($from_balance_after, 2) }}</td>
                            </tr>
                            <tr>
                                <th>To</th>
                                <td>{{ event_registrant_name($to->id) }}</td>
                                <td>{{ $to_account['record']->registration_no ?? 'Not confirmed' }}</td>
                                <td class="text-end">{{ $to_account['fee'] === null ? '—' : number_format($to_account['fee'], 2) }}</td>
                                <td class="text-end">{{ $to_account['balance'] === null ? '—' : number_format($to_account['balance'], 2) }}</td>
                                <td class="text-end fw-semibold">{{ $to_balance_after === null ? '—' : number_format($to_balance_after, 2) }}</td>
                            </tr>
                            </tbody>
                        </table>
                    </div>

                    <p><strong>Reason:</strong> {{ $reason }}</p>

                    <div class="d-flex gap-2">
                        <a href="{{ route('payment_transfer.create', $payment) }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
                        @unless($problems)
                            <form method="POST" action="{{ route('payment_transfer.store', $payment) }}"
                                  onsubmit="return confirm({{ \Illuminate\Support\Js::from('Transfer GHS '.number_format($amount, 2).' to '.event_registrant_name($to->id).'?') }})">
                                @csrf
                                <input type="hidden" name="from_stage_id" value="{{ $payment->reg_id }}">
                                <input type="hidden" name="to_stage_id" value="{{ $to->id }}">
                                <input type="hidden" name="reason" value="{{ $reason }}">
                                <button type="submit" class="btn btn-primary"><i class="bi bi-check2"></i> Confirm transfer</button>
                            </form>
                        @endunless
                    </div>
                </div>
            </div>
        </section>

    </main>
@endsection
