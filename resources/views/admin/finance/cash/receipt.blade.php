{{-- Cash Payments > View: everyone on one receipt --}}
<div class="row g-2 mb-3 small">
    <div class="col-sm-4"><div class="text-muted">Receipt</div><code class="fs-6">{{ $r->receipt }}</code></div>
    <div class="col-sm-4"><div class="text-muted">Date received</div><div class="fw-semibold">{{ \Carbon\Carbon::parse($r->date)->format('j M Y') }}</div></div>
    <div class="col-sm-4"><div class="text-muted">Total</div><div class="fw-semibold text-success">GHS {{ number_format($r->amount, 2) }}</div></div>
    <div class="col-sm-4"><div class="text-muted">Recorded by</div><div>{{ $r->recorded_by }}</div></div>
    <div class="col-sm-4"><div class="text-muted">Recorded at</div><div>{{ $r->recorded_at }}</div></div>
    <div class="col-sm-4"><div class="text-muted">Note</div><div>{{ $r->note ?: '—' }}</div></div>
</div>

@if($r->lines->count() > 8)
    <input type="search" class="form-control form-control-sm mb-2" placeholder="Find a person on this receipt…"
           oninput="const q = this.value.toLowerCase(); document.querySelectorAll('#cashReceiptLines tbody tr').forEach(tr => tr.style.display = tr.textContent.toLowerCase().includes(q) ? '' : 'none')">
@endif

<div class="table-responsive" style="max-height: 50vh; overflow-y: auto">
    <table class="table table-sm table-striped align-middle mb-0" id="cashReceiptLines">
        <thead class="sticky-top bg-white"><tr><th>#</th><th>Paid For</th><th>Reg. No.</th><th class="text-end">Amount (GHS)</th></tr></thead>
        <tbody>
        @foreach($r->lines as $line)
            <tr>
                <td>{{ $loop->iteration }}</td>
                <td>{{ $line->name }}</td>
                <td class="small">{{ $line->reg_no }}</td>
                <td class="text-end">{{ number_format($line->amount, 2) }}</td>
            </tr>
        @endforeach
        </tbody>
        <tfoot><tr class="fw-bold"><td colspan="3" class="text-end">Total ({{ $r->lines->count() }} {{ \Illuminate\Support\Str::plural('person', $r->lines->count()) }})</td><td class="text-end">{{ number_format($r->amount, 2) }}</td></tr></tfoot>
    </table>
</div>

<hr>
<form method="POST" action="{{ route('cash_payment.void', $r->receipt) }}" class="d-flex flex-wrap gap-2 align-items-center"
      onsubmit="this.querySelector('button[type=submit]').disabled = true">
    @csrf
    <span class="small text-muted">Recorded in error? Voiding removes this receipt for everyone on it.</span>
    <input type="text" name="reason" class="form-control form-control-sm" style="max-width: 260px" placeholder="Reason to void" required maxlength="200">
    <button type="submit" class="btn btn-sm btn-outline-danger">Void receipt</button>
</form>
