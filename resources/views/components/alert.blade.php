@props([
    'type' => 'info',
    'title' => null,
    'message' => null,
    'dismissible' => true,
])

@php
    $role = in_array($type, ['danger', 'warning'], true) ? 'alert' : 'status';
@endphp

<div
    {{ $attributes->merge([
        'class' => 'alert alert-'.$type.($dismissible ? ' alert-dismissible fade show' : ''),
        'role' => $role,
    ]) }}
    @if ($role === 'alert') aria-live="assertive" @else aria-live="polite" @endif
>
    @if ($title)
        <div class="fw-semibold mb-1">{{ $title }}</div>
    @endif

    @if ($message)
        <div>{{ $message }}</div>
    @endif

    {{ $slot }}

    @if ($dismissible)
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Dismiss alert"></button>
    @endif
</div>
