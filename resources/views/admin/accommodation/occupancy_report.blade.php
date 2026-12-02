@extends('layouts.app')

@section('title', 'TAC-GH | Accommodation Occupancy')

@php
    // Fill colour: green while there is room, amber when filling up, red when nearly full.
    $fill = function ($occupied, $capacity) {
        $percent = $capacity > 0 ? (int) round($occupied / $capacity * 100) : 0;
        $colour = $percent > 90 ? 'bg-danger' : ($percent >= 70 ? 'bg-warning' : 'bg-success');

        return [$percent, $colour];
    };
@endphp

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Accommodation Occupancy" />

        <section class="section">
            <div class="row">
                <div class="col-lg-12">

                    {{-- Overall summary for the active event --}}
                    @php [$overallPercent, $overallColour] = $fill($overall->occupied, $overall->capacity); @endphp
                    <div class="card">
                        <div class="card-body pt-3">
                            <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                                <div>
                                    <h5 class="card-title p-0 mb-1">{{ $event->name ?? 'Event' }}</h5>
                                    <div class="text-muted small">
                                        <i class="bi bi-geo-alt"></i> {{ $venue->name ?? 'Venue' }}@if($venue?->location), {{ $venue->location }}@endif
                                    </div>
                                </div>
                                <div class="d-flex align-items-center gap-2">
                                    <span class="badge {{ $overallColour }} {{ $overallColour === 'bg-warning' ? 'text-dark' : '' }} fs-6 px-3 py-2">{{ $overallPercent }}% full</span>
                                    <a href="{{ route('occupancy_report.export') }}" class="btn btn-sm btn-outline-success">
                                        <i class="bi bi-file-earmark-excel"></i> Export to Excel
                                    </a>
                                </div>
                            </div>

                            <div class="row g-3 mt-1 text-center">
                                <div class="col-4">
                                    <div class="p-2 rounded bg-light">
                                        <div class="small text-muted">Beds</div>
                                        <div class="fs-4 fw-bold">{{ number_format($overall->capacity) }}</div>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 rounded bg-light">
                                        <div class="small text-muted">Occupied</div>
                                        <div class="fs-4 fw-bold">{{ number_format($overall->occupied) }}</div>
                                    </div>
                                </div>
                                <div class="col-4">
                                    <div class="p-2 rounded bg-light">
                                        <div class="small text-muted">Vacant</div>
                                        <div class="fs-4 fw-bold text-success">{{ number_format($overall->vacant) }}</div>
                                    </div>
                                </div>
                            </div>

                            <div class="progress mt-3" style="height: 10px" role="progressbar" aria-label="Overall occupancy" aria-valuenow="{{ $overallPercent }}" aria-valuemin="0" aria-valuemax="100">
                                <div class="progress-bar {{ $overallColour }}" style="width: {{ $overallPercent }}%"></div>
                            </div>
                        </div>
                    </div>

                    @forelse($residences as $residence)
                        @php [$resPercent, $resColour] = $fill($residence->occupied, $residence->capacity); @endphp
                        <div class="card">
                            <div class="card-body">
                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                    <h5 class="card-title">{{ $residence->name }}</h5>
                                    <span class="small text-muted">{{ $residence->occupied }} / {{ $residence->capacity }} beds · {{ $resPercent }}% full</span>
                                </div>

                                <div class="table-responsive">
                                    <table class="table align-middle">
                                        <thead>
                                        <tr>
                                            <th class="no-sort">#</th>
                                            <th>Block</th>
                                            <th class="text-end">Capacity</th>
                                            <th class="text-end">Occupied</th>
                                            <th class="text-end">Vacant</th>
                                            <th style="min-width: 160px">Fill</th>
                                        </tr>
                                        </thead>
                                        <tbody>
                                        @forelse($residence->blocks->values() as $key => $block)
                                            @php [$percent, $colour] = $fill($block->occupied, $block->capacity); @endphp
                                            <tr>
                                                <td style="width: 40px">{{ $key + 1 }}</td>
                                                <td>{{ $block->name }}</td>
                                                <td class="text-end">{{ $block->capacity }}</td>
                                                <td class="text-end">{{ $block->occupied }}</td>
                                                <td class="text-end">{{ $block->vacant }}</td>
                                                <td>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <div class="progress flex-grow-1" style="height: 8px" role="progressbar" aria-label="{{ $block->name }} occupancy" aria-valuenow="{{ $percent }}" aria-valuemin="0" aria-valuemax="100">
                                                            <div class="progress-bar {{ $colour }}" style="width: {{ $percent }}%"></div>
                                                        </div>
                                                        <span class="small text-muted" style="width: 3em">{{ $percent }}%</span>
                                                    </div>
                                                </td>
                                            </tr>
                                        @empty
                                            <tr>
                                                <td colspan="6" class="text-muted">No blocks set up yet.</td>
                                            </tr>
                                        @endforelse
                                        </tbody>
                                        @if($residence->blocks->isNotEmpty())
                                            <tfoot>
                                            <tr class="fw-bold">
                                                <td></td>
                                                <td>Total</td>
                                                <td class="text-end">{{ $residence->capacity }}</td>
                                                <td class="text-end">{{ $residence->occupied }}</td>
                                                <td class="text-end">{{ $residence->vacant }}</td>
                                                <td>
                                                    <div class="d-flex align-items-center gap-2">
                                                        <div class="progress flex-grow-1" style="height: 8px" role="progressbar" aria-label="{{ $residence->name }} occupancy" aria-valuenow="{{ $resPercent }}" aria-valuemin="0" aria-valuemax="100">
                                                            <div class="progress-bar {{ $resColour }}" style="width: {{ $resPercent }}%"></div>
                                                        </div>
                                                        <span class="small" style="width: 3em">{{ $resPercent }}%</span>
                                                    </div>
                                                </td>
                                            </tr>
                                            </tfoot>
                                        @endif
                                    </table>
                                </div>
                            </div>
                        </div>
                    @empty
                        <div class="card">
                            <div class="card-body pt-3">
                                No accommodation has been set up for this venue yet.
                            </div>
                        </div>
                    @endforelse

                    <div class="small text-muted mb-4">
                        <span class="badge bg-success">&nbsp;</span> under 70% ·
                        <span class="badge bg-warning">&nbsp;</span> 70–90% ·
                        <span class="badge bg-danger">&nbsp;</span> over 90% full
                    </div>

                </div>
            </div>
        </section>

    </main><!-- End #main -->
@endsection
