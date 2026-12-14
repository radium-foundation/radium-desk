@php
    /** @var \App\Services\HardwareFulfilment\Data\HardwareShipmentOperationalVisibility $shipmentVisibility */
@endphp
@if($shipmentVisibility->showPanel())
    <div class="hf-show-ops" id="hardware-shipment-operations">
        <p class="hf-show-kicker">Shipment operations</p>
        <div class="d-flex flex-wrap align-items-center gap-2 mb-2">
            <span @class([
                'hf-badge',
                'hf-badge--ready' => ! $shipmentVisibility->blocked && ! $shipmentVisibility->partialSuccess,
                'hf-badge--pending' => $shipmentVisibility->partialSuccess && ! $shipmentVisibility->blocked,
                'hf-badge--danger' => $shipmentVisibility->blocked,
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

        <dl class="hf-show-kv">
            <div>
                <dt>Shiprocket merchant ref</dt>
                <dd>
                    {{ $shipmentVisibility->shiprocketMerchantReference }}
                    @if($shipmentVisibility->merchantReferenceIsLegacyHw && $shipmentVisibility->canonicalMerchantReference)
                        <span class="text-muted small">(legacy HW- prefix; new orders use {{ $shipmentVisibility->canonicalMerchantReference }})</span>
                    @endif
                </dd>
            </div>
            <div>
                <dt>Shiprocket shipment id</dt>
                <dd>
                    <span class="hf-id">{{ $shipmentVisibility->externalShipmentId ?? '—' }}</span>
                    @include('inventory.hardware-fulfilments.fragments.copy-button', [
                        'value' => $shipmentVisibility->externalShipmentId,
                        'label' => 'Shiprocket shipment ID',
                    ])
                </dd>
            </div>
            <div>
                <dt>Shiprocket order id</dt>
                <dd>
                    <span class="hf-id">{{ $shipmentVisibility->externalOrderId ?? '—' }}</span>
                    @include('inventory.hardware-fulfilments.fragments.copy-button', [
                        'value' => $shipmentVisibility->externalOrderId,
                        'label' => 'Shiprocket order ID',
                    ])
                </dd>
            </div>
            @if($shipmentVisibility->sanitizedProviderRejection)
                <div class="hf-kv-wide">
                    <dt>Provider rejection</dt>
                    <dd>{{ $shipmentVisibility->sanitizedProviderRejection }}</dd>
                </div>
            @endif
            <div>
                <dt>Last Shiprocket API (audit)</dt>
                <dd>{{ $shipmentVisibility->lastProviderApiAt }}</dd>
            </div>
            <div>
                <dt>Label</dt>
                <dd>{{ $shipmentVisibility->labelAvailability }}</dd>
            </div>
            <div>
                <dt>Desk pickup evidence</dt>
                <dd>{{ $shipmentVisibility->deskPickupEvidence }}</dd>
            </div>
        </dl>
        @if($shipmentVisibility->pickupEvidenceNote !== '')
            <p class="small text-muted mt-2 mb-0">{{ $shipmentVisibility->pickupEvidenceNote }}</p>
        @endif
    </div>
@endif
