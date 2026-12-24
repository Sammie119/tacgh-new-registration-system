@extends('layouts.app')

@section('title', 'TAC-GH | Transfer Payment')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Transfer Payment" />

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <h5 class="card-title mb-0">Transfer a payment</h5>
                    <p class="small text-muted">
                        Moves the whole payment to another registrant, e.g. money paid under the wrong person. It still counts only once,
                        and the transfer is kept in both registrants' payment history. You will review it before anything changes.
                    </p>

                    <x-notify-error :messages="$errors->all()" />

                    <div class="row g-4">
                        <div class="col-lg-6">
                            <h6>Payment</h6>
                            @include('admin.finance.transfer._payment')

                            <h6>Currently on</h6>
                            <table class="table table-sm">
                                <tbody>
                                <tr><th style="width: 200px">Registrant</th><td>{{ event_registrant_name($from?->id) ?? '—' }}</td></tr>
                                <tr><th>Registration No.</th><td>{{ $from_account['record']->registration_no ?? 'Not confirmed' }}</td></tr>
                                <tr><th>Paid / Fee</th><td>GHS {{ number_format($from_account['paid'], 2) }} / {{ $from_account['fee'] === null ? '—' : 'GHS '.number_format($from_account['fee'], 2) }}</td></tr>
                                </tbody>
                            </table>
                        </div>

                        <div class="col-lg-6">
                            <h6>Transfer to</h6>
                            <form method="POST" action="{{ route('payment_transfer.review', $payment) }}">
                                @csrf
                                <div class="mb-3">
                                    <label for="receiver" class="form-label">Receiving registrant <span class="text-danger">*</span></label>
                                    <input type="text" id="receiver" name="receiver" list="receivers" class="form-control" required
                                           value="{{ old('receiver') }}" placeholder="Type a name or registration number" autocomplete="off">
                                    <datalist id="receivers">
                                        @foreach($receivers as $r)
                                            <option value="{{ $r['registration_no'] }}">{{ $r['label'] }}</option>
                                        @endforeach
                                    </datalist>
                                    <div class="form-text">Only confirmed registrants of this event are listed, with what they still owe.</div>
                                </div>
                                <div class="mb-3">
                                    <label for="reason" class="form-label">Reason <span class="text-danger">*</span></label>
                                    <input type="text" id="reason" name="reason" class="form-control" required maxlength="255"
                                           value="{{ old('reason') }}" placeholder="e.g. Paid under the wrong name">
                                </div>
                                <a href="{{ route('payments') }}" class="btn btn-outline-secondary">Cancel</a>
                                <button type="submit" class="btn btn-primary"><i class="bi bi-arrow-right"></i> Review transfer</button>
                            </form>
                        </div>
                    </div>
                </div>
            </div>
        </section>

    </main>
@endsection
