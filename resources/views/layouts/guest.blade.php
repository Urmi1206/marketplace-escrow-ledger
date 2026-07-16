<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $title ?? 'Sign in' }} · {{ config('app.name', 'PayLedger') }}</title>
    @include('layouts.partials.styles')
    @livewireStyles
</head>
<body class="auth-shell">
    <a class="skip-link visually-hidden-focusable" href="#auth-content">Skip to sign in</a>

    <div
        wire:loading.class="d-block"
        class="livewire-loading d-none"
        role="progressbar"
        aria-hidden="true"
        aria-label="Loading"
    ></div>

    <main id="auth-content" class="container py-4 py-md-5" tabindex="-1">
        <div class="row justify-content-center">
            <div class="col-sm-10 col-md-7 col-lg-5">
                <div class="text-end mb-3">
                    <button
                        type="button"
                        class="btn btn-sm btn-outline-secondary"
                        onclick="PayLedgerTheme.toggle()"
                        aria-label="Toggle color theme"
                    >
                        <i data-theme-toggle-icon class="bi bi-moon-stars" aria-hidden="true"></i>
                        <span data-theme-toggle-label>Dark</span>
                    </button>
                </div>
                <div aria-live="polite" aria-atomic="true">
                    @include('layouts.partials.flash')
                </div>
                {{ $slot }}
            </div>
        </div>
    </main>

    @include('layouts.partials.scripts')
    @livewireScripts
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            PayLedgerTheme.set(PayLedgerTheme.get());
        });
    </script>
</body>
</html>
