@php
    $awPriorRef = trim((string) ($awPriorRef ?? $order?->transaction_id ?? ''));
@endphp
@if($awPriorRef !== '')
    <span class="dashboard-aw-prior-badge"
          data-aw-prior-badge
          title="Previously closed as Already Whitelisted"
          aria-label="Prior: {{ $awPriorRef }}">
        Prior: {{ $awPriorRef }}
    </span>
@endif
