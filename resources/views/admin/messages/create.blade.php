@extends('layouts.app')

@section('title', 'TAC-GH | New Message')

@section('content')
    <main id="main" class="main">

        <x-breadcrumbs page="New Message" />

        <section class="section">
            <form id="messageForm" method="POST" action="{{ route('messages.store') }}">
                @csrf
                <x-notify-error :messages="$errors->all()" />

                <div class="row g-3">
                    <div class="col-lg-7">
                        {{-- 1. Who --}}
                        <div class="card mb-3">
                            <div class="card-body">
                                <h5 class="card-title mb-2">1. Who should get it?</h5>

                                <div class="btn-group mb-3 flex-wrap" role="group" aria-label="Recipients">
                                    @foreach(['filters' => 'Registrants by filter', 'picked' => 'Pick people', 'leaders' => 'Batch leaders'] as $value => $label)
                                        <input type="radio" class="btn-check" name="audience_type" id="audience_{{ $value }}" value="{{ $value }}" @checked(old('audience_type', 'filters') === $value)>
                                        <label class="btn btn-outline-primary" for="audience_{{ $value }}">{{ $label }}</label>
                                    @endforeach
                                </div>

                                <div data-audience="filters">
                                    <p class="small text-muted">Everyone registered for this event who matches all of these.</p>
                                    <div class="row g-2">
                                        @foreach(['confirmed' => 'Confirmation', 'payment' => 'Payment', 'registration' => 'Registered as', 'attendance_type' => 'Attendance', 'need_accommodation' => 'Accommodation', 'room' => 'Room'] as $key => $label)
                                            <div class="col-sm-6">
                                                <label class="form-label small text-muted mb-0" for="filter_{{ $key }}">{{ $label }}</label>
                                                <select class="form-select" name="filters[{{ $key }}]" id="filter_{{ $key }}">
                                                    @foreach($filterOptions[$key] as $value => $text)
                                                        <option value="{{ $value }}" @selected(old('filters.'.$key) === (string) $value)>{{ $text }}</option>
                                                    @endforeach
                                                </select>
                                            </div>
                                        @endforeach
                                        <div class="col-sm-6">
                                            <label class="form-label small text-muted mb-0" for="filter_gender">Gender</label>
                                            <select class="form-select" name="filters[gender]" id="filter_gender">
                                                <option value="">Any</option>
                                                @foreach($genders as $gender)
                                                    <option value="{{ $gender->id }}" @selected(old('filters.gender') == $gender->id)>{{ $gender->name }}</option>
                                                @endforeach
                                            </select>
                                        </div>
                                    </div>
                                </div>

                                <div data-audience="picked" class="d-none">
                                    <label class="form-label small text-muted mb-0" for="peopleSearch">Search by name, phone or registration number</label>
                                    <input type="search" class="form-control" id="peopleSearch" placeholder="Type at least 2 letters" autocomplete="off">
                                    <div id="peopleResults" class="list-group my-2" style="max-height: 240px; overflow-y: auto"></div>
                                    <div class="small text-muted mb-1">Selected: <span id="pickedCount">0</span></div>
                                    <div id="pickedList" class="d-flex flex-wrap gap-2"></div>
                                </div>

                                <div data-audience="leaders" class="d-none">
                                    <p class="small text-muted">Sent to each batch leader's own phone / WhatsApp number.</p>
                                    <div class="form-check">
                                        <input class="form-check-input" type="radio" name="leaders" id="leaders_all" value="all" @checked(old('leaders', 'all') === 'all')>
                                        <label class="form-check-label" for="leaders_all">All batch leaders ({{ $batches->count() }})</label>
                                    </div>
                                    <div class="form-check mb-2">
                                        <input class="form-check-input" type="radio" name="leaders" id="leaders_picked" value="picked" @checked(old('leaders') === 'picked')>
                                        <label class="form-check-label" for="leaders_picked">Only these batches:</label>
                                    </div>
                                    <div class="border rounded p-2" style="max-height: 220px; overflow-y: auto">
                                        @forelse($batches as $batch)
                                            <div class="form-check">
                                                <input class="form-check-input batch-pick" type="checkbox" name="batch_ids[]" value="{{ $batch->id }}" id="batch_{{ $batch->id }}" @checked(in_array($batch->id, (array) old('batch_ids', [])))>
                                                <label class="form-check-label small" for="batch_{{ $batch->id }}">{{ $batch->batch_no }} – {{ $batch->email }}{{ $batch->phone_number ? ' · '.$batch->phone_number : '' }}</label>
                                            </div>
                                        @empty
                                            <div class="small text-muted">No batches for this event.</div>
                                        @endforelse
                                    </div>
                                </div>
                            </div>
                        </div>

                        {{-- 2. What --}}
                        <div class="card mb-3">
                            <div class="card-body">
                                <h5 class="card-title mb-2">2. Message</h5>

                                <div class="mb-2">
                                    @foreach($channels as $value => $label)
                                        <div class="form-check form-check-inline">
                                            <input class="form-check-input" type="radio" name="channel" id="channel_{{ $value }}" value="{{ $value }}" @checked(old('channel', 'sms') === $value)>
                                            <label class="form-check-label" for="channel_{{ $value }}">{{ $label }}</label>
                                        </div>
                                    @endforeach
                                </div>

                                <textarea class="form-control" name="body" id="messageBody" rows="6" maxlength="{{ $maxLength }}" required
                                          placeholder="e.g. Hello {first_name}, your balance for {event} is GHS {balance}. Please pay before Friday.">{{ old('body') }}</textarea>
                                <div class="d-flex justify-content-between small text-muted mt-1">
                                    <span>Placeholders are filled in for each person.</span>
                                    <span id="charCount">0 / {{ $maxLength }}</span>
                                </div>

                                <div class="mt-2 d-flex flex-wrap gap-1">
                                    @foreach($tags as $tag => $label)
                                        <button type="button" class="btn btn-sm btn-light border insert-tag" data-tag="{{ '{'.$tag.'}' }}" title="{{ $label }}">{{ '{'.$tag.'}' }}</button>
                                    @endforeach
                                </div>
                                <p class="small text-muted mt-2 mb-0">
                                    SMS goes to Ghana numbers only. WhatsApp uses the WhatsApp number, or the phone number when there is none.
                                    Long SMS are sent in parts (153 characters each), and each part is charged.
                                </p>
                            </div>
                        </div>
                    </div>

                    {{-- 3. Check and send --}}
                    <div class="col-lg-5">
                        <div class="card mb-3 position-sticky" style="top: 80px">
                            <div class="card-body">
                                <h5 class="card-title mb-2">3. Check and send</h5>
                                <p class="small text-muted">Preview shows how many people will get it and exactly what a few of them will receive.</p>
                                <div id="previewErrors" class="alert alert-danger d-none small"></div>
                                <div id="previewResult" class="small"></div>

                                <div class="d-flex gap-2 mt-3">
                                    <button type="button" class="btn btn-outline-primary" id="previewBtn"><i class="bi bi-eye"></i> Preview</button>
                                    <button type="submit" class="btn btn-primary" id="sendBtn"><i class="bi bi-send"></i> Send</button>
                                </div>
                                <a href="{{ route('messages') }}" class="small d-inline-block mt-3">Back to messages</a>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </section>
    </main>
