<div>
    @php
        $statusClass = ['Fully Paid' => 'bg-success', 'Approved' => 'bg-primary'][$member_status] ?? 'bg-secondary';
    @endphp
    <h5>Payment History for {{ $registrant_name }} <span class="badge {{ $statusClass }} align-middle">{{ $member_status }}</span></h5>

    <div class="table-responsive">
        <table class="table table-sm">
            <thead>
            <tr>
                <th>#</th>
                <th>Amount Paid</th>
                <th>Mode</th>
                <th>Transaction No.</th>
                <th>Paystack Ref.</th>
                <th>Date Paid</th>
                <th>Status</th>
                <th>Comment</th>
                <th></th>
            </tr>
            </thead>
            <tbody>
            @forelse($payments as $key => $payment)
                <tr>
                    <td>{{ ++$key }}</td>
                    <td>{{ number_format($payment->amount_paid, 2) }}</td>
                    <td>{{ $payment->payment_mode }}</td>
                    <td>{{ $payment->transaction_no }}</td>
                    <td><code class="small">{{ $payment->paystack_reference ?? '—' }}</code></td>
                    <td>{{ $payment->date_paid }}</td>
                    <td>{{ $member_status }}</td>
                    <td>{{ $payment->comment }}</td>
                    <td class="text-nowrap">
                        @if(($can_transfer ?? false) && $payment->payment_mode !== \App\Models\Admin\OnlinePayment::CLEARANCE_MODE && (float) $payment->amount_paid > 0)
                            <a href="{{ route('payment_transfer.create', $payment) }}" class="btn btn-sm btn-outline-primary mb-1" title="Move this payment to another registrant">
                                <i class="bi bi-arrow-left-right"></i> Transfer
                            </a>
                        @endif
                        @if($payment->payment_mode === 'cash' && $payment->payment_token)
                            {{-- Cash recorded in error: void the whole receipt (all members on it). --}}
                            <form method="POST" action="{{ route('cash_payment.void', $payment->payment_token) }}" class="d-flex gap-1">
                                @csrf
                                <input type="text" name="reason" class="form-control form-control-sm" placeholder="Reason" required maxlength="200" style="min-width: 110px">
                                <button type="submit" class="btn btn-sm btn-outline-danger text-nowrap" title="Remove receipt {{ $payment->payment_token }}">Void</button>
                            </form>
                        @endif
                    </td>
                </tr>
            @empty
                <tr>
                    <td colspan="9">No Data Found</td>
                </tr>
            @endforelse
            </tbody>
        </table>
    </div>

    @if(isset($transfers) && $transfers->isNotEmpty())
        <h6 class="mt-3">Transfers</h6>
        <ul class="small mb-3">
            @foreach($transfers as $t)
                <li>
                    GHS {{ number_format($t->amount, 2) }} @if($t->reference)(<code>{{ $t->reference }}</code>)@endif
                    @if((int) $t->to_stage_id === $stage_id)
                        transferred <strong>in</strong> from {{ event_registrant_name($t->from_stage_id) }}
                    @else
                        transferred <strong>out</strong> to {{ event_registrant_name($t->to_stage_id) }}
                    @endif
                    on {{ $t->created_at->format('j M Y, g:i a') }}@if($t->transferredBy) by {{ $t->transferredBy->name }}@endif — {{ $t->reason }}
                </li>
            @endforeach
        </ul>
    @endif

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
