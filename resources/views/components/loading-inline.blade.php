@props([
    'target' => null,
    'message' => 'Updating…',
])

<div
    @if ($target) wire:loading.flex wire:target="{{ $target }}" @else wire:loading.flex @endif
    class="app-loading-inline mb-3"
    style="display: none;"
    role="status"
    aria-live="polite"
>
    <span class="spinner-border spinner-border-sm" aria-hidden="true"></span>
    <span>{{ $message }}</span>
</div>
