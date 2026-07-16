@props([
    'title' => null,
    'subtitle' => null,
    'footer' => null,
    'bodyClass' => '',
])

<section {{ $attributes->merge(['class' => 'app-card mb-3']) }}>
    @if ($title || isset($actions))
        <header class="d-flex align-items-start justify-content-between gap-3 px-3 px-md-4 pt-3 pb-2 border-bottom">
            <div class="min-w-0">
                @if ($title)
                    <h2 class="section-title">{{ $title }}</h2>
                @endif
                @if ($subtitle)
                    <p class="small page-subtitle mb-0 mt-1">{{ $subtitle }}</p>
                @endif
            </div>
            @isset($actions)
                <div class="d-flex align-items-center gap-2 flex-shrink-0">{{ $actions }}</div>
            @endisset
        </header>
    @endif

    <div class="px-3 px-md-4 py-3 {{ $bodyClass }}">
        {{ $slot }}
    </div>

    @if ($footer)
        <footer class="px-3 px-md-4 py-3 border-top app-card-footer-muted rounded-bottom-3">
            {{ $footer }}
        </footer>
    @endif
</section>
