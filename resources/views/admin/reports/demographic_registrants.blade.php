{{-- The registrants behind one count on the Demographics report (loaded into <x-modal />). --}}
@php
    $total = $rows->count();
    $period = $event && $event->start_date
        ? \Carbon\Carbon::parse($event->start_date)->format('j M Y').($event->end_date ? ' – '.\Carbon\Carbon::parse($event->end_date)->format('j M Y') : '')
        : null;
    $listId = 'demographic-registrants-'.\Illuminate\Support\Str::random(8);
    $printUrl = route('demographics_report.registrants.print', ['category' => $category, 'value' => $value]);
@endphp
<div class="demographic-registrants" id="{{ $listId }}">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <div>
            <div class="fw-semibold">{{ $label }}</div>
            <div class="small text-muted">
                {{ number_format($total) }} {{ \Illuminate\Support\Str::plural('registrant', $total) }}
                @if($event) · {{ $event->name }}@if($period) ({{ $period }})@endif @endif
            </div>
        </div>
        @if($total > 0)
            <input type="search" class="form-control form-control-sm" style="max-width: 260px" placeholder="Search name or phone" data-registrant-search aria-label="Search registrants by name or phone">
        @endif
    </div>

    @if($total === 0)
        <div class="alert alert-light border text-center mb-0">No registrants in this category.</div>
    @else
        <div class="small text-muted mb-1" data-registrant-showing>Showing {{ number_format($total) }} of {{ number_format($total) }}</div>
        <div class="table-responsive">
            <table class="table table-sm table-striped align-middle mb-0">
                <thead>
                <tr>
                    <th style="width: 50px">#</th>
                    <th>Full name</th>
                    <th>Phone number</th>
                    <th>Room</th>
                </tr>
                </thead>
                <tbody>
                @foreach($rows as $i => $row)
                    <tr data-name="{{ mb_strtolower($row->name) }}" data-phone="{{ preg_replace('/\D/', '', (string) $row->phone) }}">
                        <td data-row-no>{{ $i + 1 }}</td>
                        <td>{{ $row->name }}</td>
                        <td class="text-nowrap">{{ $row->phone ?: '—' }}</td>
                        <td class="small">{!! $row->room !== null ? e($row->room) : '<span class="text-muted">Not Assigned</span>' !!}</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
        <div class="alert alert-light border text-center mt-2 mb-0 d-none" data-registrant-none></div>
    @endif

    <div class="modal-footer px-0 pb-0 mt-3">
        @if($total > 0)
            <a href="{{ $printUrl }}" target="_blank" rel="noopener" class="btn btn-primary" data-registrant-print data-base-url="{{ $printUrl }}">
                <i class="bi bi-printer"></i> Print
            </a>
        @endif
        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">
            <i class="bi bi-x-lg"></i> Close
        </button>
    </div>
</div>

<script>
    (function () {
        const root = document.getElementById(@json($listId));
        if (!root) return;
        const input = root.querySelector('[data-registrant-search]');
        if (!input) return;
        const rows = Array.from(root.querySelectorAll('tbody tr'));
        const showing = root.querySelector('[data-registrant-showing]');
        const none = root.querySelector('[data-registrant-none]');
        const print = root.querySelector('[data-registrant-print]');
        const total = rows.length;

        input.addEventListener('input', function () {
            const text = input.value.trim().toLowerCase();
            // Spaces, + and a leading 0 ignored, so 0244… finds +233244…
            const digits = text.replace(/\D/g, '').replace(/^0+/, '');
            let shown = 0;
            rows.forEach(function (row) {
                const match = text === '' || row.dataset.name.includes(text) || (digits !== '' && row.dataset.phone.includes(digits));
                row.classList.toggle('d-none', !match);
                if (match) { row.querySelector('[data-row-no]').textContent = ++shown; }
            });
            showing.textContent = 'Showing ' + shown.toLocaleString() + ' of ' + total.toLocaleString();
            none.classList.toggle('d-none', shown > 0);
            none.textContent = shown > 0 ? '' : 'No registrants match "' + input.value.trim() + '".';
            // Print what's shown.
            print.href = print.dataset.baseUrl + (text === '' ? '' : '&search=' + encodeURIComponent(input.value.trim()));
        });
    })();
</script>
