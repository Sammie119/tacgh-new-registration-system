@props(['type' => 'button', 'icon' => 'bi bi-plus-lg', 'name' => 'Button'])
@php
    // Buttons that open a create/edit form or delete something are hidden
    // from staff with Read-only access on this page (the server refuses them anyway).
    $changesData = preg_match('#/execute_form/(create|edit|view/(cash_payment|user_roles|assign_permissions|generate_rooms))/#', (string) $attributes->get('data-bs-url'))
        || str_contains((string) $attributes->get('onclick'), 'deleteFunction(');
@endphp
@if(! ($changesData && auth()->check() && ! page_writable()))
<button type = '{{$type}}' {{ $attributes->merge(['class' => 'btn rounded-pill']) }}>
    <i class="{{$icon}}"></i>
    {{ $name }}
</button>
@endif