@endsection

@push('scripts')
    <script>
        (function () {
            const form = document.getElementById('messageForm');
            const body = document.getElementById('messageBody');
            const csrf = @json(csrf_token());
            const peopleUrl = @json(route('messages.people'));
            const previewUrl = @json(route('messages.preview'));
            const maxLength = {{ $maxLength }};
            let lastPreview = null;

            const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]));

            // Recipient sections
            function showAudience() {
                const type = form.querySelector('input[name="audience_type"]:checked').value;
                form.querySelectorAll('[data-audience]').forEach((el) => el.classList.toggle('d-none', el.dataset.audience !== type));
                lastPreview = null;
            }
            form.querySelectorAll('input[name="audience_type"]').forEach((el) => el.addEventListener('change', showAudience));
            showAudience();
            form.querySelectorAll('.batch-pick').forEach((el) => el.addEventListener('change', () => { document.getElementById('leaders_picked').checked = true; }));
            form.addEventListener('change', () => { lastPreview = null; });

            // Character counter with SMS parts
            function count() {
                const n = body.value.length;
                const parts = n === 0 ? 0 : (n <= 160 ? 1 : Math.ceil(n / 153));
                document.getElementById('charCount').textContent = n + ' / ' + maxLength + (parts ? ' · ' + parts + ' SMS ' + (parts === 1 ? 'part' : 'parts') + ' (before placeholders)' : '');
            }
            body.addEventListener('input', () => { count(); lastPreview = null; });
            count();

            // Placeholder buttons insert at the cursor
            document.querySelectorAll('.insert-tag').forEach((btn) => btn.addEventListener('click', () => {
                const tag = btn.dataset.tag;
                const start = body.selectionStart ?? body.value.length;
                const end = body.selectionEnd ?? body.value.length;
                body.value = body.value.slice(0, start) + tag + body.value.slice(end);
                body.focus();
                body.selectionStart = body.selectionEnd = start + tag.length;
                body.dispatchEvent(new Event('input'));
            }));

            // Pick people
            const picked = new Map();
            function renderPicked() {
                const list = document.getElementById('pickedList');
                list.innerHTML = '';
                picked.forEach((person, id) => {
                    const chip = document.createElement('span');
                    chip.className = 'badge bg-light text-dark border d-inline-flex align-items-center gap-1 p-2';
                    chip.innerHTML = esc(person.name) + '<input type="hidden" name="stage_ids[]" value="' + id + '">' +
                        '<button type="button" class="btn-close btn-close-sm ms-1" style="font-size: .6rem" aria-label="Remove"></button>';
                    chip.querySelector('button').addEventListener('click', () => { picked.delete(id); renderPicked(); lastPreview = null; });
                    list.appendChild(chip);
                });
                document.getElementById('pickedCount').textContent = picked.size;
            }
            let searchTimer = null;
            document.getElementById('peopleSearch').addEventListener('input', (e) => {
                clearTimeout(searchTimer);
                const term = e.target.value.trim();
                const results = document.getElementById('peopleResults');
                if (term.length < 2) { results.innerHTML = ''; return; }
                searchTimer = setTimeout(async () => {
                    const res = await fetch(peopleUrl + '?search=' + encodeURIComponent(term), {headers: {'Accept': 'application/json'}});
                    const people = res.ok ? await res.json() : [];
                    results.innerHTML = people.length ? '' : '<div class="small text-muted p-2">Nobody found.</div>';
                    people.forEach((p) => {
                        const item = document.createElement('button');
                        item.type = 'button';
                        item.className = 'list-group-item list-group-item-action small d-flex justify-content-between';
                        item.innerHTML = '<span>' + esc(p.name) + ' <span class="text-muted">' + esc(p.reg_no || 'Not confirmed') + '</span></span><span class="text-muted">' + esc(p.phone) + '</span>';
                        item.addEventListener('click', () => { picked.set(p.id, p); renderPicked(); lastPreview = null; });
                        results.appendChild(item);
                    });
                }, 300);
            });

            // Preview
            async function preview() {
                const errors = document.getElementById('previewErrors');
                const result = document.getElementById('previewResult');
                errors.classList.add('d-none');
                result.innerHTML = '<span class="text-muted">Checking…</span>';
                const res = await fetch(previewUrl, {method: 'POST', headers: {'Accept': 'application/json', 'X-CSRF-TOKEN': csrf}, body: new FormData(form)});
                const data = await res.json().catch(() => ({}));
                if (!res.ok) {
                    result.innerHTML = '';
                    errors.innerHTML = data.errors ? Object.values(data.errors).flat().map(esc).join('<br>') : esc(data.message || 'Preview failed.');
                    errors.classList.remove('d-none');
                    return null;
                }
                const labels = {sms: 'SMS', whatsapp: 'WhatsApp'};
                let html = '<div class="fs-5 fw-bold mb-1">' + data.people + ' ' + (data.people === 1 ? 'person' : 'people') + '</div><ul class="mb-2">';
                Object.entries(data.channels).forEach(([ch, c]) => {
                    html += '<li>' + labels[ch] + ': <strong>' + c.send + '</strong> to send' + (c.skipped ? ', <span class="text-warning-emphasis">' + c.skipped + ' skipped</span>' : '') + '</li>';
                });
                html += '</ul>';
                data.samples.forEach((s) => {
                    html += '<div class="border rounded p-2 mb-2 bg-light"><div class="text-muted mb-1">' + esc(s.name) + ' · ' + labels[s.channel] + ' · ' + esc(s.phone) + '</div><div style="white-space: pre-wrap">' + esc(s.message) + '</div></div>';
                });
                if (data.skipped_samples.length) {
                    html += '<div class="text-muted">Skipped, e.g.: ' + data.skipped_samples.map((s) => esc(s.name) + ' (' + labels[s.channel] + ': ' + esc(s.note) + ')').join('; ') + '</div>';
                }
                result.innerHTML = html;
                lastPreview = data;

                return data;
            }
            document.getElementById('previewBtn').addEventListener('click', preview);

            // Send: always confirm with the real numbers
            form.addEventListener('submit', async (e) => {
                if (form.dataset.confirmed === '1') { return; }
                e.preventDefault();
                const data = lastPreview || await preview();
                if (!data) { return; }
                const total = Object.values(data.channels).reduce((sum, c) => sum + c.send, 0);
                if (total === 0) { alert('Nobody can be reached with these choices.'); return; }
                if (confirm('Send ' + total + ' ' + (total === 1 ? 'message' : 'messages') + ' to ' + data.people + ' ' + (data.people === 1 ? 'person' : 'people') + '? This cannot be undone.')) {
                    form.dataset.confirmed = '1';
                    document.getElementById('sendBtn').disabled = true;
                    form.submit();
                }
            });
        })();
    </script>
@endpush
