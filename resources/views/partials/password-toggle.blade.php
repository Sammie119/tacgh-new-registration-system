{{-- Eye button beside a password field: show / hide what was typed. Buttons: .password-toggle[data-target="<input id>"] --}}
<script>
    document.querySelectorAll('.password-toggle').forEach(function (button) {
        var input = document.getElementById(button.dataset.target);
        if (!input) { return; }
        var icon = button.querySelector('i');

        function set(visible) {
            input.type = visible ? 'text' : 'password';
            icon.className = visible ? 'bi bi-eye-slash' : 'bi bi-eye';
            button.setAttribute('aria-label', visible ? 'Hide password' : 'Show password');
            button.setAttribute('aria-pressed', visible ? 'true' : 'false');
        }

        button.addEventListener('click', function () {
            set(input.type === 'password');
            input.focus();
        });
        // Never let the browser save it as plain text.
        if (input.form) {
            input.form.addEventListener('submit', function () { set(false); });
        }
    });
</script>
