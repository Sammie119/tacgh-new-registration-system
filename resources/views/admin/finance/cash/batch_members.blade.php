{{-- Loaded into the batch cash popup: each member's balance, prefilled --}}
@if($members->isEmpty())
    <div class="alert alert-warning mb-0">No confirmed members in this batch yet.</div>
@else
    <div class="table-responsive">
        <table class="table table-sm align-middle mb-1">
            <thead><tr><th>Member</th><th class="text-end">Fee</th><th class="text-end">Paid</th><th class="text-end">Balance</th><th style="width: 140px">Cash (GHS)</th></tr></thead>
            <tbody>
            @foreach($members as $m)
                <tr>
                    <td>{{ $m['name'] }}@if(! empty($m['included']))<span class="badge bg-info text-dark ms-1">Already registered</span>@endif<div class="small text-muted">{{ $m['reg_no'] }}</div></td>
                    <td class="text-end">{{ number_format($m['fee'], 2) }}</td>
                    <td class="text-end">{{ number_format($m['paid'], 2) }}</td>
                    <td class="text-end">{{ number_format($m['balance'], 2) }}</td>
                    <td>
                        @if($m['balance'] > 0)
                            <input type="number" name="amounts[{{ $m['stage_id'] }}]" class="form-control form-control-sm batch-cash-amount"
                                   step="0.01" min="0" max="{{ number_format($m['balance'], 2, '.', '') }}" value="{{ number_format($m['balance'], 2, '.', '') }}">
                        @else
                            <span class="small text-success">Paid</span>
                        @endif
                    </td>
                </tr>
            @endforeach
            </tbody>
            <tfoot><tr class="fw-bold"><td colspan="4" class="text-end">Total cash</td><td>GHS <span id="batchCashTotal">0.00</span></td></tr></tfoot>
        </table>
    </div>
    <div class="small text-muted">Set an amount to 0 to leave that member out.</div>
    <script>
        (function () {
            const total = () => {
                let sum = 0;
                document.querySelectorAll('.batch-cash-amount').forEach(i => { sum += parseFloat(i.value) || 0; });
                document.getElementById('batchCashTotal').textContent = sum.toFixed(2);
            };
            document.querySelectorAll('.batch-cash-amount').forEach(i => i.addEventListener('input', total));
            total();
        })();
    </script>
@endif
