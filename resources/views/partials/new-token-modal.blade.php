{{-- Shown once, right after a new individual or batch registration: the login token and whether the SMS / WhatsApp went out. $newToken = session('new_token'). --}}
@php
    $delivery = $newToken['delivery'] ?? [];
    $channels = ['whatsapp' => 'WhatsApp', 'sms' => 'SMS'];
@endphp
<div class="modal fade" id="newTokenModal" tabindex="-1" aria-labelledby="newTokenModalLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="newTokenModalLabel">
                    <i class="bi bi-key-fill me-1"></i>
                    {{ ($newToken['kind'] ?? '') === 'batch' ? 'Your batch login token' : 'Your login token' }}
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body text-center">
                <div class="d-flex justify-content-center align-items-center gap-2 mb-2">
                    <span id="newTokenValue" class="fs-2 fw-bold font-monospace px-3 py-1 border rounded bg-light" style="letter-spacing: .15em">{{ $newToken['token'] ?? '' }}</span>
                    <button type="button" class="btn btn-outline-secondary" id="newTokenCopy" aria-label="Copy token">
                        <i class="bi bi-clipboard"></i> <span>Copy</span>
                    </button>
                </div>
                @if(($newToken['kind'] ?? '') === 'batch')
                    <p class="small text-muted mb-2">Batch token: it opens your whole batch.</p>
                @endif

                <ul class="list-unstyled text-start d-inline-block mb-3">
                    @foreach($channels as $key => $label)
                        @php $status = $delivery[$key] ?? 'skipped'; @endphp
                        @if($status === 'sent')
                            <li class="text-success"><i class="bi bi-check-circle-fill me-1"></i>Sent by {{ $label }}</li>
                        @elseif($status === 'failed')
                            <li class="text-danger"><i class="bi bi-x-circle-fill me-1"></i>{{ $label }} could not be sent</li>
                        @endif
                    @endforeach
                </ul>

                <p class="mb-0 fw-semibold">Write this down. You'll need it with your phone number to log in.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary w-100" data-bs-dismiss="modal">I've saved my token</button>
            </div>
        </div>
    </div>
</div>
<script src="{{ asset('assets/vendor/bootstrap/js/bootstrap.bundle.min.js') }}"></script>
<script>
    (function () {
        var el = document.getElementById('newTokenModal');
        var modal = new bootstrap.Modal(el);
        modal.show();
        el.addEventListener('hidden.bs.modal', function () {
            var pw = document.getElementById('password');
            if (pw) { pw.focus(); }
        });

        var copy = document.getElementById('newTokenCopy');
        copy.addEventListener('click', function () {
            var text = document.getElementById('newTokenValue').textContent.trim();
            var done = function () { copy.querySelector('span').textContent = 'Copied'; };
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(text).then(done);
            } else {
                var t = document.createElement('textarea');
                t.value = text; document.body.appendChild(t); t.select();
                document.execCommand('copy'); document.body.removeChild(t); done();
            }
        });
    })();
</script>
