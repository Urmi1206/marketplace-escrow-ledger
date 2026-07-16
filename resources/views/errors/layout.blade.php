<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name', 'PayLedger') }}</title>
    @include('layouts.partials.styles')
</head>
<body class="error-shell">
    <div class="error-panel" role="alert">
        <div class="error-code">@yield('code')</div>
        <h1 class="error-title">@yield('heading')</h1>
        <p class="error-message">@yield('message')</p>
        <div class="d-flex flex-wrap justify-content-center gap-2">
            @yield('actions')
            <a href="{{ url('/') }}" class="btn btn-primary">
                <i class="bi bi-house me-1" aria-hidden="true"></i> Home
            </a>
            <button type="button" class="btn btn-outline-secondary" onclick="history.back()">
                Go back
            </button>
        </div>
    </div>
    @include('layouts.partials.scripts')
    <script>
        document.addEventListener('DOMContentLoaded', function () {
            if (window.PayLedgerTheme) {
                PayLedgerTheme.set(PayLedgerTheme.get());
            }
        });
    </script>
</body>
</html>
