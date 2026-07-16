<script
    src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"
    integrity="sha384-YvpcrYf0tY3lHB60NNkmXc5s9fDVZLESaAA55NDzOxhy9GkcIdslK1eN7N6jIeHz"
    crossorigin="anonymous"
></script>
<script>
    window.PayLedgerTheme = {
        get: function () {
            return document.documentElement.getAttribute('data-bs-theme') || 'light';
        },
        set: function (theme) {
            var next = theme === 'dark' ? 'dark' : 'light';
            document.documentElement.setAttribute('data-bs-theme', next);
            try { localStorage.setItem('payledger-theme', next); } catch (e) {}
            document.querySelectorAll('[data-theme-toggle-label]').forEach(function (el) {
                el.textContent = next === 'dark' ? 'Light' : 'Dark';
            });
            document.querySelectorAll('[data-theme-toggle-icon]').forEach(function (el) {
                el.className = next === 'dark' ? 'bi bi-sun' : 'bi bi-moon-stars';
            });
        },
        toggle: function () {
            this.set(this.get() === 'dark' ? 'light' : 'dark');
        }
    };
</script>
