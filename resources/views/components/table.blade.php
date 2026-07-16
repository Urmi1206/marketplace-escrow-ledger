@props([
    'hover' => false,
    'caption' => null,
])

<div class="table-responsive">
    <table {{ $attributes->merge(['class' => 'table app-table align-middle mb-0'.($hover ? ' table-hover' : '')]) }}>
        @if ($caption)
            <caption class="visually-hidden">{{ $caption }}</caption>
        @endif
        @isset($head)
            <thead>{{ $head }}</thead>
        @endisset
        <tbody>
            {{ $slot }}
        </tbody>
    </table>
</div>
