{{-- Finances > Record cash (one registrant) --}}
<form method="POST" action="{{ route('cash_payment') }}">
    @csrf
    <input type="hidden" name="stage_id" value="{{ $stage->id }}">

    <div class="mb-3">
        <div class="fw-semibold">{{ $name }}</div>
        <div class="small text-muted">{{ $record->registration_no ?? '' }} · {{ $stage->phone_number }}</div>
    </div>

    <div class="row g-2 text-center mb-3">
        <div class="col-4"><div class="p-2 rounded bg-light"><div class="small text-muted">Fee</div><div class="fw-semibold">GHS {{ number_format($fee, 2) }}</div></div></div>
        <div class="col-4"><div class="p-2 rounded bg-light"><div class="small text-muted">Paid</div><div class="fw-semibold text-success">GHS {{ number_format($paid, 2) }}</div></div></div>
        <div class="col-4"><div class="p-2 rounded bg-light"><div class="small text-muted">Balance</div><div class="fw-semibold {{ $balance > 0 ? 'text-danger' : '' }}">GHS {{ number_format($balance, 2) }}</div></div></div>
    </div>

    @if($balance <= 0)
        <div class="alert alert-success mb-0">Nothing is due – this registrant has paid in full.</div>
    @else
        <div class="row g-2">
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="cashAmount">Amount received (GHS)</label>
                <input type="number" id="cashAmount" name="amount" class="form-control" step="0.01" min="0.01" max="{{ number_format($balance, 2, '.', '') }}" value="{{ number_format($balance, 2, '.', '') }}" required>
            </div>
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="cashDate">Date received</label>
                <input type="date" id="cashDate" name="date_received" class="form-control" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required>
            </div>
            <div class="col-12">
                <label class="form-label small mb-1" for="cashNote">Note (optional)</label>
                <input type="text" id="cashNote" name="note" class="form-control" maxlength="200" placeholder="e.g. paid at the registration desk">
            </div>
        </div>
        <p class="small text-muted mt-2 mb-0">The app gives this payment a receipt number and texts the amount to {{ $stage->phone_number }}.</p>

        <div class="modal-footer">
            <x-button type='button' class="btn-danger btn-round" icon="bi bi-x-lg" name="Close" data-bs-dismiss="modal" />
            <x-button type='submit' class="btn-success btn-round" icon="bi bi-cash-coin" name="Record cash" />
        </div>
    @endif
</form>
