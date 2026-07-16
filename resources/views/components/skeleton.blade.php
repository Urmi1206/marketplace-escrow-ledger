@props([
    'lines' => 3,
    'class' => '',
])

@php
    $count = max(1, (int) $lines);
@endphp

<div {{ $attributes->merge(['class' => 'placeholder-glow '.$class]) }} aria-hidden="true">
    @for ($i = 0; $i < $count; $i++)
        <span class="app-skeleton {{ $i === 0 ? 'app-skeleton--lg col-8 mb-2' : 'col-'.(10 - ($i % 3)).' mb-2' }} d-block"></span>
    @endfor
</div>
