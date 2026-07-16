@props([
    'name',
])

@error($name)
    <div
        id="{{ $attributes->get('id') ?? 'error-'.$name }}"
        class="field-error"
        role="alert"
    >
        {{ $message }}
    </div>
@enderror
