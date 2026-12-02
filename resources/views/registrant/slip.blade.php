<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Registration Slip | {{ $registrant->registration_no }}</title>
    <link href="{{ asset('assets/img/favicon.png') }}" rel="icon">
    <link href="{{ asset('assets/vendor/bootstrap/css/bootstrap.min.css') }}" rel="stylesheet">
    <link href="{{ asset('assets/vendor/bootstrap-icons/bootstrap-icons.css') }}" rel="stylesheet">
    <style>
        body { background: #f1f4fa; }
        .slip { max-width: 760px; margin: 2rem auto; background: #fff; border-radius: .75rem; box-shadow: 0 4px 24px rgba(1, 41, 112, .08); overflow: hidden; }
        .slip-head { background: #012970; color: #fff; padding: 1.5rem 2rem; }
        .slip-head img { height: 42px; background: #fff; border-radius: .35rem; padding: 4px 8px; }
        .slip-body { padding: 1.75rem 2rem; }
        .regno { font-size: 1.6rem; letter-spacing: .05em; font-weight: 700; color: #012970; }
        .slip dt { font-weight: 500; color: #6c757d; }
        .slip dd { font-weight: 600; }
        @media print {
            body { background: #fff; }
            .slip { box-shadow: none; margin: 0; max-width: none; }
            .slip-head { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
            .no-print { display: none !important; }
        }
    </style>
</head>
<body>
    <div class="slip">
        <div class="slip-head d-flex justify-content-between align-items-center flex-wrap gap-2">
            <div>
                <div class="small text-uppercase opacity-75">Registration Slip</div>
                <h1 class="h4 mb-0">{{ $event->name ?? 'Event' }}</h1>
                @if($event)
                    <div class="small opacity-75">
                        {{ \Carbon\Carbon::parse($event->start_date)->format('j M Y') }}
                        @if($event->end_date) – {{ \Carbon\Carbon::parse($event->end_date)->format('j M Y') }} @endif
                        @if($venue) · {{ $venue->name }}@if($venue->location), {{ $venue->location }}@endif @endif
                    </div>
                @endif
            </div>
            <img src="{{ asset('assets/img/logo5.png') }}" alt="TAC-GH">
        </div>

        <div class="slip-body">
            <div class="d-flex justify-content-between align-items-start flex-wrap gap-3 mb-4">
                <div>
                    <div class="small text-muted">Name</div>
                    <div class="h5 mb-0">{{ $name }}</div>
                </div>
                <div class="text-end">
                    <div class="small text-muted">Registration No.</div>
                    <div class="regno">{{ $registrant->registration_no }}</div>
                </div>
            </div>

            <dl class="row mb-0">
                <dt class="col-sm-4">Login token</dt>
                <dd class="col-sm-8">{{ $stage->token }}</dd>

                <dt class="col-sm-4">Phone</dt>
                <dd class="col-sm-8">{{ $stage->phone_number }}</dd>

                <dt class="col-sm-4">Room</dt>
                <dd class="col-sm-8">{{ $room ?? 'Not yet allocated' }}</dd>

                <dt class="col-sm-4">Check-in</dt>
                <dd class="col-sm-8">{{ $registrant->check_in ?: '—' }}</dd>

                <dt class="col-sm-4">Total fee</dt>
                <dd class="col-sm-8">GHS {{ number_format((float) $registrant->total_fee, 2) }}</dd>

                <dt class="col-sm-4">Amount paid</dt>
                <dd class="col-sm-8">GHS {{ number_format($paid, 2) }}</dd>

                <dt class="col-sm-4">Balance</dt>
                <dd class="col-sm-8">
                    GHS {{ number_format($balance, 2) }}
                    @if($balance <= 0)
                        <span class="badge bg-success ms-1">Paid in full</span>
                    @else
                        <span class="badge bg-warning text-dark ms-1">Balance due</span>
                    @endif
                </dd>
            </dl>

            <hr>
            <div class="small text-muted">Please bring this slip (printed or on your phone) to the registration desk. Printed {{ now()->format('j M Y, g:i a') }}.</div>

            <div class="d-flex gap-2 mt-4 no-print">
                <button type="button" class="btn btn-primary" onclick="window.print()"><i class="bi bi-printer"></i> Print / Save as PDF</button>
                <a href="{{ route('registrant_page') }}" class="btn btn-outline-secondary"><i class="bi bi-arrow-left"></i> Back</a>
            </div>
        </div>
    </div>
</body>
</html>
