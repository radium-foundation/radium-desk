@php
    /** @var \App\Services\HardwareFulfilment\Data\HardwareShipmentOperationalVisibility $shipmentVisibility */
    $opsCancelled = strcasecmp($shipmentVisibility->lifecycleHeadline, 'Cancelled before pickup') === 0;
@endphp
@if($shipmentVisibility->showPanel())
    <div class="hf-show-ops" id="hardware-shipment-operations">
        <p class="hf-show-kicker">Shipment operations</p>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span @class([
                'hf-badge',
                'hf-badge--danger' => $opsCancelled || $shipmentVisibility->blocked,
                'hf-badge--ready' => ! $opsCancelled && ! $shipmentVisibility->blocked && ! $shipmentVisibility->partialSuccess,
                'hf-badge--pending' => ! $opsCancelled && $shipmentVisibility->partialSuccess && ! $shipmentVisibility->blocked,
            ])>{{ $shipmentVisibility->lifecycleHeadline }}</span>
            @if($shipmentVisibility->blocked)
                <span class="badge text-bg-danger">Blocked</span>
            @elseif($shipmentVisibility->partialSuccess)
                <span class="badge text-bg-warning">Partial</span>
            @endif
        </div>
        <p class="small mb-2">{{ $shipmentVisibility->lifecycleDetail }}</p>
        @if($shipmentVisibility->blockedReason)
            <p class="small text-danger mb-2">{{ $shipmentVisibility->blockedReason }}</p>
        @endif
        @if($shipmentVisibility->partialSuccess && $shipmentVisibility->partialSuccessNote)
            <p class="small text-warning mb-2">{{ $shipmentVisibility->partialSuccessNote }}</p>
        @endif
        @if($shipmentVisibility->pickupEvidenceNote !== '')
            <p class="small text-muted mt-2 mb-0">{{ $shipmentVisibility->pickupEvidenceNote }}</p>
        @endif
    </div>
@endif
