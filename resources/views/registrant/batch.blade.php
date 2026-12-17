@extends("layouts.guest")

@section('content')
    <main class="" style="margin-top: 80px">
        <div class="container-fluid">
            <h3 class="mb-3">Batch Registration</h3>

            <x-notify-error :messages="$errors->all()" />
            <x-notify-error :messages="Session::get('success')" :type="1"/>
            <x-notify-error :messages="Session::get('error')" :type="2"/>
            @if(Session::has('info'))
                <div class="alert alert-info alert-dismissible fade show" role="alert">
                    <i class="bi bi-info-circle-fill me-1"></i> {{ Session::get('info') }}
                    <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
                </div>
            @endif

            @php
                $toConfirm = $members->filter(fn ($m) => ! $m->registrant);
                $batchStep = $summary->members === 0 ? 1 : ($toConfirm->isNotEmpty() ? 2 : ($summary->balance > 0 ? 3 : 5));
                $notAddedCount = $existing_people->count() + $repeated_rows->count();
                $notIncluded = $existing_people->filter(fn ($p) => ! $p->included && $p->includable);
                $batchMessage = match ($batchStep) {
                    1 => $existing_people->isNotEmpty() ? 'Everyone in your upload was already registered, so there is nobody new to confirm or pay for here.' : 'Upload your member list to get started.',
                    2 => 'Confirm each member\'s details. You can pay for members who are already confirmed at any time.',
                    3 => 'Everyone is confirmed. Pay the balance of GHS '.number_format($summary->balance, 2).' to complete the batch.',
                    default => 'Your whole batch is registered and paid for.',
                };
            @endphp
            <x-progress-steps
                :steps="[
                    ['label' => 'Upload members', 'note' => $summary->members.' '.\Illuminate\Support\Str::plural('member', $summary->members)],
                    ['label' => 'Confirm', 'note' => $summary->confirmed.' of '.$summary->members.' done'],
                    ['label' => 'Payment'],
                    ['label' => 'Done'],
                ]"
                :current="$batchStep"
                :message="$batchMessage" />

            @if($toConfirm->isNotEmpty())
                <div class="alert alert-warning d-flex flex-column gap-2" role="alert">
                    <div>
                        <i class="bi bi-exclamation-circle-fill me-1"></i>
                        <strong>{{ $toConfirm->count() }} {{ \Illuminate\Support\Str::plural('member', $toConfirm->count()) }} still {{ $toConfirm->count() === 1 ? 'needs' : 'need' }} confirming:</strong>
                    </div>
                    @foreach($toConfirm as $member)
                        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 bg-white rounded px-3 py-2">
                            <span class="fw-semibold">{{ $member->name }}</span>
                            <button type="button" class="btn btn-sm btn-primary"
                                    data-bs-toggle="modal" data-bs-target="#confirmation"
                                    data-bs-url="/registrant/batch/confirmation/{{ $member->stage->id }}">
                                <i class="bi bi-person-check"></i> Confirm
                            </button>
                        </div>
                    @endforeach
                </div>
            @endif

            @include('registrant.partials.pending-payment-notice')

            {{-- Everyone in the upload: new registrations vs people not added again --}}
            @if($notAddedCount > 0)
                <div class="card mb-3" id="uploadResults">
                    <div class="card-body py-3 d-flex flex-wrap align-items-center gap-3">
                        <div>
                            <div class="small text-muted"><i class="bi bi-file-earmark-spreadsheet me-1"></i>In your upload</div>
                            <div class="fs-4 fw-bold">{{ $summary->new_members + $notAddedCount }} {{ \Illuminate\Support\Str::plural('person', $summary->new_members + $notAddedCount) }}</div>
                        </div>
                        <span class="badge rounded-pill bg-success fs-6">{{ $summary->new_members }} new {{ \Illuminate\Support\Str::plural('registration', $summary->new_members) }}</span>
                        @if($existing_people->isNotEmpty())
                            <a href="#alreadyRegistered" class="badge rounded-pill bg-info text-dark fs-6 text-decoration-none">{{ $existing_people->count() }} already registered</a>
                        @endif
                        @if($repeated_rows->isNotEmpty())
                            <a href="#alreadyRegistered" class="badge rounded-pill bg-secondary fs-6 text-decoration-none">{{ $repeated_rows->count() }} listed twice</a>
                        @endif
                    </div>
                </div>
            @endif

            {{-- At-a-glance summary for the batch leader --}}
            <div class="row g-3 mb-3">
                <div class="col-6 col-lg-3">
                    <div class="card h-100 mb-0">
                        <div class="card-body pt-3">
                            <div class="small text-muted"><i class="bi bi-people-fill me-1"></i>Members</div>
                            <div class="fs-2 fw-bold">{{ $summary->members }}</div>
                            @if($summary->included > 0)
                                <div class="small text-muted" id="memberBreakdown">{{ $summary->new_members }} new, {{ $summary->included }} already registered</div>
                            @elseif($notAddedCount > 0)
                                <div class="small text-muted">New registrations in this batch</div>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="col-6 col-lg-3">
                    <div class="card h-100 mb-0">
                        <div class="card-body pt-3">
                            <div class="small text-muted"><i class="bi bi-person-check-fill me-1"></i>Confirmed</div>
                            <div class="fs-2 fw-bold">{{ $summary->confirmed }} <span class="fs-6 text-muted fw-normal">of {{ $summary->members }}</span></div>
                            @if($summary->members > $summary->confirmed)
                                <div class="small text-warning-emphasis">{{ $summary->members - $summary->confirmed }} still to confirm</div>
                            @else
                                <div class="small text-success">Everyone confirmed</div>
                            @endif
                        </div>
                    </div>
                </div>
                <div class="col-12 col-lg-6">
                    <x-payment-summary :total="$summary->total_fee" :paid="$summary->paid" title="Batch Payment" class="h-100 mb-0">
                        <div class="row g-2 align-items-end">
                            <input type="hidden" name="total_fee_to_pay" value="{{ $summary->total_fee }}" form="batchPaymentForm">
                            <input type="hidden" name="batch_id" value="{{ $get_data->id }}" form="batchPaymentForm">
                            <input type="hidden" name="batch" value="batch" form="batchPaymentForm">
                            <div class="col-sm-7">
                                <label for="total" class="form-label small text-muted mb-1">Total to pay now (GHS)</label>
                                <input type="number" class="form-control form-control-lg"
                                       value="{{ number_format($summary->balance, 2, '.', '') }}"
                                       step="0.01" min="0" required
                                       name="total_amount_paid" id="total" form="batchPaymentForm">
                            </div>
                            <div class="col-sm-5">
                                <button id="batchPaymentSubmitBtn" class="btn btn-primary btn-lg w-100" form="batchPaymentForm">
                                    <i class="bi bi-credit-card"></i> Pay now
                                </button>
                            </div>
                            <div class="col-12 small text-muted">Set each member's amount in the "Pay now" column below and this total updates to match.</div>
                        </div>
                    </x-payment-summary>
                </div>
            </div>

            <div class="d-flex justify-content-end mb-2">
                <button type="button" class="btn btn-outline-primary"
                        data-bs-toggle="modal" data-bs-target="#confirmation"
                        data-bs-url="{{ route('batch.new_member') }}" data-modal-title="Add New Member">
                    <i class="bi bi-person-plus"></i> Add new member
                </button>
            </div>

            <form id="batchPaymentForm" action="{{ route('batch_payment') }}" method="post">
                @csrf
                <div class="card">
                    <div class="card-body pt-3">
                        <div class="table-responsive">
                            <table class="table align-middle">
                                <thead>
                                    <tr>
                                        <th class="d-none d-sm-table-cell">#</th>
                                        <th>Name</th>
                                        <th class="d-none d-md-table-cell">Gender</th>
                                        <th class="d-none d-lg-table-cell">Date of Birth</th>
                                        <th class="d-none d-lg-table-cell">Phone</th>
                                        <th class="d-none d-sm-table-cell">Token</th>
                                        <th>Status</th>
                                        <th>Payment</th>
                                        <th class="text-end d-none d-sm-table-cell">Fee</th>
                                        <th class="text-end">Paid</th>
                                        <th style="min-width: 120px">Pay now</th>
                                        <th class="d-none d-md-table-cell">Room</th>
                                        <th>Action</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    @forelse($members as $member)
                                        @php $registrant = $member->stage; $key = $loop->iteration; @endphp
                                        <tr class="registrant_{{ $registrant->id }}">
                                            <td class="d-none d-sm-table-cell">{{ $key }}</td>
                                            <td>
                                                <div class="fw-semibold">
                                                    {{ $member->name }}
                                                    @if($member->included)
                                                        <span class="badge bg-info text-dark ms-1">Already registered</span>
                                                    @else
                                                        <span class="badge bg-light text-success border ms-1">New</span>
                                                    @endif
                                                </div>
                                                <div class="small text-muted">{{ $member->registrant->registration_no ?? 'Not registered yet' }}</div>
                                                {{-- An included person's login token and contact details stay theirs. --}}
                                                <div class="small d-sm-none">@unless($member->included)Token: <code>{{ $registrant->token }}</code> · @endunless Fee {{ number_format($member->fee, 2) }}</div>
                                            </td>
                                            <td class="d-none d-md-table-cell">{{ $member->gender }}</td>
                                            <td class="d-none d-lg-table-cell">{{ $member->included ? '—' : $registrant->date_of_birth }}</td>
                                            <td class="d-none d-lg-table-cell">{{ $member->included ? '—' : $registrant->phone_number }}</td>
                                            <td class="d-none d-sm-table-cell">@if($member->included)<span class="small text-muted">Own login</span>@else<code>{{ $registrant->token }}</code>@endif</td>
                                            <td>
                                                @if($member->registrant)
                                                    <span class="badge bg-success">Confirmed</span>
                                                @else
                                                    <span class="badge bg-warning text-dark">Needs confirming</span>
                                                @endif
                                            </td>
                                            <td>
                                                <span class="badge {{ match ($member->payment_status) { 'Paid in full' => 'bg-success', 'Part-paid' => 'bg-warning text-dark', 'Not paid' => 'bg-danger', default => 'bg-light text-secondary border' } }}">{{ $member->payment_status }}</span>
                                            </td>
                                            <td class="text-end d-none d-sm-table-cell">{{ number_format($member->fee, 2) }}</td>
                                            <td class="text-end">
                                                {{ number_format($member->paid, 2) }}
                                                @if($member->fully_paid)
                                                    <i class="bi bi-check-circle-fill text-success" title="Paid in full"></i>
                                                @endif
                                            </td>
                                            <td>
                                                <input type="hidden" name="reg[{{ $key }}][registrant_id]" value="{{ $registrant->id }}">
                                                <input type="number" class="form-control form-control-sm amount"
                                                       value="{{ number_format($member->balance, 2, '.', '') }}"
                                                       @if($member->paid >= $member->fee) readonly @endif
                                                       step="0.01"
                                                       min="0"
                                                       required
                                                       name="reg[{{ $key }}][amount_paid]"
                                                       aria-label="Amount to pay for {{ $member->name }}"
                                                >
                                            </td>
                                            <td class="d-none d-md-table-cell small">{{ $member->room ?? '—' }}</td>
                                            <td class="text-nowrap">
                                                @if($member->included)
                                                    @unless($member->registrant)
                                                        <x-button
                                                            type='button'
                                                            class="btn-icon btn-primary btn-sm"
                                                            icon="bi bi-pencil-square"
                                                            name=""
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#confirmation"
                                                            title="Confirm"
                                                            data-bs-url="/registrant/batch/confirmation/{{ $registrant->id }}"
                                                        />
                                                    @endunless
                                                    @php $includedMatch = $existing_people->firstWhere('stage_id', $registrant->id); @endphp
                                                    @if($includedMatch)
                                                        <button type="submit" class="btn btn-outline-secondary btn-sm" form="excludeMember{{ $includedMatch->id }}"
                                                                title="Remove from this batch (their own registration stays)">
                                                            <i class="bi bi-person-dash"></i> Remove
                                                        </button>
                                                    @endif
                                                @elseif(! $member->fully_paid)
                                                    <x-button
                                                        type='button'
                                                        class="btn-icon btn-primary btn-sm"
                                                        icon="bi bi-pencil-square"
                                                        name=""
                                                        data-bs-toggle="modal"
                                                        data-bs-target="#confirmation"
                                                        title="{{ $member->registrant ? 'Edit' : 'Confirm' }}"
                                                        data-bs-url="/registrant/batch/confirmation/{{ $registrant->id }}"
                                                    />
                                                    <x-button
                                                        type='button'
                                                        class="btn-icon btn-danger btn-sm"
                                                        icon="bi bi-trash-fill"
                                                        name=""
                                                        title="Delete"
                                                        onclick="deleteFunction(
                                                            {{ $registrant->id }},
                                                            'registrant',
                                                            '/remove_registrant_from_batch/{{ $registrant->id }}',
                                                            'refresh'
                                                        )"
                                                    />
                                                @endif
                                            </td>
                                        </tr>
                                    @empty
                                        <tr>
                                            <td colspan="13" class="text-muted">No members in this batch yet.</td>
                                        </tr>
                                    @endforelse
                                </tbody>
                                <tfoot>
                                    <tr class="fw-bold">
                                        <th class="d-none d-sm-table-cell"></th>
                                        <th>TOTAL</th>
                                        <th class="d-none d-md-table-cell"></th>
                                        <th class="d-none d-lg-table-cell"></th>
                                        <th class="d-none d-lg-table-cell"></th>
                                        <th class="d-none d-sm-table-cell"></th>
                                        <th></th>
                                        <th></th>
                                        <th class="text-end d-none d-sm-table-cell">{{ number_format($summary->total_fee, 2) }}</th>
                                        <th class="text-end">{{ number_format($summary->paid, 2) }}</th>
                                        <th></th>
                                        <th class="d-none d-md-table-cell"></th>
                                        <th></th>
                                    </tr>
                                </tfoot>
                            </table>
                        </div>
                    </div>
                </div>
            </form>

            {{-- Outside the payment form: forms can't be nested. --}}
            @foreach($existing_people->filter(fn ($p) => $p->included) as $person)
                <form id="excludeMember{{ $person->id }}" action="{{ route('batch.exclude_member', $person->id) }}" method="post" class="d-none"
                      onsubmit="return confirm('Remove {{ e($person->name) }} from this batch? Their own registration stays as it is.')">@csrf</form>
            @endforeach

            @if($notAddedCount > 0)
                <div class="card" id="alreadyRegistered">
                    <div class="card-body pt-3">
                        <h5 class="card-title mb-1">Already registered - not added again</h5>
                        <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                            <p class="small text-muted mb-2">
                                These people from your upload already have their own registration for this event, so they weren't registered a second time.
                                Include them in your batch to confirm and pay for them with everyone else - they keep their registration number and own login, and anything already paid still counts, so nobody pays twice.
                            </p>
                            @if($notIncluded->count() > 1)
                                <form action="{{ route('batch.include_all') }}" method="post">
                                    @csrf
                                    <button type="submit" class="btn btn-sm btn-primary" id="includeAll"><i class="bi bi-people"></i> Include all ({{ $notIncluded->count() }})</button>
                                </form>
                            @endif
                        </div>

                        @if($existing_people->isNotEmpty())
                            <div class="table-responsive">
                                <table class="table align-middle">
                                    <thead>
                                        <tr>
                                            <th class="d-none d-sm-table-cell">Row</th>
                                            <th>Name</th>
                                            <th>Registration No.</th>
                                            <th class="d-none d-md-table-cell">Registered</th>
                                            <th>Status</th>
                                            <th>Payment</th>
                                            <th class="d-none d-md-table-cell">Room</th>
                                            <th>In this batch</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        @foreach($existing_people as $person)
                                            <tr>
                                                <td class="d-none d-sm-table-cell">{{ $person->row_no ?? 'Added' }}</td>
                                                <td>
                                                    {{ $person->name }}
                                                    <span class="badge bg-info text-dark ms-1">Already registered</span>
                                                </td>
                                                <td>{{ $person->registration_no ?? 'Not confirmed yet' }}</td>
                                                <td class="d-none d-md-table-cell small">{{ $person->registered_as }}</td>
                                                <td>
                                                    @if($person->confirmed)
                                                        <span class="badge bg-success">Confirmed</span>
                                                    @else
                                                        <span class="badge bg-warning text-dark">Not confirmed</span>
                                                    @endif
                                                </td>
                                                <td>
                                                    <span class="badge {{ match ($person->payment) { 'Paid in full' => 'bg-success', 'Balance due' => 'bg-warning text-dark', default => 'bg-light text-secondary border' } }}">{{ $person->payment }}</span>
                                                </td>
                                                <td class="d-none d-md-table-cell small">{{ $person->room ?? '—' }}</td>
                                                <td class="text-nowrap">
                                                    @if($person->included)
                                                        <span class="badge bg-primary"><i class="bi bi-check2"></i> Included</span>
                                                    @elseif($person->includable)
                                                        <form action="{{ route('batch.include_member', $person->id) }}" method="post">
                                                            @csrf
                                                            <button type="submit" class="btn btn-sm btn-outline-primary"><i class="bi bi-person-plus"></i> Include in this batch</button>
                                                        </form>
                                                    @else
                                                        <span class="small text-muted">Not available</span>
                                                    @endif
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endif

                        @if($repeated_rows->isNotEmpty())
                            <ul class="small mb-0" id="repeatedRows">
                                @foreach($repeated_rows as $repeat)
                                    <li>
                                        <strong>{{ $repeat->name }}</strong> - listed twice in this file (rows {{ $repeat->first_row }} and {{ $repeat->row_no }});
                                        {{ $repeat->first_was_existing ? 'already registered (see above).' : 'registered once.' }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                    </div>
                </div>
            @endif
        </div>

    </main>

    <!-- Modal -->
    <div class="modal fade" id="confirmation" data-bs-backdrop="static" data-bs-keyboard="false" tabindex="-1" aria-labelledby="staticBackdropLabel" aria-hidden="true">
        <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-xl modal-fullscreen-md-down">
            <div class="modal-content">
                <div class="modal-header">
                    <h1 class="modal-title fs-5" id="staticBackdropLabel">Registrant Confirmation</h1>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
{{--                    @include("registrant.batch_confirmation")--}}
                </div>
            </div>
        </div>
    </div>

    <!-- Sweet Alert -->
    <script src="{{ asset('assets/vendor/sweetalert/sweetalert.min.js') }}"></script>
    <script>
        const exampleModal = document.getElementById('confirmation')
        if (exampleModal) {
            exampleModal.addEventListener('show.bs.modal', event => {
                // Button that triggered the modal
                const button = event.relatedTarget
                if (!button) return

                exampleModal.querySelector('.modal-title').textContent = button.dataset.modalTitle || 'Registrant Confirmation'

                // Ajax Request - spinner while loading, message if it fails
                const url = button.getAttribute('data-bs-url')
                if (typeof window.loadModalBody === 'function') {
                    window.loadModalBody(exampleModal, url)
                } else {
                    // An old cached main.js without the loader: load the form the simple way.
                    $.get(url, result => $(exampleModal).find('.modal-body').html(result))
                }
            })
        }

        function deleteFunction(id, name, url, type = 'delete'){
            const cap_name = name.charAt(0).toUpperCase() + name.slice(1)
            swal({
                title: "Delete Confirmation?",
                text: `${cap_name} deletion is irreversible!!`,
                type: "warning",
                buttons: {
                    confirm: {
                        text: "Yes, delete it!",
                        className: "btn btn-success",
                    },
                    cancel: {
                        visible: true,
                        className: "btn btn-danger",
                    },
                },
            }).then((Delete) => {
                if (Delete) {
                    $.ajax({
                        url,
                        method: 'get',
                        dataType: 'json',
                        // headers: {
                        //     'X-CSRF-TOKEN': $('meta[name="csrf-token"]').attr('content')
                        // },
                        data: {
                            id
                        },
                        success: function(data) {
                            if(data === 1) {
                                swal({
                                    title: "Deleted!",
                                    text: `${cap_name} Record deleted Successfully.`,
                                    type: "success",
                                    buttons: {
                                        confirm: {
                                            className: "btn btn-success",
                                        },
                                    },
                                }).then(Delete => {
                                    if(Delete){
                                        if(type === 'refresh'){
                                            history.go(0);
                                        }
                                    }
                                });
                            } else {
                                swal("Deletion Error!", `${cap_name} Deletion was Unsuccessful. Please try Again`, {
                                    icon: "error",
                                    buttons: {
                                        confirm: {
                                            className: "btn btn-danger",
                                        },
                                    },
                                });
                            }
                        }
                    });

                    swal({
                        title: "Deleted!",
                        text: `${cap_name} Record deleted Successfully.`,
                        type: "success",
                        buttons: {
                            confirm: {
                                className: "btn btn-success",
                            },
                        },
                    }).then(Delete => {
                        if(Delete){
                            if(type === 'refresh'){
                                history.go(0);
                            }
                        }
                    });

                } else {
                    swal.close();
                }
            });
        }
    </script>

    <script>
        function updateTotal() {
            const totalInput = document.getElementById('total');
            if (!totalInput) {
                return;
            }

            let total = 0;

            // Get all input fields with class "amount"
            document.querySelectorAll('.amount').forEach(input => {
                let value = parseFloat(input.value) || 0; // ignore empty
                total += value;
            });

            totalInput.value = total.toFixed(2);
        }

        // Listen for typing or deletion in all amount fields
        document.querySelectorAll('.amount').forEach(input => {
            input.addEventListener('input', updateTotal);
        });

        // Keep the total in sync with the per-row remaining-balance
        // defaults from the moment the page loads, not just after the
        // coordinator edits a row.
        updateTotal();

        // Prevent a double-click from initiating two separate Paystack
        // payment sessions for the same batch.
        const batchPaymentForm = document.getElementById('batchPaymentForm');
        const batchPaymentSubmitBtn = document.getElementById('batchPaymentSubmitBtn');
        if (batchPaymentForm && batchPaymentSubmitBtn) {
            batchPaymentForm.addEventListener('submit', function (e) {
                if (!e.defaultPrevented) {
                    batchPaymentSubmitBtn.disabled = true;
                }
            });
        }
    </script>
@endsection
