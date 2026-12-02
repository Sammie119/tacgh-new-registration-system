@props(['type' => 'text', 'name', 'required' => false, 'label', 'row' => 5])
@php
    // "title[]" / "reg[0][amount]" -> the dotted key Laravel uses for errors and old input.
    $fieldKey = trim(str_replace(['[]', '[', ']'], ['', '.', ''], $name), '.');
    $errorBag = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $fieldError = $errorBag->first($fieldKey);
    // After a failed submit, show what the person typed instead of the
    // original value - never for passwords or files.
    $oldValue = ! in_array($type, ['password', 'file'], true) && request()->hasSession()
        ? request()->old($fieldKey)
        : null;
    $oldValue = is_array($oldValue) ? null : $oldValue;
    $fieldClass = 'form-control'.($fieldError ? ' is-invalid' : '');
@endphp

@if($type === 'textarea')
    <div class="form-floating form-floating-custom">
        <textarea
            {!! $attributes->merge(['class' => $fieldClass]) !!}
            name="{{ $name }}"
            id="{{ $name }}"
            rows="{{ $row }}"
            {{ $required ? 'required' : '' }}
        >@if($oldValue !== null){{ $oldValue }}@else{{ $slot }}@endif</textarea>
        <label for="{{ $name }}">{{ $label }} <span style="color: red">{{ $required ? '*' : '' }}</span></label>
        @if($fieldError)
            <div class="invalid-feedback">{{ $fieldError }}</div>
        @endif
    </div>
@else
    @php
        $inputAttributes = $oldValue !== null
            ? $attributes->except('value')->merge(['value' => $oldValue])
            : $attributes;
    @endphp
    <div class="form-floating form-floating-custom">
        <input
            type="{{ $type }}"
            name="{{ $name }}"
            {!! $inputAttributes->merge(['class' => $fieldClass]) !!}
            id="{{ $name }}"
            placeholder=""
            {{ $required ? 'required' : '' }}
        />
        <label for="{{ $name }}">{{ $label }} <span style="color: red">{{ $required ? '*' : '' }}</span></label>
        @if($fieldError)
            <div class="invalid-feedback">{{ $fieldError }}</div>
        @endif
    </div>
@endif
