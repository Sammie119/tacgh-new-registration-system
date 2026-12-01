<form action="{{ route('financial_clearance') }}" method="post">
    @if($payment_id)
        <input type="hidden" name="payment_id" value="{{ $payment_id }}">
    @else
        <input type="hidden" name="reg_id" value="{{ $reg_id }}">
    @endif
    <input type="hidden" name="approved" value="{{ $approved_value }}">
    @csrf
    <div>
        <h5>Mark as {{ $approved_value === 2 ? 'Approved' : 'Disapproved' }} for {{ event_registrant_name($reg_id) }}</h5>
        <p>Paid <strong>{{ number_format((float) $payment_made, 2) }}</strong> out of <strong>{{ number_format((float) $amount_to_pay, 2) }}</strong></p>
    </div>
    <div>
        <input type="text" name="comment" class="form-control" placeholder="Enter Comment">
    </div>

    {{-- Buttons --}}
    <div class="modal-footer">
        <x-button
            type='button'
            class="btn-danger btn-round"
            icon="bi bi-x-lg"
            name="Close"
            data-bs-dismiss="modal"
        />
        <x-button
            type='submit'
            class="btn-success btn-round"
            icon="bi bi-save2"
            name="Submit"
        />
    </div>
</form>
