@extends('layouts.app')

@section('title', 'TAC-GH | Registration Demographics')

@section('content')
    @php
        $percent = fn ($count, $of) => $of > 0 ? number_format($count / $of * 100, 1).'%' : '0%';
        $genderTotal = $gender_counts->sum();
        $ageTotal = array_sum($age_brackets);
        // [title, first column heading, counts, id => name (null: the key is the label)]
        $breakdowns = [
            ['Nationality', 'Nationality', $nationality_counts, $country_names],
            ['Country of Residence', 'Country', $residence_counts, $country_names],
            ['Profession', 'Profession', $profession_counts, $dropdown_names],
            ['Accommodation Type', 'Accommodation Type', $accommodation_type_counts, $fee_type_names],
            ['Registration Fee Type', 'Registration Fee Type', $registration_fee_type_counts, $fee_type_names],
            ['Position Held', 'Position Held', $position_counts, $dropdown_names],
            ['Marital Status', 'Marital Status', $marital_status_counts, $dropdown_names],
            ['Attendance Type', 'Type', $attendance_counts, null],
        ];
    @endphp

    <style>
        @media print {
            @page { size: A4 portrait; margin: 12mm; }
            #header, #sidebar, #footer, .back-to-top, .pagetitle { display: none !important; }
            #main { margin: 0 !important; padding: 0 !important; }
            body { background: #fff !important; }
            .demographics .card { box-shadow: none !important; border: 1px solid #ccc; margin-bottom: 10px; break-inside: avoid; page-break-inside: avoid; }
            .demographics .card-body { padding: 8px 12px; }
            .demographics .card-title { padding: 4px 0 6px; font-size: 15px; }
            .demographics .table { font-size: 12px; margin-bottom: 0; }
            .demographics .table td, .demographics .table th { padding: 2px 6px; }
            .demographics canvas { max-height: 220px !important; }
        }
    </style>

    <main id="main" class="main demographics">

        <div class="d-flex flex-wrap align-items-start justify-content-between gap-2">
            <x-breadcrumbs page="Registration Demographics" />
            <button type="button" class="btn btn-outline-primary d-print-none" onclick="window.print()">
                <i class="bi bi-printer"></i> Print
            </button>
        </div>

        {{-- Only on paper. --}}
        <div class="d-none d-print-block text-center mb-3">
            <img src="{{ asset('assets/img/logo2.png') }}" alt="logo" style="max-height: 60px">
            <h3 class="mt-2 mb-1">Registration Demographics</h3>
            <div class="fw-semibold">{{ $event->name ?? '' }}</div>
            <div class="small text-muted">Printed {{ now()->format('j M Y, g:i a') }} by {{ auth()->user()->name ?? '' }}</div>
        </div>

        <section class="section">
            <div class="row">
                @foreach(['Total Registrants' => $total, 'Confirmed' => $confirmed_counts['Yes'] ?? 0, 'Pending' => $confirmed_counts['No'] ?? 0] as $label => $value)
                    <div class="col-4">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">{{ $label }}</h5>
                                <h6 class="fs-1 fw-bold mb-0">{{ $value }}</h6>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>

            <p class="small text-muted mb-3">
                <i class="bi bi-info-circle me-1"></i>
                Charts and tables below count <strong>confirmed registrants only</strong> ({{ number_format($counted) }}).
            </p>

            <div class="row">
                <div class="col-md-6">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Gender</h5>
                            <canvas id="genderChart" style="max-height: 300px;"></canvas>
                            <table class="table table-sm mt-3">
                                <thead><tr><th>Gender</th><th class="text-end">Count</th><th class="text-end">%</th></tr></thead>
                                <tbody>
                                @foreach($gender_counts as $genderId => $count)
                                    <tr>
                                        <td>{{ $dropdown_names[$genderId] ?? 'Unknown' }}</td>
                                        <td class="text-end">{{ number_format($count) }}</td>
                                        <td class="text-end">{{ $percent($count, $genderTotal) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>

                <div class="col-md-6">
                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Age Brackets</h5>
                            <canvas id="ageChart" style="max-height: 300px;"></canvas>
                            <table class="table table-sm mt-3">
                                <thead><tr><th>Age</th><th class="text-end">Count</th><th class="text-end">%</th></tr></thead>
                                <tbody>
                                @foreach($age_brackets as $label => $count)
                                    <tr>
                                        <td>{{ $label }}</td>
                                        <td class="text-end">{{ number_format($count) }}</td>
                                        <td class="text-end">{{ $percent($count, $ageTotal) }}</td>
                                    </tr>
                                @endforeach
                                </tbody>
                            </table>
                        </div>
                    </div>
                </div>
            </div>

            <div class="row">
                @foreach($breakdowns as [$title, $heading, $counts, $names])
                    <div class="col-md-6">
                        <div class="card">
                            <div class="card-body">
                                <h5 class="card-title">{{ $title }}</h5>
                                <table class="table table-sm">
                                    <thead>
                                    <tr>
                                        <th>{{ $heading }}</th>
                                        <th class="text-end">Count</th>
                                    </tr>
                                    </thead>
                                    <tbody>
                                    @forelse($counts as $key => $count)
                                        <tr>
                                            <td>{{ $names === null ? ($key ?: 'Unknown') : ($names[$key] ?? 'Unknown') }}</td>
                                            <td class="text-end">{{ number_format($count) }}</td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="2">No Data Found</td>
                                        </tr>
                                    @endforelse
                                    </tbody>
                                </table>
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </section>

    </main><!-- End #main -->

    <script>
        document.addEventListener("DOMContentLoaded", () => {
            // No animation, so a chart is complete the moment the page is printed.
            const charts = [
                new Chart(document.querySelector('#genderChart'), {
                    type: 'doughnut',
                    data: {
                        labels: [
                            @foreach($gender_counts as $genderId => $count)
                                '{{ $dropdown_names[$genderId] ?? 'Unknown' }}',
                            @endforeach
                        ],
                        datasets: [{
                            label: 'Gender',
                            data: [
                                @foreach($gender_counts as $count)
                                    {{ $count }},
                                @endforeach
                            ],
                            backgroundColor: ['rgb(255, 99, 132)', 'rgb(54, 162, 235)', 'rgb(255, 205, 86)', 'rgb(75, 192, 192)'],
                            hoverOffset: 4
                        }]
                    },
                    options: {animation: false}
                }),
                new Chart(document.querySelector('#ageChart'), {
                    type: 'bar',
                    data: {
                        labels: [
                            @foreach($age_brackets as $label => $count)
                                '{{ $label }}',
                            @endforeach
                        ],
                        datasets: [{
                            label: 'Registrants',
                            data: [
                                @foreach($age_brackets as $count)
                                    {{ $count }},
                                @endforeach
                            ],
                            backgroundColor: 'rgb(54, 162, 235)'
                        }]
                    },
                    options: {animation: false}
                }),
            ];
            // Redraw at the printed size, then back at the screen size.
            const resize = () => charts.forEach(chart => chart.resize());
            window.addEventListener('beforeprint', resize);
            window.addEventListener('afterprint', resize);
        });
    </script>
@endsection
