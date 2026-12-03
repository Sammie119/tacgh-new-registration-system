{{-- Finances > Record batch cash: pick a batch, then enter each member's amount --}}
<form method="POST" action="{{ route('cash_payment.batch') }}" id="batchCashForm">
    @csrf
    <div class="mb-3">
        <label class="form-label small mb-1" for="batchCashPick">Batch</label>
        <select id="batchCashPick" name="batch_no" class="form-select" required>
            <option value="" selected disabled>Choose a batch…</option>
            @foreach($batches as $batch)
                <option value="{{ $batch->batch_no }}">{{ $batch->batch_no }} – {{ $batch->email }}{{ $batch->phone_number ? ' · '.$batch->phone_number : '' }}</option>
            @endforeach
        </select>
    </div>

    <div id="batchCashMembers" class="mb-3"></div>

    <div id="batchCashFooter" style="display: none">
        <div class="row g-2">
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="batchCashDate">Date received</label>
                <input type="date" id="batchCashDate" name="date_received" class="form-control" value="{{ now()->toDateString() }}" max="{{ now()->toDateString() }}" required>
            </div>
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="batchCashNote">Note (optional)</label>
                <input type="text" id="batchCashNote" name="note" class="form-control" maxlength="200" placeholder="e.g. paid by the batch leader">
            </div>
        </div>
        <p class="small text-muted mt-2 mb-0">One receipt number covers the whole batch; each member is texted their own amount.</p>
        <div class="modal-footer">
            <x-button type='button' class="btn-danger btn-round" icon="bi bi-x-lg" name="Close" data-bs-dismiss="modal" />
            <x-button type='submit' class="btn-success btn-round" icon="bi bi-cash-coin" name="Record batch cash" />
        </div>
    </div>
</form>

<script>
    (function () {
        const pick = document.getElementById('batchCashPick');
        const target = document.getElementById('batchCashMembers');
        const footer = document.getElementById('batchCashFooter');

        pick.addEventListener('change', function () {
            footer.style.display = 'none';
            target.innerHTML = '<div class="text-muted small"><span class="spinner-border spinner-border-sm"></span> Loading members…</div>';
            $.get('/execute_form/view/batch_cash_members/' + encodeURIComponent(pick.value))
                .done(function (html) { $(target).html(html); footer.style.display = ''; })
                .fail(function () { target.innerHTML = '<div class="alert alert-danger mb-0">Couldn\'t load this batch. Please try again.</div>'; });
        });
    })();
</script>
