@props([
    'count' => 4,
])

@php
    $n = max(1, min((int) $count, 12));
@endphp

<div {{ $attributes->merge(['class' => 'row g-3']) }} aria-hidden="true">
    @foreach (range(1, $n) as $i)
        <div class="col-12 col-sm-6 col-xl">
            <div class="app-card app-stat-card h-100 p-3">
                <div class="d-flex justify-content-between gap-3">
                    <div class="flex-grow-1">
                        <span class="app-skeleton col-6 d-block mb-2"></span>
                        <span class="app-skeleton app-skeleton--lg col-8 d-block"></span>
                        <span class="app-skeleton col-5 d-block mt-2"></span>
                    </div>
                    <span class="app-skeleton app-skeleton--circle"></span>
                </div>
            </div>
        </div>
    @endforeach
</div>
