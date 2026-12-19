@extends('layouts.app')

@section('title', 'TAC-GH | Message')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="Message" />

        @php
            $c = $progress['counts'];
            $statusLabels = ['pending' => 'Waiting', 'sending' => 'Sending', 'sent' => 'Sent', 'failed' => 'Failed', 'skipped' => 'Skipped'];
            $statusClasses = ['pending' => 'bg-light text-secondary border', 'sending' => 'bg-info text-dark', 'sent' => 'bg-success', 'failed' => 'bg-danger', 'skipped' => 'bg-secondary'];
        @endphp

        <section class="section">
            <div class="card">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start flex-wrap gap-2">
                        <div>
                            <h5 class="card-title mb-0">{{ $campaign->channelLabel() }} message</h5>
                            <p class="small text-muted mb-0">Created {{ $campaign->created_at->format('d M Y, H:i') }} by {{ $campaign->sender->name ?? '—' }}</p>
                        </div>
                        <a href="{{ route('messages') }}" class="btn btn-outline-secondary mt-3">All messages</a>
                    </div>

                    <div class="border rounded p-3 bg-light my-3" style="white-space: pre-wrap">{{ $campaign->body }}</div>

                    {{-- Progress --}}
                    <div id="sendProgress" data-url="{{ route('messages.send_next', $campaign->id) }}" data-sending="{{ $progress['done'] ? '0' : '1' }}">
                        <div class="d-flex justify-content-between small mb-1">
                            <span id="progressText">
                                @if($campaign->status === 'done') Finished.
                                @elseif($campaign->status === 'cancelled') Cancelled.
                                @else Sending… keep this page open.
                                @endif
                            </span>
                            <span><span id="progressPercent">{{ $progress['percent'] }}</span>%</span>
                        </div>
                        <div class="progress mb-3" style="height: 18px">
                            <div class="progress-bar {{ $progress['done'] ? '' : 'progress-bar-striped progress-bar-animated' }}" id="progressBar" role="progressbar" style="width: {{ $progress['percent'] }}%"></div>
                        </div>

                        <div class="d-flex flex-wrap gap-3 mb-3">
                            @foreach(['sent', 'failed', 'skipped', 'pending'] as $s)
                                <div class="p-2 px-3 rounded bg-light">
                                    <div class="small text-muted">{{ $statusLabels[$s] }}</div>
                                    <div class="fs-5 fw-bold" data-count="{{ $s }}">{{ $s === 'pending' ? $c['pending'] + $c['sending'] : $c[$s] }}</div>
                                </div>
                            @endforeach
                        </div>

                        <div class="d-flex flex-wrap gap-2 mb-3">
                            @if($campaign->status === 'sending')
                                <button type="button" class="btn btn-outline-primary btn-sm" id="pauseBtn"><i class="bi bi-pause"></i> Pause</button>
                                <form action="{{ route('messages.cancel', $campaign->id) }}" method="POST" onsubmit="return confirm('Stop sending? Messages not sent yet will not be sent.')">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-danger btn-sm"><i class="bi bi-x-circle"></i> Stop sending</button>
                                </form>
                            @endif
                            @if($c['failed'] > 0 && $campaign->status !== 'cancelled')
                                <form action="{{ route('messages.retry_failed', $campaign->id) }}" method="POST">
                                    @csrf
                                    <button type="submit" class="btn btn-outline-warning btn-sm" id="retryBtn"><i class="bi bi-arrow-repeat"></i> Retry {{ $c['failed'] }} failed</button>
                                </form>
                            @endif
                        </div>
                    </div>

                    {{-- Recipients --}}
                    <div class="d-flex flex-wrap gap-1 mb-2 small">
                        <a href="{{ route('messages.show', $campaign->id) }}" class="btn btn-sm {{ $status ? 'btn-light border' : 'btn-primary' }}">All</a>
                        @foreach($statusLabels as $s => $label)
                            <a href="{{ route('messages.show', [$campaign->id, 'status' => $s]) }}" class="btn btn-sm {{ $status === $s ? 'btn-primary' : 'btn-light border' }}">{{ $label }} ({{ $c[$s] }})</a>
                        @endforeach
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm align-middle">
                            <thead>
                                <tr><th>Name</th><th>Channel</th><th>Number</th><th>Message</th><th>Status</th></tr>
                            </thead>
                            <tbody>
                                @forelse($recipients as $r)
                                    <tr>
                                        <td class="small">{{ $r->name }}</td>
                                        <td class="small">{{ $r->channel === 'sms' ? 'SMS' : 'WhatsApp' }}</td>
                                        <td class="small text-nowrap">{{ $r->phone ?? '—' }}</td>
                                        <td class="small" style="max-width: 420px; white-space: pre-wrap">{{ $r->message }}</td>
                                        <td class="small">
                                            <span class="badge {{ $statusClasses[$r->status] ?? 'bg-light' }}">{{ $statusLabels[$r->status] ?? $r->status }}</span>
                                            @if($r->note)<div class="text-muted">{{ $r->note }}</div>@endif
                                        </td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="text-muted">No messages here.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    {{ $recipients->links() }}
                </div>
            </div>
        </section>
    </main>
@endsection

@push('scripts')
    <script>
        (function () {
            const box = document.getElementById('sendProgress');
            if (!box || box.dataset.sending !== '1') { return; }

            const csrf = @json(csrf_token());
            const pauseBtn = document.getElementById('pauseBtn');
            const text = document.getElementById('progressText');
            let paused = false;
            let errors = 0;

            pauseBtn?.addEventListener('click', () => {
                paused = !paused;
                pauseBtn.innerHTML = paused ? '<i class="bi bi-play"></i> Resume' : '<i class="bi bi-pause"></i> Pause';
                text.textContent = paused ? 'Paused. Press Resume to carry on.' : 'Sending… keep this page open.';
                if (!paused) { step(); }
            });

            function show(p) {
                document.getElementById('progressPercent').textContent = p.percent;
                document.getElementById('progressBar').style.width = p.percent + '%';
                box.querySelector('[data-count="sent"]').textContent = p.counts.sent;
                box.querySelector('[data-count="failed"]').textContent = p.counts.failed;
                box.querySelector('[data-count="skipped"]').textContent = p.counts.skipped;
                box.querySelector('[data-count="pending"]').textContent = p.counts.pending + p.counts.sending;
            }

            // Ask the server for the next few messages until none are left.
            async function step() {
                if (paused) { return; }
                try {
                    const res = await fetch(box.dataset.url, {method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf}});
                    if (!res.ok) { throw new Error(res.status); }
                    const p = await res.json();
                    errors = 0;
                    show(p);
                    if (p.done) {
                        text.textContent = 'Finished. Reloading…';
                        setTimeout(() => window.location.reload(), 800);
                        return;
                    }
                    setTimeout(step, 300);
                } catch (e) {
                    errors++;
                    text.textContent = errors < 5 ? 'Connection problem, trying again…' : 'Sending stopped because of a connection problem. Reload the page to carry on.';
                    if (errors < 5) { setTimeout(step, 3000 * errors); }
                }
            }
            step();
        })();
    </script>
@endpush
