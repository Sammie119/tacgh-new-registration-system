@props(['paginator', 'label' => 'results'])
{{-- "Showing 1–50 of 312 registrants" - shown even when everything fits on one page. --}}
<div {{ $attributes->merge(['class' => 'small text-muted mb-2']) }}>
    @if($paginator->total() === 0)
        No {{ $label }} found
    @else
        Showing {{ number_format($paginator->firstItem()) }}–{{ number_format($paginator->lastItem()) }} of <strong>{{ number_format($paginator->total()) }}</strong> {{ $label }}
    @endif
</div>
