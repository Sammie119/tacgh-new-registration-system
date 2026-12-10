@php
    use App\Enums\RolesEnum;
@endphp

@extends('layouts.app')

@section('title', 'TAC-GH | Finances')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Finances" />

        <section class="section">
            <div class="row">
                <div class="col-lg-12">

                    <div class="card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2">
                                <h5 class="card-title">Finances</h5>
                                @if(use_roles_sidebar(RolesEnum::SYSTEMADMIN) || use_roles_sidebar(RolesEnum::FINANCE) || use_roles_sidebar(RolesEnum::SUPERADMIN))
                                    {{-- Grouped so they sit together on the right --}}
                                    <div class="d-flex flex-wrap justify-content-end align-items-center gap-2 ms-auto">
                                    <x-button
                                        type="button"
                                        icon="bi bi-plus-lg"
                                        class="btn-primary rounded-pill"
                                        title="Add Online Payment"
                                        name="Online Payment"
                                        data-bs-size="modal-lg" {{--sizes: modal-sm, modal-lg, modal-xl, modal-fullscreen--}}
                                        data-bs-toggle="modal"
                                        data-bs-target="#exampleModal"
                                        data-bs-title="Add Online Payment"
                                        data-bs-url="/execute_form/create/online_payment_correction"
                                    />
                                    <x-button
                                        type="button"
                                        icon="bi bi-cash-coin"
                                        class="btn-success rounded-pill"
                                        title="Record cash a batch leader paid for their members"
                                        name="Record batch cash"
                                        data-bs-size="modal-lg"
                                        data-bs-toggle="modal"
                                        data-bs-target="#exampleModal"
                                        data-bs-title="Record batch cash"
                                        data-bs-url="/execute_form/create/batch_cash_payment"
                                    />
                                    </div>
                                @endif
                            </div>

                            <x-notify-error :messages="$errors->all()" />

                            {{-- Status tabs, each with how many registrants it holds --}}
                            <ul class="nav nav-pills flex-wrap gap-1 mb-3" role="tablist">
                                @foreach(\App\Services\Admin\FinanceService::STATUS_FILTERS as $key => $label)
                                    <li class="nav-item">
                                        <a class="nav-link py-1 px-3 {{ $status === $key ? 'active' : '' }}"
                                           href="{{ route('payments', array_filter(['status' => $key === 'all' ? null : $key, 'search' => $search])) }}"
                                           @if($status === $key) aria-current="page" @endif>
                                            {{ $label }}
                                            <span class="badge rounded-pill {{ $status === $key ? 'bg-light text-primary' : 'bg-secondary' }} ms-1">{{ $status_counts[$key] }}</span>
                                        </a>
                                    </li>
                                @endforeach
                            </ul>

                            <form method="GET" action="{{ route('payments') }}" class="row g-2 mb-3">
                                @if($status !== 'all')
                                    <input type="hidden" name="status" value="{{ $status }}">
                                @endif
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
                                        <a href="{{ route('payments', array_filter(['status' => $status === 'all' ? null : $status])) }}" class="btn btn-outline-secondary">Clear</a>
                                    @endif
                                </div>
                                <div class="col-auto ms-auto">
                                    <a href="{{ route('payments.export', array_filter(['status' => $status === 'all' ? null : $status, 'search' => $search])) }}" class="btn btn-outline-success">
                                        <i class="bi bi-file-earmark-excel"></i> Export to Excel
                                    </a>
                                </div>
                            </form>

                            @if($status === 'nofee')
                                {{-- No-fee registrants (e.g. Ascension Ministers) need finance clearance before a room can be assigned. --}}
                                <div class="alert alert-info d-flex flex-wrap align-items-center gap-2 py-2">
                                    <div class="me-auto small">
                                        These registrants have a <strong>0.00 fee</strong>. Approve them here, then assign their rooms from
                                        <strong>Room Allocation</strong> or <strong>Batch Room Allocation</strong>.
                                    </div>
                                    @if($nofee_uncleared > 0 && page_writable())
                                        <button type="button" class="btn btn-sm btn-success" data-bs-toggle="collapse" data-bs-target="#clearAllNoFee">
                                            <i class="bi bi-check2-all"></i> Clear all ({{ $nofee_uncleared }})
                                        </button>
                                    @elseif($nofee_uncleared == 0)
                                        <span class="badge bg-success">All cleared</span>
                                    @endif
                                </div>
                                @if($nofee_uncleared > 0 && page_writable())
                                    <div class="collapse mb-3" id="clearAllNoFee">
                                        <form method="POST" action="{{ route('financial_clearance.no_fee') }}" class="card card-body py-2 mb-0 d-flex flex-row flex-wrap align-items-center gap-2"
                                              onsubmit="this.querySelector('button[type=submit]').disabled = true">
                                            @csrf
                                            <span class="small">Approve <strong>{{ $nofee_uncleared }}</strong> no-fee {{ \Illuminate\Support\Str::plural('registrant', $nofee_uncleared) }} not yet cleared?</span>
                                            <input type="text" name="comment" class="form-control form-control-sm" style="max-width: 280px" maxlength="200" placeholder="Comment (optional), e.g. Ascension Ministers">
                                            <button type="submit" class="btn btn-sm btn-success">Yes, clear all</button>
                                            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse" data-bs-target="#clearAllNoFee">Cancel</button>
                                        </form>
                                    </div>
                                @endif
                            @endif

                            <!-- Table with stripped rows -->
                            <x-result-count :paginator="$finances" label="registrants" />
                            <table class="table">
                                <thead>
                                <tr>
                                    <th class="no-sort">#</th>
                                    <th>Name</th>
                                    <th>Reg No.</th>
                                    <th>Total Fees</th>
                                    <th>Paid</th>
                                    <th>Approved</th>
                                    <th class="no-sort">Payments</th>
                                </tr>
                                </thead>
                                <tbody>
                                @forelse($finances as $key => $finance)
                                    @php
                                        $total = $totals[$finance->id] ?? null;
                                        $amountToPay = (float) ($finance->stage->total_fee ?? 0);
                                        $amountPaid = (float) ($total->amount_paid ?? 0);
                                        $approved = (int) ($total->approved ?? 1);
                                        $fullyPaid = $amountToPay > 0 && $amountPaid >= $amountToPay;
                                        $noFee = $amountToPay <= 0;
                                    @endphp
                                    <tr class="registrant_{{ $finance->id }}">
                                        <td style="width: 40px">{{ $finances->firstItem() + $key }}</td>
                                        <td>{{ strtoupper(trim(title_names($finance->title, $dropdown_names).' '.$finance->first_name.' '.$finance->other_names.' '.$finance->surname)) }}</td>
                                        <td>{{ $finance->stage->registration_no ?? '' }}</td>
                                        <td>{{ number_format($amountToPay, 2) }}</td>
                                        <td>
                                            {{ number_format($amountPaid, 2) }}
                                            @if($noFee)
                                                <span class="badge bg-info text-dark ms-1" title="0.00 fee - needs finance approval for a room">No fee</span>
                                            @elseif($amountPaid <= 0)
                                                <span class="badge bg-warning text-dark ms-1">Not Paid</span>
                                            @endif
                                        </td>
                                        <td style="width: 150px">
                                            @if($fullyPaid)
                                                <span class="badge bg-success" title="Fully paid - no approval needed">Fully Paid</span>
                                            @else
                                                <select class="form-select form-select-sm"
                                                        data-reg-id="{{ $finance->id }}"
                                                        @unless(page_writable()) disabled title="Read-only access" @endunless
                                                        onchange="openClearanceModal(this)">
                                                    <option value="1" @if($approved !== 2) selected @endif>Disapproved</option>
                                                    <option value="2" @if($approved === 2) selected @endif>Approved</option>
                                                </select>
                                            @endif
                                        </td>
                                        <td style="width: 190px" class="text-nowrap">
                                            @if($amountPaid < $amountToPay)
                                                <x-button
                                                    type='button'
                                                    class="btn-success btn-sm"
                                                    icon="bi bi-cash-coin"
                                                    name="Cash"
                                                    data-bs-toggle="modal"
                                                    data-bs-target="#exampleModal"
                                                    data-bs-title="Record cash payment"
                                                    data-bs-url="/execute_form/view/cash_payment/{{ $finance->id }}"
                                                    title="Record a cash payment"
                                                    style="padding: 6px 10px 6px 10px"
                                                />
                                            @endif
                                            <x-button
                                                type='button'
                                                class="btn-info btn-sm"
                                                icon="bi bi-clock-history"
                                                name="View"
                                                data-bs-toggle="modal"
                                                data-bs-target="#exampleModal"
                                                data-bs-title="Payment History"
                                                data-bs-url="/execute_form/view/payment_history/{{ $finance->id }}"
                                                data-bs-size="modal-xl"
                                                title="View Payments"
                                                style="padding: 6px 10px 6px 10px"
                                            />
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="50">No Data Found</td>
                                    </tr>
                                @endforelse
                                </tbody>
                            </table>
                            <!-- End Table with stripped rows -->

                            {{ $finances->links() }}

                        </div>
                    </div>

                </div>
            </div>
        </section>

        <!-- Hidden trigger the Approved select uses to open the same
             clearance modal the old Approve button used, carrying which
             value (Approved/Disapproved) was picked via the URL. -->
        <button id="clearanceModalTrigger" type="button" style="display:none"
                data-bs-toggle="modal" data-bs-target="#exampleModal"></button>

    </main><!-- End #main -->

    <x-modal />

    <script>
        function openClearanceModal(select) {
            const regId = select.getAttribute('data-reg-id');
            const approved = select.value;
            const trigger = document.getElementById('clearanceModalTrigger');
            trigger.setAttribute('data-bs-url', `/execute_form/view/registrant_clearance/${regId}?approved=${approved}`);
            trigger.setAttribute('data-bs-title', 'Clearance');
            trigger.click();
        }
    </script>
@endsection

