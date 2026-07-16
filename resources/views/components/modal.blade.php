@props([
    'id',
    'title' => 'Dialog',
    'size' => null,
    'static' => false,
])

@php
    $dialogClass = 'modal-dialog modal-dialog-centered';
    if ($size) {
        $dialogClass .= ' modal-'.$size;
    }
@endphp

<div
    class="modal fade"
    id="{{ $id }}"
    tabindex="-1"
    aria-labelledby="{{ $id }}Label"
    aria-hidden="true"
    wire:ignore.self
    @if ($static) data-bs-backdrop="static" @endif
>
    <div class="{{ $dialogClass }}">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <h2 class="modal-title fs-5" id="{{ $id }}Label">{{ $title }}</h2>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{ $slot }}
            </div>
            @isset($footer)
                <div class="modal-footer">
                    {{ $footer }}
                </div>
            @endisset
        </div>
    </div>
</div>
