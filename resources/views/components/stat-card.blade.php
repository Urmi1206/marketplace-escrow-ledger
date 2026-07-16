@props([
    'label',
    'value' => '—',
    'icon' => 'bi-graph-up',
    'hint' => null,
    'variant' => 'primary',
])

<div {{ $attributes->merge(['class' => 'app-card app-stat-card h-100 p-3']) }}>
    <div class="d-flex align-items-start justify-content-between gap-3">
        <div class="min-w-0">
            <div class="text-muted-app small mb-1">{{ $label }}</div>
            <div class="app-stat-value">{{ $value }}</div>
            @if ($hint)
                <div class="small text-muted-app mt-1">{{ $hint }}</div>
            @endif
        </div>
        <span class="stat-icon text-{{ $variant }}" aria-hidden="true">
            <i class="bi {{ $icon }}"></i>
        </span>
    </div>
</div>
