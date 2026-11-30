@props([
    'value',
    'display' => null,
])

@php
    $shown = filled($display) ? $display : $value;
    $fullTitle = trim((string) $value);
@endphp

<button type="button"
        {{ $attributes->class(['copyable-identifier']) }}
        data-copyable-identifier="serial"
        data-copy-value="{{ $value }}"
        data-copy-toast="Serial number copied"
        title="{{ $fullTitle !== '' && $fullTitle !== $shown ? $fullTitle.' · Click to copy serial number' : 'Click to copy serial number' }}"
        aria-label="Serial {{ $fullTitle !== '' ? $fullTitle : $shown }}. Click to copy serial number">
    {{ $shown }}
</button>
