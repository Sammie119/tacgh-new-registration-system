@props([
    // [['label' => 'Your Details', 'note' => null], ...]
    'steps' => [],
    // 1-based step the person is on now; anything past the last step means all done.
    'current' => 1,
    // One line under the bar explaining what to do next.
    'message' => null,
])
@php
    $total = count($steps);
    $allDone = $current > $total;
    $currentLabel = $allDone ? 'Complete' : ($steps[$current - 1]['label'] ?? '');
@endphp
@once
    <style>
        .reg-steps { list-style: none; display: flex; margin: 0; padding: 0; }
        .reg-steps li { flex: 1 1 0; position: relative; text-align: center; }
        /* Connector line to the previous step */
        .reg-steps li + li::before {
            content: ""; position: absolute; top: 18px; right: 50%; width: 100%; height: 3px;
            background: #dee2e6; z-index: 0;
        }
        .reg-steps li.done + li::before, .reg-steps li.done + li.done::before { background: #198754; }
        .reg-steps .dot {
            position: relative; z-index: 1; display: inline-flex; align-items: center; justify-content: center;
            width: 38px; height: 38px; border-radius: 50%; font-weight: 700;
            background: #fff; border: 3px solid #dee2e6; color: #6c757d;
        }
        .reg-steps li.done .dot { background: #198754; border-color: #198754; color: #fff; }
        .reg-steps li.current .dot { background: #0d6efd; border-color: #0d6efd; color: #fff; box-shadow: 0 0 0 5px rgba(13, 110, 253, .18); }
        .reg-steps .label { display: block; margin-top: .4rem; font-weight: 600; font-size: .9rem; color: #6c757d; }
        .reg-steps li.done .label { color: #198754; }
        .reg-steps li.current .label { color: #0d6efd; }
        .reg-steps .note { display: block; font-size: .78rem; color: #6c757d; }
        /* Phones: circles only, the "Step x of y" line says where you are. */
        @media (max-width: 575.98px) {
            .reg-steps .label, .reg-steps .note { display: none; }
            .reg-steps .dot { width: 30px; height: 30px; font-size: .85rem; border-width: 2px; }
            .reg-steps li + li::before { top: 14px; }
        }
    </style>
@endonce
<div {{ $attributes->merge(['class' => 'card mb-3']) }}>
    <div class="card-body pt-4 pb-3">
        <ol class="reg-steps" aria-label="Registration progress">
            @foreach($steps as $i => $step)
                @php
                    $n = $i + 1;
                    $state = $n < $current ? 'done' : ($n === $current ? 'current' : 'todo');
                @endphp
                <li class="{{ $state }}" @if($state === 'current') aria-current="step" @endif>
                    <span class="dot">
                        @if($state === 'done')
                            <i class="bi bi-check-lg" aria-hidden="true"></i><span class="visually-hidden">Done:</span>
                        @else
                            {{ $n }}
                        @endif
                    </span>
                    <span class="label">{{ $step['label'] }}</span>
                    @if(! empty($step['note']))
                        <span class="note">{{ $step['note'] }}</span>
                    @endif
                </li>
            @endforeach
        </ol>

        <div class="mt-3 text-center">
            <div class="fw-semibold" data-progress-step="{{ $allDone ? 'complete' : $current }}">
                @if($allDone)
                    <i class="bi bi-check-circle-fill text-success"></i> All steps complete
                @else
                    Step {{ $current }} of {{ $total }} · {{ $currentLabel }}
                @endif
            </div>
            @if($message)
                <div class="small text-muted">{{ $message }}</div>
            @endif
        </div>
    </div>
</div>
