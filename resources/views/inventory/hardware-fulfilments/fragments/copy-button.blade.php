@php
    $copyValue = trim((string) ($value ?? ''));
    $copyLabel = trim((string) ($label ?? 'value'));
@endphp
@if($copyValue !== '' && $copyValue !== '—' && ! str_starts_with($copyValue, 'Not '))
    <button type="button"
            class="hf-copy"
            data-hw-copy="{{ $copyValue }}"
            aria-label="Copy {{ $copyLabel }}">
        <span class="hf-copy-icon" aria-hidden="true">Copy</span>
    </button>
@endif
