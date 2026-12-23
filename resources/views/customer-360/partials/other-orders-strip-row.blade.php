<span class="c360-other-orders-badge" title="{{ $badgeTitle }}">{{ $badge }}</span>
<span class="c360-other-orders-order font-monospace">{{ $row['order_id'] ?? '—' }}</span>
<span class="c360-other-orders-sep" aria-hidden="true">·</span>
<span class="c360-other-orders-product">{{ $product }}</span>
@if(filled($serial))
    <span class="c360-other-orders-sep" aria-hidden="true">·</span>
    <span class="c360-other-orders-serial font-monospace">{{ $serial }}</span>
@endif
<span class="c360-other-orders-sep" aria-hidden="true">·</span>
<time class="c360-other-orders-date" datetime="{{ $row['order_date'] ?? '' }}">
    {{ $orderDateForDisplay !== null ? \App\Support\AppDateFormatter::date($orderDateForDisplay) : '—' }}
</time>
@if(filled($amount))
    <span class="c360-other-orders-sep" aria-hidden="true">·</span>
    <span class="c360-other-orders-amount">{{ $amount }}</span>
@endif
<span class="c360-other-orders-sep" aria-hidden="true">·</span>
<span class="c360-other-orders-status">{{ $status }}</span>