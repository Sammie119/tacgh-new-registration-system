@extends('layouts.app')

@section('content')
    {{-- Money figures are for Finance, System Admin and Super Admin only. --}}
    @php $canSeeMoney = auth()->user()->hasAnyRole([\App\Enums\RolesEnum::FINANCE->value, \App\Enums\RolesEnum::SYSTEMADMIN->value, \App\Enums\RolesEnum::SUPERADMIN->value]); @endphp

    <main id="main" class="main">

        <x-breadcrumbs page="Dashboard" />

        <section class="section dashboard">
            <div class="row">
                <div class="col-12">
                    <div class="row">
                        <!-- Sales Card -->
                        <div class="col-xxl-4 col-md-6">
                            <div class="card info-card sales-card">

                                <div class="filter">
                                    <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                        <li class="dropdown-header text-start">
                                            <h6>Goto</h6>
                                        </li>

                                        @if(can_open_route('all_registrant'))

                                        <li><a class="dropdown-item" href="{{ route('all_registrant') }}">Registrants</a></li>

                                        @endif
                                    </ul>
                                </div>

                                <div class="card-body">
                                    <h5 class="card-title">Registrants <span>| {{ $reg_stage }}</span></h5>

                                    <div class="d-flex align-items-center">
                                        <div class="card-icon rounded-circle d-flex align-items-center justify-content-center">
                                            <i class="bi bi-people"></i>
                                        </div>
                                        <div class="ps-3">
                                            <h6>{{ $confirmed }}</h6>
                                            <span class="text-success small pt-1 fw-bold">{{ ($reg_stage == 0) ? 0 : round((($confirmed/$reg_stage) * 100), 2) }}%</span> <span class="text-muted small pt-2 ps-1">Confirmed</span>

                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div><!-- End Sales Card -->

                        @if($canSeeMoney)
                        <!-- Revenue Card -->
                        <div class="col-xxl-4 col-md-6">
                            <div class="card info-card revenue-card">

                                <div class="filter">
                                    <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                        <li class="dropdown-header text-start">
                                            <h6>Goto</h6>
                                        </li>

                                        @if(can_open_route('payments'))

                                        <li><a class="dropdown-item" href="{{ route('payments') }}">Online Payments</a></li>

                                        @endif
                                        @if(can_open_route('financial_entries'))
                                        <li><a class="dropdown-item" href="{{ route('financial_entries') }}">Financial Entries</a></li>
                                        @endif
                                    </ul>
                                </div>

                                <div class="card-body">
                                    <h5 class="card-title">Revenue <span>| Total</span></h5>

                                    <div class="d-flex align-items-center">
                                        <div class="card-icon rounded-circle d-flex align-items-center justify-content-center">
                                            ₵
                                        </div>
                                        <div class="ps-3">
                                            <h6>GH₵{{ number_format($payments + $revenue, 2) }}</h6>
                                            <span class="text-success small pt-1 fw-bold">Online: {{ number_format($payments, 2) }}</span> <span class="text-success small pt-1 fw-bold">Income: {{ number_format($revenue, 2) }}</span>
                                        </div>
                                    </div>
                                </div>

                            </div>
                        </div><!-- End Revenue Card -->
                        @endif

                        <!-- Customers Card -->
                        <div class="col-xxl-4 col-xl-12">

                            <div class="card info-card customers-card">

                                <div class="filter">
                                    <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                        <li class="dropdown-header text-start">
                                            <h6>Goto</h6>
                                        </li>

                                        @if(can_open_route('allocate_room'))

                                        <li><a class="dropdown-item" href="{{ route('allocate_room') }}">Rooms</a></li>

                                        @endif
                                    </ul>
                                </div>

                                <div class="card-body">
                                    <h5 class="card-title">Residents <span>| Beds</span></h5>

                                    <div class="d-flex align-items-center">
                                        <div class="card-icon rounded-circle d-flex align-items-center justify-content-center">
                                            <i class="ri-hotel-bed-fill fs-1"></i>
                                        </div>
                                        <div class="ps-3">
                                            <h6>{{ $total_beds }}</h6>
                                            <span class="text-danger small pt-1 fw-bold">{{ ($total_beds == 0) ? 0 : round((($beds_occupied/$total_beds) * 100), 2) }}%</span> <span class="text-muted small pt-2 ps-1">Occupied</span>

                                        </div>
                                    </div>

                                </div>
                            </div>

                        </div><!-- End Customers Card -->
                    </div>
                </div>

                <!-- Left side columns -->
                <div class="col-lg-8">
                    <div class="row">
                        <!-- Reports -->
                        <div class="col-6">
                            <div class="card">
                                <div class="filter">
                                    <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                        <li class="dropdown-header text-start">
                                            <h6>Goto</h6>
                                        </li>

                                        @if(can_open_route('all_registrant'))

                                        <li><a class="dropdown-item" href="{{ route('all_registrant') }}">Registration</a></li>

                                        @endif
                                    </ul>
                                </div>
                                <div class="card-body">
                                    <h5 class="card-title">Registration</h5>

                                    <!-- Doughnut Chart -->
                                    <canvas id="doughnutChart" style="max-height: 400px;"></canvas>
                                    <script>
                                        document.addEventListener("DOMContentLoaded", () => {
                                            new Chart(document.querySelector('#doughnutChart'), {
                                                type: 'doughnut',
                                                data: {
                                                    labels: [
                                                        'Male',
                                                        'Female'
                                                    ],
                                                    datasets: [{
                                                        label: 'Gender',
                                                        data: [
                                                            {{ $total_males }},
                                                            {{ $confirmed - $total_males }}
                                                        ],
                                                        backgroundColor: [
                                                            'rgb(255, 99, 132)',
                                                            'rgb(54, 162, 235)'
                                                        ],
                                                        hoverOffset: 4
                                                    }]
                                                }
                                            });
                                        });
                                    </script>
                                    <!-- End Doughnut CHart -->

                                </div>
                            </div>
                        </div>
                        @if($canSeeMoney)
                        <div class="col-6">
                            <div class="card">
                                <div class="filter">
                                    <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                                    <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                        <li class="dropdown-header text-start">
                                            <h6>Goto</h6>
                                        </li>

                                        @if(can_open_route('payments'))

                                        <li><a class="dropdown-item" href="{{ route('payments') }}">Online Payments</a></li>

                                        @endif
                                        @if(can_open_route('financial_entries'))
                                        <li><a class="dropdown-item" href="{{ route('financial_entries') }}">Financial Entries</a></li>
                                        @endif
                                    </ul>
                                </div>

                                <div class="card-body">
                                    <h5 class="card-title">Revenue</h5>

                                    <!-- Pie Chart -->
                                    <canvas id="pieChart" style="max-height: 400px;"></canvas>
                                    <script>
                                        document.addEventListener("DOMContentLoaded", () => {
                                            new Chart(document.querySelector('#pieChart'), {
                                                type: 'pie',
                                                data: {
                                                    labels: [
                                                        'Online Payments',
                                                        'Income'
                                                    ],
                                                    datasets: [{
                                                        label: 'Revenue',
                                                        data: [
                                                            {{ $payments }},
                                                            {{ $revenue }}
                                                        ],
                                                        backgroundColor: [
                                                            'rgb(54, 162, 235)',
                                                            'rgb(255, 205, 86)'
                                                        ],
                                                        hoverOffset: 4
                                                    }]
                                                }
                                            });
                                        });
                                    </script>
                                    <!-- End Pie CHart -->

                                </div>
                            </div>
                        </div>
                        @endif
                    </div>
                    {{-- Registrations per day --}}
                    <div class="row">
                        <div class="col-12">
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title">Registrations <span>| per day</span></h5>
                                    @if($registrations_per_day->isEmpty())
                                        <p class="text-muted">No registrations yet for this event.</p>
                                    @else
                                        <div id="registrationsPerDayChart" data-days='@json($registrations_per_day->keys())' data-totals='@json($registrations_per_day->values())'></div>
                                    @endif
                                </div>
                            </div>
                        </div>

                        @if($canSeeMoney)
                        {{-- Money collected vs expected --}}
                        <div class="col-md-6">
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title">Fees <span>| collected vs expected</span></h5>
                                    @php $collectedPercent = $fees_expected > 0 ? min(100, round($fees_collected / $fees_expected * 100)) : 0; @endphp
                                    <div id="feesChart" data-collected="{{ $fees_collected }}" data-outstanding="{{ max($fees_expected - $fees_collected, 0) }}"></div>
                                    <div class="text-center small text-muted">
                                        GHS {{ number_format($fees_collected, 2) }} of GHS {{ number_format($fees_expected, 2) }} collected ({{ $collectedPercent }}%)
                                    </div>
                                </div>
                            </div>
                        </div>

                        @endif

                        {{-- Bed occupancy gauge --}}
                        <div class="col-md-6">
                            <div class="card">
                                <div class="card-body">
                                    <h5 class="card-title">Beds <span>| occupied</span></h5>
                                    @php $bedPercent = $total_beds > 0 ? min(100, round($beds_in_use / $total_beds * 100)) : 0; @endphp
                                    <div id="bedsChart" data-percent="{{ $bedPercent }}"></div>
                                    <div class="text-center small text-muted">
                                        {{ number_format($beds_in_use) }} of {{ number_format($total_beds) }} beds in use
                                        @if(can_open_route('occupancy_report'))
                                            · <a href="{{ route('occupancy_report') }}">Occupancy report</a>
                                        @endif
                                    </div>
                                </div>
                            </div>
                        </div>
                    </div>

                    <script>
                        document.addEventListener("DOMContentLoaded", () => {
                            const perDay = document.querySelector('#registrationsPerDayChart');
                            if (perDay) {
                                new ApexCharts(perDay, {
                                    // Bars, not a smoothed line: days with no sign-ups simply have no bar.
                                    chart: { type: 'bar', height: 260, toolbar: { show: false }, zoom: { enabled: false } },
                                    series: [{ name: 'Registrations', data: JSON.parse(perDay.dataset.totals) }],
                                    xaxis: { type: 'datetime', categories: JSON.parse(perDay.dataset.days) },
                                    yaxis: { labels: { formatter: v => Math.round(v) } },
                                    plotOptions: { bar: { columnWidth: '60%', borderRadius: 3 } },
                                    dataLabels: { enabled: false },
                                    colors: ['#4154f1'],
                                    tooltip: { x: { format: 'dd MMM yyyy' } },
                                }).render();
                            }

                            const fees = document.querySelector('#feesChart');
                            if (fees) {
                                new ApexCharts(fees, {
                                    chart: { type: 'donut', height: 240 },
                                    series: [Number(fees.dataset.collected), Number(fees.dataset.outstanding)],
                                    labels: ['Collected', 'Outstanding'],
                                    colors: ['#2eca6a', '#ff771d'],
                                    legend: { position: 'bottom' },
                                    dataLabels: { enabled: false },
                                    tooltip: { y: { formatter: v => 'GHS ' + Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 }) } },
                                }).render();
                            }

                            const beds = document.querySelector('#bedsChart');
                            if (beds) {
                                const percent = Number(beds.dataset.percent);
                                new ApexCharts(beds, {
                                    chart: { type: 'radialBar', height: 240 },
                                    series: [percent],
                                    labels: ['Beds in use'],
                                    colors: [percent > 90 ? '#dc3545' : (percent >= 70 ? '#ffc107' : '#2eca6a')],
                                    plotOptions: { radialBar: { hollow: { size: '60%' }, dataLabels: { value: { formatter: v => Math.round(v) + '%' } } } },
                                }).render();
                            }
                        });
                    </script>
                </div><!-- End Left side columns -->

                <!-- Right side columns -->
                <div class="col-lg-4">

                    <!-- Recent Activity -->
                    <div class="card">
                        <div class="filter">
                            <a class="icon" href="#" data-bs-toggle="dropdown"><i class="bi bi-three-dots"></i></a>
                            <ul class="dropdown-menu dropdown-menu-end dropdown-menu-arrow">
                                <li class="dropdown-header text-start">
                                    <h6>Goto</h6>
                                </li>

                                @if(can_open_route('downloads'))

                                <li><a class="dropdown-item" href="{{ route('downloads') }}">Downloads</a></li>

                                @endif
                            </ul>
                        </div>

                        <div class="card-body">
                            <h5 class="card-title">Downloads <span>| Documents</span></h5>

                            <div class="activity">
                                @forelse($downloads as $download)
                                    <div class="activity-item d-flex">
                                        <div class="activite-label">{{ $download->download_count }} dwlds</div>
                                        <i class='bi bi-circle-fill activity-badge text-success align-self-start'></i>
                                        <div class="activity-content">
                                            <a href="{{ route('registrant.download.file', $download->id) }}" class="fw-bold text-dark">{{ $download->file_name }}</a>
                                        </div>
                                    </div><!-- End activity item-->
                                @empty
                                    <div class="activity-item d-flex">
                                        <div class="activite-label">0 dwlds</div>
                                        <i class='bi bi-circle-fill activity-badge text-success align-self-start'></i>
                                        <div class="activity-content">
                                            No Data Found
                                        </div>
                                    </div><!-- End activity item-->
                                @endforelse
                            </div>

                        </div>
                    </div><!-- End Recent Activity -->

                </div><!-- End Right side columns -->

            </div>
        </section>

    </main><!-- End #main -->

@endsection


