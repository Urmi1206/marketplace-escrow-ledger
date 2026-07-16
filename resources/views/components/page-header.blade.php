@props([
    'title',
    'subtitle' => null,
    'breadcrumb' => null,
])

<div {{ $attributes->merge(['class' => 'd-flex flex-column flex-md-row align-items-md-start justify-content-between gap-3 mb-4']) }}>
    <div class="min-w-0">
        @if ($breadcrumb)
            <nav aria-label="Breadcrumb" class="mb-2">
                <ol class="breadcrumb mb-0 small">
                    {{ $breadcrumb }}
                </ol>
            </nav>
        @endif
        <h1 class="page-title">{{ $title }}</h1>
        @if ($subtitle)
            <p class="page-subtitle mb-0">{{ $subtitle }}</p>
        @endif
    </div>
    @isset($actions)
        <div class="d-flex flex-wrap gap-2 flex-shrink-0">{{ $actions }}</div>
    @endisset
</div>
