@extends('layouts.guest')

@section('title', 'Registration Demographics – '.$label)

@section('content')
    @php
        $total = $rows->count();
        $period = $event && $event->start_date
            ? \Carbon\Carbon::parse($event->start_date)->format('j M Y').($event->end_date ? ' – '.\Carbon\Carbon::parse($event->end_date)->format('j M Y') : '')
            : null;
    @endphp

    <style>
        body { background: #fff; color: #000; }
        .print-sheet { max-width: 800px; margin: 24px auto; font-size: 13px; }
        .print-sheet table { width: 100%; border-collapse: collapse; }
        .print-sheet th, .print-sheet td { border: 1px solid #999; padding: 4px 8px; }
        .print-sheet thead th { background: #eee; }
        .print-sheet thead { display: table-header-group; } /* header row on every page */
        .print-sheet tr { break-inside: avoid; page-break-inside: avoid; }
        @media print {
            @page { size: A4 portrait; margin: 12mm; }
            .back-to-top, .no-print { display: none !important; }
            .print-sheet { margin: 0; max-width: none; }
            .print-sheet thead th { -webkit-print-color-adjust: exact; print-color-adjust: exact; }
        }
    </style>

    <div class="print-sheet">
        <div class="no-print text-end mb-3">
            <button type="button" class="btn btn-primary btn-sm" onclick="window.print()"><i class="bi bi-printer"></i> Print</button>
            <button type="button" class="btn btn-outline-secondary btn-sm" onclick="window.close()">Close</button>
        </div>

        <div class="text-center mb-3">
            <img src="{{ asset('assets/img/logo2.png') }}" alt="logo" style="max-height: 60px">
            <h4 class="mt-2 mb-1">Registration Demographics: {{ $label }}</h4>
            @if($event)
                <div class="fw-semibold">{{ $event->name }}</div>
            @endif
            @if($period)
                <div>Report period: {{ $period }}</div>
            @endif
            <div class="small text-muted">Printed {{ now()->format('j M Y, g:i a') }} by {{ auth()->user()->name ?? '' }}</div>
            @if($search !== '')
                <div class="small">Filtered by search: “{{ $search }}”</div>
            @endif
        </div>

        <table>
            <thead>
            <tr>
                <th style="width: 45px">#</th>
                <th>Full name</th>
                <th style="width: 150px">Phone number</th>
                <th>Room</th>
            </tr>
            </thead>
            <tbody>
            @forelse($rows as $i => $row)
                <tr>
                    <td>{{ $i + 1 }}</td>
                    <td>{{ $row->name }}</td>
                    <td>{{ $row->phone ?: '—' }}</td>
                    <td>{{ $row->room ?? 'Not Assigned' }}</td>
                </tr>
            @empty
                <tr>
                    <td colspan="4" class="text-center">{{ $search !== '' ? 'No registrants match “'.$search.'”.' : 'No registrants in this category.' }}</td>
                </tr>
            @endforelse
            </tbody>
        </table>

        <p class="fw-bold mt-2">Total: {{ number_format($total) }} {{ \Illuminate\Support\Str::plural('registrant', $total) }}</p>
    </div>

    <script>window.addEventListener('load', () => window.print());</script>
@endsection
