{{-- A checkout started on Paystack but not confirmed: never shown as paid. --}}
@if(! empty($pending_attempt))
    <div class="alert alert-info d-flex align-items-start gap-2" role="status" data-pending-attempt>
        <i class="bi bi-hourglass-split fs-5"></i>
        <div>
            You started a payment of <strong>GHS {{ number_format($pending_attempt->amount, 2) }}</strong>
            on {{ $pending_attempt->created_at->format('j M Y, g:i a') }} but it wasn't completed.
            If you finished paying, it will show here shortly. Otherwise, use <strong>Pay now</strong> to try again.
            <div class="small text-muted">Paystack reference: {{ $pending_attempt->reference }}</div>
        </div>
    </div>
@endif
