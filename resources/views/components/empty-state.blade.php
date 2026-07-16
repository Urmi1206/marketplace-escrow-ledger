@props([
    'icon' => 'bi-inbox',
    'title' => 'Nothing here yet',
    'message' => null,
])

<div {{ $attributes->merge(['class' => 'app-empty']) }} role="status">
    <div class="app-empty-icon" aria-hidden="true">
        <i class="bi {{ $icon }}"></i>
    </div>
    <div class="app-empty-title">{{ $title }}</div>
    @if ($message)
        <p class="mb-0 small">{{ $message }}</p>
    @endif
    @isset($actions)
        <div class="mt-3 d-flex flex-wrap justify-content-center gap-2">
            {{ $actions }}
        </div>
    @endisset
    {{ $slot }}
</div>
