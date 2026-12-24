@extends('layouts.app')

@section('title', 'TAC-GH | All Registrants')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="All Registrants" />

        <section class="section">
            <div class="row">
                <div class="col-lg-12">

                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center">
                                <h5 class="card-title">All Registrants</h5>
                            </div>

                            <x-notify-error :messages="$errors->all()" />

                            <form method="GET" action="{{ route('all_registrant') }}" class="row g-2 mb-3">
                                <div class="col-auto">
                                    <input
                                        type="text"
                                        name="search"
                                        class="form-control"
                                        placeholder="Search by name, phone or reg. #"
                                        value="{{ $search }}"
                                    />
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary">Search</button>
                                    @if($search)
                                        <a href="{{ route('all_registrant') }}" class="btn btn-outline-secondary">Clear</a>
                                    @endif
                                </div>
                                <div class="col-auto ms-auto">
                                    <a href="{{ route('all_registrant.export', array_filter(['search' => $search])) }}" class="btn btn-outline-success">
                                        <i class="bi bi-file-earmark-excel"></i> Export to Excel
                                    </a>
                                </div>
                            </form>

                            <x-result-count :paginator="$registrants" label="registrants" />
                            <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                <tr>
                                    <th class="no-sort">#</th>
                                    <th>Name</th>
                                    <th>Reg. No.</th>
                                    <th>Gender</th>
                                    <th>Phone</th>
                                    <th>Room</th>
                                    <th>Attendance</th>
                                    <th class="no-sort text-end">Action</th>
                                </tr>
                                </thead>
                                <tbody>
                                @php $canEditRegistrants = can_write([\App\Enums\RolesEnum::SYSTEMADMIN, \App\Enums\RolesEnum::SUPERADMIN, \App\Enums\RolesEnum::REGISTRAR]); @endphp
                                @forelse($registrants as $key => $registrant)
                                    @php
                                        $confirmed_registrant = $registrant->stage;
                                        $registrant_name = strtoupper(trim(title_names($registrant->title, $dropdown_names).' '.$registrant->first_name.' '.$registrant->other_names.' '.$registrant->surname));
                                        $checkedInAt = $confirmed_registrant?->check_in ? \Carbon\Carbon::parse($confirmed_registrant->check_in) : null;
                                        $checkedOutAt = $confirmed_registrant?->check_out ? \Carbon\Carbon::parse($confirmed_registrant->check_out) : null;
                                        $checkedInBy = $check_in_by_names[$confirmed_registrant->check_in_by ?? null] ?? null;
                                    @endphp

                                    <tr class="registrant_{{ $registrant->id }}">
                                        <td style="width: 50px">{{ $registrants->firstItem() + $key }}</td>
                                        <td>
                                            <a href="#"
                                               data-bs-toggle="modal"
                                               data-bs-target="#exampleModal"
                                               data-bs-title="Registrant Details"
                                               data-bs-url="/execute_form/view/registrant_details/{{ $registrant->id }}"
                                               data-bs-size="modal-xl"
                                               title="View Details"
                                            >{{ $registrant_name }}</a>
                                        </td>
                                        <td class="text-nowrap">{{ $confirmed_registrant->registration_no ?? '—' }}</td>
                                        <td>{{ $dropdown_names[$registrant->gender] ?? null }}</td>
                                        <td class="text-nowrap">{{ $registrant->phone_number }}</td>
                                        <td class="small">{{ $room_names[$confirmed_registrant->room_no ?? null] ?? '—' }}</td>
                                        <td class="small" data-attendance="{{ $checkedOutAt ? 'out' : ($checkedInAt ? 'in' : 'none') }}">
                                            @if($checkedOutAt)
                                                <span class="badge bg-secondary">Checked out</span>
                                                <div class="text-muted">In {{ $checkedInAt?->format('j M, g:i a') }}@if($checkedInBy) · by {{ $checkedInBy }}@endif</div>
                                                <div class="text-muted">Out {{ $checkedOutAt->format('j M, g:i a') }}</div>
                                            @elseif($checkedInAt)
                                                <span class="badge bg-success">Checked in</span>
                                                <div class="text-muted">{{ $checkedInAt->format('j M, g:i a') }}@if($checkedInBy) · by {{ $checkedInBy }}@endif</div>
                                            @else
                                                <span class="badge bg-light text-secondary border">Not checked in</span>
                                            @endif
                                        </td>
                                        <td class="text-end text-nowrap">
                                            @if($canEditRegistrants)
                                                <x-button
                                                    type="button"
                                                    class="btn-sm btn-outline-primary"
                                                    icon="bi bi-pencil-square"
                                                    name="Edit"
                                                    title="Edit details"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#exampleModal"
                                                    data-bs-title="Edit Registrant"
                                                    data-bs-size="modal-xl"
                                                    data-bs-url="/execute_form/edit/registrant/{{ $registrant->id }}"
                                                />
                                            @endif
                                            {{-- Check-in is for room staff with Write access; Registrars only view. --}}
                                            @if($confirmed_registrant && can_write([\App\Enums\RolesEnum::SYSTEMADMIN, \App\Enums\RolesEnum::ROOMALLOCATOR, \App\Enums\RolesEnum::SUPERADMIN]))
                                                @php $attendanceUrl = route('registrant.attendance', $registrant->id); @endphp
                                                @if(! $checkedInAt)
                                                    <form method="POST" action="{{ $attendanceUrl }}" class="d-inline">
                                                        @csrf
                                                        <input type="hidden" name="action" value="check_in">
                                                        <button type="submit" class="btn btn-sm btn-success"><i class="bi bi-box-arrow-in-right"></i> Check in</button>
                                                    </form>
                                                @elseif(! $checkedOutAt)
                                                    <form method="POST" action="{{ $attendanceUrl }}" class="d-inline">
                                                        @csrf
                                                        <input type="hidden" name="action" value="check_out">
                                                        <button type="submit" class="btn btn-sm btn-outline-secondary"><i class="bi bi-box-arrow-right"></i> Check out</button>
                                                    </form>
                                                    <form method="POST" action="{{ $attendanceUrl }}" class="d-inline"
                                                          onsubmit="return confirm('Undo the check-in for {{ addslashes($registrant_name) }}?');">
                                                        @csrf
                                                        <input type="hidden" name="action" value="undo_check_in">
                                                        <button type="submit" class="btn btn-sm btn-link text-danger" title="Undo check-in">Undo</button>
                                                    </form>
                                                @else
                                                    <form method="POST" action="{{ $attendanceUrl }}" class="d-inline"
                                                          onsubmit="return confirm('Undo the check-out for {{ addslashes($registrant_name) }}?');">
                                                        @csrf
                                                        <input type="hidden" name="action" value="undo_check_out">
                                                        <button type="submit" class="btn btn-sm btn-link text-danger" title="Undo check-out">Undo check-out</button>
                                                    </form>
                                                @endif
                                            @endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="50">No Data Found</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                            </div>

                            {{ $registrants->links() }}

                        </div>
                    </div>

                </div>
            </div>
        </section>

    </main><!-- End #main -->

    <x-modal />
@endsection


