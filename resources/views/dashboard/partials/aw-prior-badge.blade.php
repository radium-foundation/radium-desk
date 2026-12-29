@php
    $awPriorRef = trim((string) ($awPriorRef ?? $order?->transaction_id ?? ''));
    $awPriorLabel = $awPriorRef !== '' ? 'Prior: '.$awPriorRef : '';
@endphp
@if($awPriorRef !== '')
    <span class="high-priority-dot dashboard-aw-prior-badge"
          data-aw-prior-badge
          title="{{ $awPriorLabel }}"
          aria-label="{{ $awPriorLabel }}"
          role="img">
        <span class="visually-hidden">{{ $awPriorLabel }}</span>
    </span>
@endif