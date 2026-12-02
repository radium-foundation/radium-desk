@props([
    'title',
    'cardKey',
    'expanded' => true,
    'section' => null,
])

@php
    $panelId = 'c360-v2-card-'.$cardKey;
    $isExpanded = (bool) $expanded;
@endphp

<section {{ $attributes->merge(['class' => 'c360-v2-card']) }}
         data-c360-v2-card="{{ $cardKey }}"
         @if($section) data-customer-360-section="{{ $section }}" @endif>
    <div class="c360-v2-card-head">
        <h3 class="c360-v2-card-title" id="{{ $panelId }}-title">{{ $title }}</h3>
        <button type="button"
                class="c360-v2-card-toggle"
                data-c360-v2-card-toggle
                aria-expanded="{{ $isExpanded ? 'true' : 'false' }}"
                aria-controls="{{ $panelId }}"
                aria-label="{{ $isExpanded ? 'Collapse' : 'Expand' }} {{ $title }}">
            <i class="bi bi-chevron-down" aria-hidden="true"></i>
        </button>
    </div>
    <div class="c360-v2-card-panel"
         id="{{ $panelId }}"
         data-c360-v2-card-panel
         @unless($isExpanded) hidden @endunless>
        {{ $slot }}
    </div>
</section>
