@php
    $iconSize = (int) ($size ?? 16);
@endphp
<svg class="inbox-translate-bidir-icon{{ filled($class ?? null) ? ' '.$class : '' }}"
     xmlns="http://www.w3.org/2000/svg"
     width="{{ $iconSize }}"
     height="{{ $iconSize }}"
     viewBox="0 0 16 16"
     fill="none"
     aria-hidden="true">
    <text x="9.5" y="6.2" font-size="4.6" fill="currentColor" font-family="system-ui, -apple-system, sans-serif" font-weight="600">A</text>
    <text x="1.4" y="14.2" font-size="4.8" fill="currentColor" font-family="system-ui, -apple-system, sans-serif">文</text>
    <path d="M3.2 10.2C4.8 6.2 7.8 4.2 11.2 5.4" stroke="currentColor" stroke-width="1.15" stroke-linecap="round"/>
    <path d="M10.4 4.4L11.4 5.6L10.1 6.4" stroke="currentColor" stroke-width="1.05" stroke-linecap="round" stroke-linejoin="round"/>
    <path d="M12.6 7.4C11.2 11.4 8.2 13.4 4.8 12.1" stroke="currentColor" stroke-width="1.15" stroke-linecap="round"/>
    <path d="M5.6 13.2L4.6 12L5.9 11.2" stroke="currentColor" stroke-width="1.05" stroke-linecap="round" stroke-linejoin="round"/>
</svg>