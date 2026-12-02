@extends('layouts.app')

@section('title', 'TAC-GH | Outstanding Balances')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Outstanding Balances" />

        <section class="section">
            <div class="row">
                <div class="col-lg-12">

                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center">
                                <h5 class="card-title">Outstanding Balances</h5>
                            </div>

                            <x-notify-error :messages="$errors->all()" />

                            <form method="GET" action="{{ route('outstanding_balances') }}" class="row g-2 mb-3">
                                <div class="col-auto">
                                    <input
                                        type="text"
                                        name="search"
                                        class="form-control"
                                        placeholder="Search by name or reg. #"
                                        value="{{ $search }}"
                                    />
                                </div>
                                <div class="col-auto">
                                    <button type="submit" class="btn btn-primary">Search</button>
                                    @if($search)
                                        <a href="{{ route('outstanding_balances') }}" class="btn btn-outline-secondary">Clear</a>
                                    @endif
                                </div>
                            </form>

                            <!-- Table with stripped rows -->
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                <x-result-count :paginator="$balances" label="registrants with a balance" class="small text-muted" />
                                <div class="fw-semibold">
                                    Total outstanding: <span class="text-danger">GHS {{ number_format($outstanding_total, 2) }}</span>
                                </div>
                            </div>
                            <table class="table">
                                <thead>
                                <tr>
                                    <th class="no-sort">#</th>
                                    <th>Name</th>
                                    <th>Reg No.</th>
                                    <th>Phone</th>
                                    <th>Total to Pay</th>
                                    <th>Total Paid</th>
                                    <th>Balance Due</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($balances as $key => $registrant)
                                    @php
                                        $registrant_name = strtoupper(trim(title_names($registrant->title, $dropdown_names).' '.$registrant->first_name.' '.$registrant->other_names.' '.$registrant->surname));
                                        $totalToPay = (float) $registrant->total_fee;
                                        $totalPaid = (float) $registrant->paid_total;
                                        $balanceDue = max($totalToPay - $totalPaid, 0);
                                    @endphp
                                    <tr>
                                        <td style="width: 40px">{{ $balances->firstItem() + $key }}</td>
                                        <td>{{ $registrant_name }}</td>
                                        <td>{{ $registrant->registration_no }}</td>
                                        <td>{{ $registrant->phone_number }}</td>
                                        <td>{{ number_format($totalToPay, 2) }}</td>
                                        <td>
                                            {{ number_format($totalPaid, 2) }}
                                            @if($totalPaid <= 0)
                                                <span class="badge bg-warning text-dark ms-1">Not Paid</span>
                                            @endif
                                        </td>
                                        <td>{{ number_format($balanceDue, 2) }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="50">No Data Found</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                            <!-- End Table with stripped rows -->

                            {{ $balances->links() }}

                        </div>
                    </div>

                </div>
            </div>
        </section>

    </main><!-- End #main -->
@endsection
