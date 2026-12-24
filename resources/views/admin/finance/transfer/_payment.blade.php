{{-- The payment being transferred: amount, reference, date and mode. --}}
<table class="table table-sm mb-3">
    <tbody>
    <tr><th style="width: 200px">Amount</th><td class="fw-semibold">GHS {{ number_format($payment->amount_paid, 2) }}</td></tr>
    <tr><th>Reference</th><td><code>{{ $reference ?? '—' }}</code></td></tr>
    <tr><th>Date paid</th><td>{{ $payment->date_paid ?? $payment->created_at?->format('Y-m-d') }}</td></tr>
    <tr><th>Mode</th><td>{{ $payment->payment_mode ?? 'Paystack' }}</td></tr>
    </tbody>
</table>
