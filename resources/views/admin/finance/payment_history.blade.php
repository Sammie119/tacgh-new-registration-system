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
                    <td>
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
