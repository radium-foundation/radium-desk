@php
    $badge = $presented['badge'] ?? 'S';
    $badgeTitle = $presented['badge_title'] ?? 'RD Service';
    $badgeTone = $presented['badge_tone'] ?? 'yellow';
    $product = $presented['product'] ?? '—';
    $serial = $presented['serial'] ?? null;
    $amount = $presented['amount'] ?? null;
    $orderDateDisplay = $presented['order_date_display'] ?? null;
    $orderDateIso = $presented['order_date_iso'] ?? ($row['order_date'] ?? '');
@endphp
<span class="c360-other-orders-badge c360-other-orders-badge--{{ $badgeTone }}" title="{{ $badgeTitle }}">{{ $badge }}</span>
<span class="c360-other-orders-order font-monospace">{{ $row['order_id'] ?? '—' }}</span>
<span class="c360-other-orders-sep" aria-hidden="true">·</span>
<span class="c360-other-orders-product">{{ $product }}</span>
@if(filled($serial))
    <span class="c360-other-orders-sep" aria-hidden="true">·</span>
    <span class="c360-other-orders-serial font-monospace">{{ $serial }}</span>
@endif
@if(filled($orderDateDisplay))
    <span class="c360-other-orders-sep" aria-hidden="true">·</span>
    <time class="c360-other-orders-date" datetime="{{ $orderDateIso }}">{{ $orderDateDisplay }}</time>
@endif
@if(filled($amount))
    <span class="c360-other-orders-sep" aria-hidden="true">·</span>
    <span class="c360-other-orders-amount">{{ $amount }}</span>
@endif