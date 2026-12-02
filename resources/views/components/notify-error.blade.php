@props(['messages', 'type' => 0])

@empty($messages)

@else
    @if($type === 1)
        {{-- Success messages fade out on their own. --}}
        <div class="alert alert-success alert-dismissible fade show get-alert" role="alert">
            <i class="bi bi-check-circle-fill me-1"></i>
            @foreach ((array) $messages as $message)
                <span class="text-success">{{ $message }}<br></span>
            @endforeach
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @else
        {{-- Errors stay until dismissed, so there is time to read and fix them. --}}
        <div class="alert alert-danger alert-dismissible fade show" role="alert">
            <i class="bi bi-exclamation-triangle-fill me-1"></i>
            @if($type !== 2 && count((array) $messages) > 1)
                <strong>Please fix the following:</strong><br>
            @endif
            @foreach ((array) $messages as $message)
                <span class="text-danger">{{ $message }}<br></span>
            @endforeach
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
        </div>
    @endif
@endempty

@push('scripts')
    <script>
        $(".get-alert").fadeTo(6000, 500).slideUp(500, function(){
            $(".get-alert").slideUp(500);
        });
    </script>
@endpush
