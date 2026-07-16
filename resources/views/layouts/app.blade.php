<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? config('app.name', 'PayLedger') }}</title>
    @include('layouts.partials.styles')
    @livewireStyles
</head>
<body class="app-body">
    <a class="skip-link visually-hidden-focusable" href="#main-content">Skip to main content</a>

    <div
        wire:loading.class="d-block"
        class="livewire-loading d-none"
        role="progressbar"
        aria-hidden="true"
        aria-label="Loading"
    ></div>

    <div class="app-shell d-flex">
        @include('layouts.partials.sidebar')

        <div class="app-main d-flex flex-column min-vh-100">
            @include('layouts.partials.navbar')

            <main id="main-content" class="app-content flex-grow-1" tabindex="-1">
                <div aria-live="polite" aria-atomic="true">
                    @include('layouts.partials.flash')
                </div>

                {{ $slot }}
            </main>

            @include('layouts.partials.footer')
        </div>
    </div>

    <div
        id="sidebarBackdrop"
        class="app-sidebar-backdrop d-none d-lg-none"
        onclick="document.getElementById('appSidebar').classList.remove('show'); this.classList.add('d-none'); document.getElementById('sidebarToggle')?.setAttribute('aria-expanded', 'false');"
        aria-hidden="true"
    ></div>

    @include('layouts.partials.scripts')
    @livewireScripts
    <script>
        function toggleAppSidebar() {
            const sidebar = document.getElementById('appSidebar');
            const backdrop = document.getElementById('sidebarBackdrop');
            const toggle = document.getElementById('sidebarToggle');
            const open = !sidebar.classList.contains('show');
            sidebar.classList.toggle('show', open);
            backdrop.classList.toggle('d-none', !open);
            if (toggle) {
                toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
            }
        }

        document.addEventListener('livewire:init', () => {
            const clearOrphanedModalBackdrops = () => {
                if (document.querySelector('.modal.show')) {
                    return;
                }

                document.querySelectorAll('.modal-backdrop').forEach((el) => el.remove());
                document.body.classList.remove('modal-open');
                document.body.style.removeProperty('overflow');
                document.body.style.removeProperty('padding-right');
            };

            Livewire.hook('morphed', () => {
                clearOrphanedModalBackdrops();
            });
        });
    </script>
</body>
</html>
