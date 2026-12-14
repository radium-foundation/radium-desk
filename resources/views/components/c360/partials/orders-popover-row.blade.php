<span class="c360-orders-popover-id">
    {{ $orderCode }}
    @if($isCurrentOrder)
        <span class="c360-orders-popover-current">Current</span>
    @endif
</span>
<span class="c360-orders-popover-meta">
    {{ $productLabel }}
    @if(filled($caseRef))
        <span class="c360-orders-popover-case">· #{{ $caseRef }}</span>
    @endif
    @if($orderDateLabel !== '')
        <span class="c360-orders-popover-date">· {{ $orderDateLabel }}</span>
    @endif
</span>
@if($showNoCase)
    <span class="c360-orders-popover-status c360-orders-popover-status--muted">No case</span>
@elseif($statusLabel !== '')
    <span class="c360-orders-popover-status">{{ $statusLabel }}</span>
@endif
