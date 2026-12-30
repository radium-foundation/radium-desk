@php
    $awPriorRef = trim((string) ($awPriorRef ?? $order?->transaction_id ?? ''));
    $combinedLabel = $awPriorRef !== ''
        ? 'High Priority · Prior: '.$awPriorRef
        : 'High Priority';
@endphp
@if($awPriorRef !== '')
    <span @class([
            'high-priority-dot',
            'high-priority-dot--combined',
            'dashboard-aw-prior-badge',
        ])
          data-aw-prior-badge
          data-bs-toggle="tooltip"
          data-bs-title="{{ $combinedLabel }}"
          title="{{ $combinedLabel }}"
          aria-label="{{ $combinedLabel }}"
          role="img">
        <span class="visually-hidden">{{ $combinedLabel }}</span>
    </span>
@endif