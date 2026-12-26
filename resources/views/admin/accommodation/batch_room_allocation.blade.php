@extends('layouts.app')

@section('title', 'TAC-GH | Batch Room Allocation')

@section('content')
    <main id="main" class="main">

        <div class="pagetitle">
            <h1>Batch Room Allocation</h1>
            <nav>
                <ol class="breadcrumb">
                    <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Dashboard</a></li>
                    <li class="breadcrumb-item active">Batch Room Allocation</li>
                </ol>
            </nav>
        </div><!-- End Page Title -->

        <x-notify-error :messages="$errors->all()" />
        <x-notify-error :messages="Session::get('success')" :type="1"/>
        <x-notify-error :messages="Session::get('error')" :type="2"/>

        <section class="section">
            <div class="row">
                <div class="col-lg-12">

                    <div class="card">
                        <div class="card-body">
                            <h5 class="card-title">Batches</h5>

                            <p class="small text-muted mb-2">
                                Counts are for members who asked for accommodation. <strong>Eligible now</strong> = confirmed, paid in full or cleared by finance,
                                aged 6 or over and not yet in a room - the people "Assign Rooms" will try to place.
                            </p>
                            <form method="GET" action="{{ route('batch_room_allocation') }}" class="row g-2 mb-3">
                                <div class="col-auto">
                                    <input
                                        type="text"
                                        name="search"
                                        class="form-control"
                                        placeholder="Batch no., coordinator email or phone"
                                        value="{{ $search }}"
                                        style="min-width: 300px"
                                    />
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary">Search</button>
                                    @if($search !== '')
                                        <a href="{{ route('batch_room_allocation') }}" class="btn btn-outline-secondary">Clear</a>
                                    @endif
                                </div>
                            </form>

                            <x-result-count :paginator="$batches" label="batches" />
                            <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                <tr>
                                    <th class="no-sort">#</th>
                                    <th>Batch No.</th>
                                    <th>Coordinator</th>
                                    <th class="text-center">Need a room</th>
                                    <th class="text-center">Placed</th>
                                    <th class="text-center">Eligible now</th>
                                    <th class="text-center">Awaiting payment</th>
                                    <th class="text-center">Not confirmed</th>
                                    <th class="text-center" title="Children under 6 stay with a parent and aren't placed automatically">Under 6</th>
                                    <th class="no-sort">Members</th>
                                    <th class="no-sort">Action</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($batches as $key => $batch)
                                    @php
                                        $counts = $status_counts[$batch->batch_no] ?? collect();
                                        $needing = $counts->sum();
                                        $eligibleCount = $counts['eligible'] ?? 0;
                                        $placedCount = $counts['placed'] ?? 0;
                                        $youngCount = ($counts['under_6'] ?? 0) + ($counts['no_age'] ?? 0);
                                    @endphp
                                    <tr data-batch="{{ $batch->batch_no }}">
                                        <td style="width: 40px">{{ $batches->firstItem() + $key }}</td>
                                        <td class="text-nowrap">{{ $batch->batch_no }}</td>
                                        <td class="small">
                                            <div>{{ $batch->email }}</div>
                                            <div class="text-muted">{{ $batch->phone_number }}</div>
                                        </td>
                                        <td class="text-center">{{ $needing }}</td>
                                        <td class="text-center">
                                            {{ $placedCount }}
                                            @if($needing > 0 && $placedCount === $needing)
                                                <i class="bi bi-check-circle-fill text-success" title="Everyone who needs a room has one"></i>
                                            @endif
                                        </td>
                                        <td class="text-center">
                                            @if($eligibleCount)
                                                <span class="badge bg-success">{{ $eligibleCount }}</span>
                                            @else
                                                0
                                            @endif
                                        </td>
                                        <td class="text-center">{{ $counts['awaiting_payment'] ?? 0 }}</td>
                                        <td class="text-center">{{ $counts['unconfirmed'] ?? 0 }}</td>
                                        <td class="text-center" @if($counts['no_age'] ?? 0) title="{{ $counts['no_age'] }} with no age on record" @endif>{{ $youngCount }}</td>
                                        <td style="width: 100px">
                                            <x-button
                                                type='button'
                                                class="btn-info btn-sm"
                                                icon="bi bi-people-fill"
                                                name="View"
                                                data-bs-toggle="modal"
                                                data-bs-target="#exampleModal"
                                                data-bs-title="Batch {{ $batch->batch_no }}"
                                                data-bs-url="/execute_form/view/batch_registrants/{{ $batch->batch_no }}"
                                                data-bs-size="modal-lg"
                                                title="Every member of this batch, their status and room"
                                            />
                                        </td>
                                        <td style="width: 150px">
                                            @if($eligibleCount > 0 && page_writable())
                                                <form method="POST" action="{{ route('batch_room_allocation.assign') }}">
                                                    @csrf
                                                    <input type="hidden" name="batch_no" value="{{ $batch->batch_no }}">
                                                    <x-button
                                                        type="submit"
                                                        class="btn-success btn-sm"
                                                        icon="ri-hotel-bed-fill fs-5"
                                                        name="Assign Rooms"
                                                        title="Try to place the {{ $eligibleCount }} eligible member(s) automatically"
                                                    />
                                                </form>
                                            @else
                                                <span class="text-muted">&mdash;</span>
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="11">{{ $search !== '' ? 'No batches match "'.$search.'".' : 'No batches for this event yet.' }}</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                            </div>

                            {{ $batches->links() }}
                        </div>
                    </div>

                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <x-modal />
@endsection
