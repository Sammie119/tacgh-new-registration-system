@props(['options'=> [], 'selected' => 0, 'type' => 0, 'values' => [], 'required' => false, 'name', 'label', 'get_name' =>''])
@php
    $errorBag = $errors ?? new \Illuminate\Support\ViewErrorBag;
    $fieldError = $errorBag->first($name);
    // After a failed submit, keep the option the person picked.
    $oldValue = request()->hasSession() ? request()->old($name) : null;
    if ($oldValue !== null && ! is_array($oldValue)) {
        $selected = $oldValue;
    }
@endphp
<div class="form-floating form-floating-custom">

    <select
        {!! $attributes->merge(['class' => 'form-control'.($fieldError ? ' is-invalid' : '')]) !!}
        {{ $required ? 'required' : '' }}
        id="{{ $name }}"
        name="{{ $name }}"
    >
        <option selected disabled value="">--Select--</option>
        @if($type == 0)
            @foreach ($options as $option)
                <option @if ($selected == $option['id']) selected @endif value="{{ $option['id'] }}">{{ $option['name'] }}</option>
            @endforeach

        @elseif($type == 'role')
            @foreach ($options as $option)
                <option @if ($selected == $option['id']) selected @endif value="{{ $option['name'] }}">{{ $option['name'] }}</option>
            @endforeach

        @else
            @foreach ($options as $key => $option)
                <option @if ($selected == $values[$key]) selected @endif value="{{ $values[$key] }}">{{ $option }}</option>
            @endforeach
        @endif
    </select>
    <label for="{{ $name }}">{{ $label }} <span style="color: red">{{ $required ? '*' : '' }}</span></label>
    @if($fieldError)
        <div class="invalid-feedback">{{ $fieldError }}</div>
    @endif
</div>

