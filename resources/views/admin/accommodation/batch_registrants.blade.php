@php
    $labels = \App\Services\Admin\AccommodationService::BATCH_STATUSES;
    $badges = [
        'placed' => 'bg-success', 'eligible' => 'bg-primary', 'awaiting_payment' => 'bg-warning text-dark',
        'under_6' => 'bg-info text-dark', 'no_age' => 'bg-secondary', 'unconfirmed' => 'bg-light text-secondary border',
        'no_room_needed' => 'bg-light text-secondary border',
    ];
@endphp
<div>
    <div class="d-flex flex-wrap gap-2 mb-3 small">
        @foreach($members->countBy('status') as $status => $count)
            <span class="badge {{ $badges[$status] ?? 'bg-secondary' }}">{{ $labels[$status] ?? $status }}: {{ $count }}</span>
        @endforeach
    </div>

    <div class="table-responsive">
        <table class="table table-sm align-middle">
            <thead>
            <tr>
                <th>#</th>
                <th>Name</th>
                <th>Payment</th>
                <th>Status</th>
                <th>Room</th>
            </tr>
            </thead>
            <tbody>
            @forelse($members as $key => $member)
                @php $person = $member->stage; @endphp
                <tr data-status="{{ $member->status }}">
                    <td>{{ $key + 1 }}</td>
                    <td>
                        {{ strtoupper(trim(preg_replace('/\s+/', ' ', title_names($person->title, $title_names).' '.$person->first_name.' '.$person->other_names.' '.$person->surname))) }}
                        <div class="small text-muted">
                            {{ $member->record->registration_no ?? 'Not registered yet' }}
                            @if($member->age !== null) · age {{ $member->age }} @endif
                            @if(in_array((int) $person->id, $included_ids ?? [], true))
                                · <span class="badge bg-light text-secondary border" title="Registered on their own, then included in this batch">Included – registered individually</span>
                            @endif
                        </div>
                    </td>
                    <td class="small" data-payment>
                        @if(! $member->record)
                            —
                        @elseif($member->fully_paid)
                            Paid in full
                        @elseif($member->cleared)
                            Cleared by finance
                            @if($member->balance > 0)
                                <div class="text-muted">GHS {{ number_format($member->balance, 2) }} due</div>
                            @endif
                        @elseif($member->fee <= 0)
                            No fee – needs finance clearance
                        @elseif($member->paid > 0)
                            Part-paid – GHS {{ number_format($member->balance, 2) }} due
                        @else
                            Not paid – GHS {{ number_format($member->balance, 2) }} due
                        @endif
                    </td>
                    <td><span class="badge {{ $badges[$member->status] ?? 'bg-secondary' }}">{{ $labels[$member->status] ?? $member->status }}</span></td>
                    <td class="small">
                        @if($member->room_id)
                            {{ $room_names[$member->room_id] ?? 'Room '.$member->room_id }}
                        @else
                            <span class="text-muted">Not placed</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="5" class="text-muted">No members in this batch.</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    <div class="modal-footer">
        <x-button
            type='button'
            class="btn-danger btn-round"
            icon="bi bi-x-lg"
            name="Close"
            data-bs-dismiss="modal"
        />
    </div>
</div>
