@php
    $menu = [
        ['label' => 'Dashboard', 'route' => 'dashboard', 'icon' => 'bi-speedometer2', 'section' => null],
        ['label' => 'Wallet', 'route' => 'wallet', 'icon' => 'bi-wallet2', 'section' => 'Finance'],
        ['label' => 'Statements', 'route' => 'statements', 'icon' => 'bi-receipt', 'section' => null],
        ['label' => 'Payments', 'route' => 'payments.index', 'icon' => 'bi-credit-card-2-front', 'section' => 'Payments'],
        ['label' => 'Authorize Payment', 'route' => 'payments.authorize', 'icon' => 'bi-shield-lock', 'section' => null],
        ['label' => 'Captured Payments', 'route' => 'payments.captured', 'icon' => 'bi-box-seam', 'section' => null],
        ['label' => 'Released Payments', 'route' => 'payments.released', 'icon' => 'bi-box-arrow-up-right', 'section' => null],
        ['label' => 'Refunds', 'route' => 'payments.refunds', 'icon' => 'bi-arrow-counterclockwise', 'section' => null],
        ['label' => 'Profile', 'route' => 'profile', 'icon' => 'bi-person-circle', 'section' => 'Account'],
    ];
@endphp

<aside
    id="appSidebar"
    class="app-sidebar d-flex flex-column p-3"
    aria-label="Primary"
>
    <div class="d-flex align-items-center gap-2 mb-4 px-2">
        <span
            class="bg-primary text-white rounded-3 d-inline-flex align-items-center justify-content-center"
            style="width:2.25rem;height:2.25rem;"
            aria-hidden="true"
        >
            <i class="bi bi-currency-exchange"></i>
        </span>
        <div>
            <div class="fw-semibold text-white">PayLedger</div>
            <div class="small" style="color: var(--app-sidebar-muted);">Financial wallet</div>
        </div>
    </div>

    <nav class="nav flex-column flex-grow-1" aria-label="Main">
        @foreach ($menu as $item)
            @php
                $active = request()->routeIs($item['route']) || request()->routeIs($item['route'].'.*');
            @endphp
            @if ($item['section'])
                <div class="nav-section" aria-hidden="true">{{ $item['section'] }}</div>
            @endif
            <a
                href="{{ route($item['route']) }}"
                class="nav-link {{ $active ? 'active' : '' }}"
                @if ($active) aria-current="page" @endif
            >
                <i class="bi {{ $item['icon'] }}" aria-hidden="true"></i>
                <span>{{ $item['label'] }}</span>
            </a>
        @endforeach

        <form method="POST" action="{{ route('logout') }}" class="mt-auto pt-3">
            @csrf
            <button type="submit" class="nav-link border-0 bg-transparent w-100 text-start">
                <i class="bi bi-box-arrow-right" aria-hidden="true"></i>
                <span>Logout</span>
            </button>
        </form>
    </nav>
</aside>
