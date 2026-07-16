@props([
    'variant' => 'primary',
    'pill' => true,
])

<span {{ $attributes->merge(['class' => 'badge text-bg-'.$variant.($pill ? ' rounded-pill' : '')]) }}>
    {{ $slot }}
</span>
