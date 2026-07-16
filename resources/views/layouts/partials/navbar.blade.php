<header class="app-navbar d-flex align-items-center px-3 px-lg-4 sticky-top">
    <button
        id="sidebarToggle"
        type="button"
        class="btn btn-outline-secondary btn-sm d-lg-none me-2"
        onclick="toggleAppSidebar()"
        aria-label="Open navigation menu"
        aria-controls="appSidebar"
        aria-expanded="false"
    >
        <i class="bi bi-list" aria-hidden="true"></i>
    </button>

    <a href="{{ route('dashboard') }}" class="navbar-brand fw-semibold text-decoration-none d-none d-sm-inline">
        PayLedger
    </a>

    <div class="ms-auto d-flex align-items-center gap-2">
        <button
            type="button"
            class="btn btn-outline-secondary btn-sm"
            onclick="PayLedgerTheme.toggle()"
            aria-label="Toggle color theme"
            title="Toggle theme"
        >
            <i data-theme-toggle-icon class="bi bi-moon-stars" aria-hidden="true"></i>
            <span class="d-none d-md-inline" data-theme-toggle-label>Dark</span>
        </button>

        <div class="dropdown">
            <button
                class="btn btn-light btn-sm dropdown-toggle"
                type="button"
                data-bs-toggle="dropdown"
                aria-expanded="false"
                aria-label="Notifications"
            >
                <i class="bi bi-bell" aria-hidden="true"></i>
                <span class="d-none d-md-inline">Notifications</span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <li><h6 class="dropdown-header">Notifications</h6></li>
                <li><span class="dropdown-item-text text-muted small">No new notifications</span></li>
            </ul>
        </div>

        <div class="dropdown">
            <button
                class="btn btn-outline-primary btn-sm dropdown-toggle"
                type="button"
                data-bs-toggle="dropdown"
                aria-expanded="false"
                aria-label="Account menu"
            >
                <i class="bi bi-person-circle me-1" aria-hidden="true"></i>
                <span class="text-truncate" style="max-width: 9rem;">{{ auth()->user()?->name ?? 'Account' }}</span>
            </button>
            <ul class="dropdown-menu dropdown-menu-end shadow-sm">
                <li>
                    <a class="dropdown-item" href="{{ route('profile') }}">
                        <i class="bi bi-person me-2" aria-hidden="true"></i>Profile
                    </a>
                </li>
                <li><hr class="dropdown-divider"></li>
                <li>
                    <form method="POST" action="{{ route('logout') }}">
                        @csrf
                        <button type="submit" class="dropdown-item">
                            <i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>Logout
                        </button>
                    </form>
                </li>
            </ul>
        </div>
    </div>
</header>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        if (window.PayLedgerTheme) {
            PayLedgerTheme.set(PayLedgerTheme.get());
        }
    });
</script>
