@extends('layouts.app')

@push('styles')
    <style>
        @media (min-width: 992px) {
            .hf-show-kv.hf-show-kv--stacked {
                grid-template-columns: 1fr;
            }
        }
    </style>
@endpush

@section('title', $canAllocate ? 'Allocate hardware serial' : 'Hardware fulfilment')

@php
    $order = $fulfilment->commerceOrder;
    $serialRequirements = collect($requirements)->filter(fn (array $line): bool => (bool) ($line['requires_serial'] ?? false));
    $requiredQty = (int) $serialRequirements->sum('qty');
    $allocatedQty = (int) $serialRequirements->sum('allocated_qty');
    $remainingQty = max(0, $requiredQty - $allocatedQty);
    $serialsComplete = $requiredQty > 0 && $remainingQty === 0;
    if ($serialsComplete) {
        $qtyLabel = $requiredQty === 1 ? 'Serial allocated' : 'Serials allocated';
    } elseif ($remainingQty === $requiredQty) {
        $qtyLabel = $requiredQty === 1 ? '1 serial required' : $requiredQty.' serials required';
    } else {
        $qtyLabel = $remainingQty === 1 ? '1 serial still needed' : $remainingQty.' serials still needed';
    }
    $stateValue = $fulfilment->state?->value ?? 'unknown';
    $stateLabel = strtoupper(str_replace('_', ' ', $stateValue));
    $cancelledPreShipment = $fulfilment->state === \App\Enums\HardwareFulfilmentState::CancelledPreShipment;
    if ($cancelledPreShipment) {
        $stateLabel = 'CANCELLED PRE SHIPMENT';
    }
    $allocatedBranchModel = $derivedBranch ?? $allocated->first()?->inventorySerial?->branch;
    $allocatedBranch = $allocatedBranchModel?->codeLabel();
    $canViewInvoice = $canViewInvoice ?? false;
    $invoiceShowUrl = $invoiceShowUrl ?? null;
    $invoicePdfUrl = $invoicePdfUrl ?? null;
    $activeAnchor = isset($opsRow) ? ($opsRow->nextAnchor ?? null) : null;
    $opsPanel = isset($shipmentVisibility) && ! $shipment->isExternalShipping && $shipmentVisibility->showPanel();
    $auditRows = isset($shipmentVisibility) ? $shipmentVisibility->apiAuditRows : [];
    $auditCount = count($auditRows);
    $operatorStatus = isset($opsRow) ? $opsRow->operatorStatus() : $stateLabel;
    if ($cancelledPreShipment) {
        $operatorStatus = 'Cancelled before pickup';
    }
    $statusBlob = strtolower(trim($operatorStatus.' '.$stateLabel.' '.($shipment->providerTrackNormalized ?? '').' '.($shipment->providerTrackStatus ?? '').' '.($shipment->status ?? '')));
    if ($cancelledPreShipment || preg_match('/ndr|fail|reject|undeliver|blocked|pickup error/', $statusBlob) === 1) {
        $badgeTone = 'danger';
    } elseif (in_array($stateValue, ['shipped', 'synced'], true) || preg_match('/delivered|\bcompleted\b|\bclosed\b/', $statusBlob) === 1) {
        $badgeTone = 'neutral';
    } elseif ($stateValue === 'awb_assigned' || $shipment->readyForPickup || preg_match('/ready for (pickup|dispatch)|awb assigned/', $statusBlob) === 1) {
        $badgeTone = 'ready';
    } else {
        $badgeTone = 'pending';
    }
    $supportCaseUrl = $fulfilment->support_order_id
        ? route('orders.show', $fulfilment->support_order_id)
        : null;
    $firstLine = $requirements[0] ?? null;
    $metricSerials = $firstLine
        ? \App\Support\HardwareFulfilment\HardwareAllocatedSerialDisplay::normalize($firstLine['allocated_serials'] ?? [])
        : [];
    $metricSerialDisplay = $firstLine
        ? \App\Support\HardwareFulfilment\HardwareAllocatedSerialDisplay::compact($metricSerials, (int) ($firstLine['qty'] ?? 0))
        : null;
    $metricSerialCopy = \App\Support\HardwareFulfilment\HardwareAllocatedSerialDisplay::copyValue($metricSerials);
    $carrierInDispatch = ! ($shipment->isExternalShipping && ! $shipment->canRecordExternalShipment);
    $trackStatus = null;
    $trackNormalized = null;
    $trackRefresh = null;
    $trackFreshness = null;
    $trackMovement = null;
    $trackCode = null;
    if ($opsPanel) {
        $trackStatus = $shipmentVisibility->shiprocketTrackStatus;
        $trackNormalized = $shipmentVisibility->shiprocketTrackNormalized;
        $trackRefresh = $shipmentVisibility->lastProviderTrackAt;
        $trackFreshness = $shipmentVisibility->trackFreshness;
        $trackMovement = $shipmentVisibility->courierMovementLabel;
        $trackCode = $shipmentVisibility->providerStatusCode;
    } elseif (filled($shipment->providerTrackStatus)) {
        $trackStatus = $shipment->providerTrackStatus;
        $trackNormalized = filled($shipment->providerTrackNormalized) ? $shipment->providerTrackNormalized : null;
    }
    $trackEvents = collect($boundShipment?->events ?? [])
        ->filter(fn ($event): bool => ($event->source ?? null) !== 'shiprocket_api')
        ->sortByDesc(fn ($event) => $event->id ?? 0)
        ->values();
    $trackTone = 'neutral';
    $trackBlob = strtolower((string) $trackStatus.' '.(string) $trackNormalized);
    if (preg_match('/ndr|fail|undeliver|reject|error/', $trackBlob) === 1) {
        $trackTone = 'danger';
    } elseif (preg_match('/deliver|transit|picked|ready/', $trackBlob) === 1) {
        $trackTone = 'ready';
    } elseif ($trackStatus) {
        $trackTone = 'pending';
    }
    $trackHeadline = $trackNormalized ?: $trackStatus;
    if ($cancelledPreShipment) {
        $trackStatus = 'Cancelled before pickup';
        $trackNormalized = 'Cancelled before pickup';
        $trackHeadline = 'Cancelled before pickup';
        $trackTone = 'danger';
    }
    $trackLastScanDiffers = false;
    if (filled($shipment->lastScanActivity ?? null) && filled($trackHeadline)) {
        $scanBlob = strtolower(trim((string) $shipment->lastScanActivity));
        $headlineBlob = strtolower(trim((string) $trackHeadline));
        $statusBlob = strtolower(trim((string) $trackStatus));
        $trackLastScanDiffers = $scanBlob !== $headlineBlob && $scanBlob !== $statusBlob;
    }
    $courierSectionVisible = ! $shipment->isExternalShipping && (
        $shipment->recommendationNote !== ''
        || $shipment->canFetchCourierOptions
        || $shipment->canSelectCourier
    );
    $showStepQuickActions = ! $cancelledPreShipment && isset($opsRow) && (
        $shipment->labelUrl
        || $shipment->manifestUrl
        || $shipment->canMarkReadyForPickup
        || ($shipment->canGenerateLabel && ($activeAnchor ?? null) === 'hardware-label')
    );
@endphp

@section('content')
    <div class="hf-show">
        <p class="hf-show-kicker mb-1">Inventory</p>
        <h1 class="h4 mb-1">{{ $canAllocate ? 'Allocate serial' : 'Hardware fulfilment' }}</h1>
        <p class="text-muted small mb-3">{{ $qtyLabel }}. Physical branch and pickup come from the allocated stock serial.</p>

        @include('commerce.partials.workspace-nav', ['active' => 'hardware'])

        <section class="hf-show-card hf-show-banner mb-3" id="hardware-progress">
            <div class="hf-show-identity">
                <div>
                    <div class="hf-show-id">
                        <span class="hf-id">{{ $fulfilment->source_id }}</span>
                        @include('inventory.hardware-fulfilments.fragments.copy-button', [
                            'value' => $fulfilment->source_id,
                            'label' => 'order ID',
                        ])
                    </div>
                    <div class="hf-show-facts">
                        <div class="hf-show-fact">
                            <span>Commerce order</span>
                            <strong>{{ $order?->order_no ?: '—' }}</strong>
                        </div>
                        <div class="hf-show-fact">
                            <span>Fulfilment ID</span>
                            <strong>
                                <span class="hf-id">#{{ $fulfilment->id }}</span>
                                @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                    'value' => $fulfilment->id,
                                    'label' => 'fulfilment ID',
                                ])
                            </strong>
                        </div>
                        <div class="hf-show-fact">
                            <span>Support case</span>
                            <strong>
                                @if($supportCaseUrl)
                                    <a href="{{ $supportCaseUrl }}">#{{ $fulfilment->support_order_id }}</a>
                                @else
                                    {{ $fulfilment->support_order_id ?: '—' }}
                                @endif
                            </strong>
                        </div>
                        <div class="hf-show-fact">
                            <span>Branch</span>
                            <strong>{{ $allocatedBranch ?? 'Derived from selected serial' }}</strong>
                        </div>
                    </div>
                </div>
                <div class="hf-show-badges">
                    <span @class(['hf-badge', 'hf-badge--'.$badgeTone])>{{ $stateLabel }}</span>
                    @if(! $cancelledPreShipment && strcasecmp($operatorStatus, $stateLabel) !== 0)
                        <span @class(['hf-badge', 'hf-badge--'.$badgeTone])>{{ $operatorStatus }}</span>
                    @endif
                </div>
            </div>

            <div class="hf-show-metrics">
                <div class="hf-metric">
                    <div>
                        <span class="hf-metric-label">Product</span>
                        <span class="hf-metric-value">{{ $firstLine['description'] ?? '—' }}</span>
                    </div>
                </div>
                <div class="hf-metric">
                    <div>
                        <span class="hf-metric-label">Serial</span>
                        <span class="hf-metric-value hf-id">{{ ($metricSerialDisplay && $metricSerialDisplay !== '—') ? $metricSerialDisplay : 'Not allocated' }}</span>
                    </div>
                    @include('inventory.hardware-fulfilments.fragments.copy-button', [
                        'value' => $metricSerialCopy,
                        'label' => 'serial number',
                    ])
                </div>
                <div class="hf-metric">
                    <div>
                        <span class="hf-metric-label">Invoice</span>
                        <span class="hf-metric-value hf-id">{{ $shipment->invoice ?: 'Not issued' }}</span>
                    </div>
                    @include('inventory.hardware-fulfilments.fragments.copy-button', [
                        'value' => $shipment->invoice,
                        'label' => 'invoice number',
                    ])
                </div>
                <div class="hf-metric">
                    <div>
                        <span class="hf-metric-label">AWB</span>
                        <span class="hf-metric-value hf-id">{{ $shipment->awb ?: 'Not assigned' }}</span>
                    </div>
                    @include('inventory.hardware-fulfilments.fragments.copy-button', [
                        'value' => $shipment->awb,
                        'label' => 'AWB',
                    ])
                </div>
            </div>

            @if(isset($opsRow, $stepperMilestones, $stepperCurrentIndex))
                <ol class="hf-steps" aria-label="Fulfilment progress">
                    @foreach($stepperMilestones as $index => $step)
                        @php
                            $stepState = $index < $stepperCurrentIndex ? 'is-done' : ($index === $stepperCurrentIndex ? 'is-current' : 'is-upcoming');
                        @endphp
                        <li @class(['hf-steps__item', $stepState])>
                            <span class="hf-steps__dot" aria-hidden="true"></span>
                            <span class="hf-steps__label">{{ $step }}</span>
                        </li>
                    @endforeach
                </ol>
                <div class="hf-show-cta-row d-flex flex-wrap justify-content-between align-items-start gap-3">
                    <div class="flex-grow-1">
                        <p class="hf-show-kicker">Current step</p>
                        @if($cancelledPreShipment)
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span class="hf-badge hf-badge--pending">Cancelled in Shiprocket (Before Pickup)</span>
                            </div>
                            <p class="small text-muted mb-0 mt-2">Shiprocket shipment cancelled and serial returned to branch stock. Proceed to Refund / Radium Money if needed.</p>
                        @else
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <span @class(['hf-badge', 'hf-badge--'.$badgeTone])>{{ $operatorStatus }}</span>
                                @if($opsRow->primaryUrl() && $opsRow->mutatingAction)
                                    <a class="btn btn-primary hf-show-cta" href="{{ $opsRow->primaryUrl() }}">{{ $opsRow->nextAction }}</a>
                                @elseif($opsRow->primaryUrl() && strcasecmp($opsRow->nextAction, 'View') === 0)
                                    <a class="btn btn-outline-primary btn-sm hf-show-cta" href="{{ $opsRow->primaryUrl() }}">Open step</a>
                                @elseif(strcasecmp($opsRow->nextAction, 'View') !== 0)
                                    <span class="fw-semibold">{{ $opsRow->nextAction }}</span>
                                @endif
                            </div>
                            @if($stepperCurrentCaption ?? null)
                                <p class="small text-muted mb-0 mt-2">{{ $stepperCurrentCaption }}</p>
                            @endif
                            @if($opsRow->blocker)
                                <p class="small text-danger mb-0 mt-2">{{ $opsRow->blocker }}</p>
                            @endif
                        @endif
                    </div>
                    @if($showStepQuickActions)
                        <div class="hf-show-actions">
                            @if($shipment->canGenerateLabel && ($activeAnchor ?? null) === 'hardware-label')
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.label.store', $fulfilment) }}" id="hardware-label-form" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-primary btn-sm" id="hardware-label-submit">Generate Shipping Label</button>
                                </form>
                            @endif
                            @if($shipment->labelUrl)
                                <a href="{{ route('inventory.hardware-fulfilments.label.download', $fulfilment) }}" id="hardware-label-download" class="btn btn-sm btn-outline-secondary">Download Label</a>
                            @endif
                            @if($shipment->manifestUrl)
                                <a href="{{ route('inventory.hardware-fulfilments.manifest.view', $fulfilment) }}" id="hardware-manifest-view" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">View Manifest</a>
                                <a href="{{ route('inventory.hardware-fulfilments.manifest.download', $fulfilment) }}" id="hardware-manifest-download" class="btn btn-sm btn-outline-secondary">Download Manifest</a>
                            @endif
                            @if($shipment->canMarkReadyForPickup)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.ready-for-pickup.store', $fulfilment) }}" id="hardware-ready-form" class="d-inline">
                                    @csrf
                                    <button type="submit" class="btn btn-primary btn-sm" id="hardware-ready-submit">Mark Ready for Pickup</button>
                                </form>
                            @endif
                        </div>
                    @endif
                </div>
            @endif
        </section>

        @if(session('status'))
            <div class="alert alert-success py-2">{{ session('status') }}</div>
        @endif

        @if(session('pre_pickup_cancelled'))
            @php
                $ppc = session('pre_pickup_cancelled');
            @endphp
            <div class="alert alert-success py-2">
                {{ $ppc['message'] ?? 'Cancellation completed.' }}
                <span class="d-inline-flex flex-wrap gap-2 ms-1">
                    @if(! empty($ppc['invoice_url']))
                        <a class="btn btn-sm btn-outline-success" href="{{ $ppc['invoice_url'] }}">GST Invoice</a>
                    @endif
                    @if(! empty($ppc['order_url']))
                        <a class="btn btn-sm btn-outline-success" href="{{ $ppc['order_url'] }}">Refund / Order</a>
                    @endif
                </span>
            </div>
        @endif

        @if($errors->any())
            <div class="alert alert-danger py-2" role="alert">{{ $errors->first() }}</div>
        @endif

        <div class="row g-3">
            <div class="col-lg-8">
                @if(isset($opsRow) && $opsRow->nextAction === 'Ready for Fulfilment')
                    <div class="hf-show-card hf-show-active mb-3" id="hardware-mark-ready">
                        <p class="hf-show-kicker">Active step</p>
                        <p class="text-muted small text-uppercase fw-semibold mb-2">Readiness</p>
                        <p class="small mb-3">This order is ingested. Mark it ready for fulfilment before allocating serials.</p>
                        <form method="POST" action="{{ route('inventory.hardware-fulfilments.ready.store', $fulfilment) }}">
                            @csrf
                            <button type="submit" class="btn btn-primary">Ready for Fulfilment</button>
                        </form>
                    </div>
                @endif

                @if($canReceiveReturn ?? false)
                    @include('inventory.hardware-fulfilments.fragments.receive-return-serial', [
                        'fulfilmentId' => $fulfilment->id,
                        'serials' => $receiveReturnSerials ?? collect(),
                        'compact' => false,
                    ])
                @endif

                @if($canPostRtoActions ?? false)
                    @include('inventory.hardware-fulfilments.fragments.post-rto-actions', [
                        'fulfilmentId' => $fulfilment->id,
                        'serialRequirements' => $postRtoSerialRequirements ?? [],
                    ])
                @endif

                @if($canAllocate)
                    <div class="hf-show-card hf-show-active mb-3">
                        <p class="hf-show-kicker">Active step</p>
                        @if($quantityOnlyAllocate ?? false)
                            <form method="POST" action="{{ route('inventory.hardware-fulfilments.serials.store', $fulfilment) }}" id="hardware-quantity-allocate-form">
                                @csrf
                                <p class="text-muted small mb-2">This order maps to quantity-tracked Desk products. Confirm branch stock deduction — no serial numbers are required.</p>
                                <ul class="small mb-3">
                                    @foreach($requirements as $line)
                                        <li>{{ \App\Support\HardwareFulfilment\HardwareConfigurableVariantDisplay::operatorLabel($fulfilment->commerceOrder->items->firstWhere('id', $line['commerce_order_item_id']) ?? new \App\Models\CommerceOrderItem(['description' => $line['description'], 'model_id' => $line['model_id']])) }} · {{ $line['qty'] }} Q · {{ $line['inventory_sku'] ?? '—' }}</li>
                                    @endforeach
                                </ul>
                                <button type="submit" class="btn btn-primary" data-confirm="Allocate quantity stock for this fulfilment?">Allocate Stock</button>
                            </form>
                        @else
                            <form method="POST" action="{{ route('inventory.hardware-fulfilments.serials.store', $fulfilment) }}" id="hardware-serial-allocate-form">
                                @csrf
                                @foreach($serialRequirements as $line)
                                    <div class="mb-3" data-picker-for="{{ $line['commerce_order_item_id'] }}">
                                        <label class="form-label mb-2" for="serial-search-{{ $line['commerce_order_item_id'] }}">Search available serials</label>
                                        <input
                                            id="serial-search-{{ $line['commerce_order_item_id'] }}"
                                            type="search"
                                            class="form-control js-serial-query"
                                            placeholder="Serial number"
                                            autocomplete="off"
                                        >
                                        <div class="js-serial-results hf-alloc-results mt-3" aria-live="polite"></div>
                                        <ul class="js-serial-selected list-unstyled mb-0 mt-3"></ul>
                                    </div>
                                @endforeach

                                <div class="hf-alloc-confirm mb-3 d-none" id="hardware-serial-confirm" hidden>
                                    <p class="text-muted small text-uppercase fw-semibold mb-2">Confirm allocation</p>
                                    <dl id="hardware-serial-confirm-rows"></dl>
                                </div>
                                <p class="text-danger small d-none" id="hardware-serial-client-error"></p>
                                <button type="submit" class="btn btn-primary" id="hardware-serial-submit" disabled>Allocate Serial</button>
                            </form>
                        @endif
                    </div>
                @endif

                <section class="hf-show-card hf-show-ship mb-3" id="hardware-shipment">
                    <div class="hf-show-ship-title d-flex flex-wrap justify-content-between align-items-start gap-2">
                        <div>
                            <h2 class="hf-show-title">Shipping Details</h2>
                            <p class="hf-show-kicker mb-0 mt-1">Shipping readiness</p>
                        </div>
                        @if($canCancelBeforePickup ?? false)
                            @include('inventory.hardware-fulfilments.fragments.cancel-before-pickup', ['fulfilment' => $fulfilment])
                        @endif
                    </div>

                    <div class="hf-show-read">
                        <p class="hf-show-kicker">Dispatch &amp; Carrier</p>
                        <dl class="hf-show-kv">
                            <div @if(! $shipment->isExternalShipping && ! $shipment->canCreate) id="hardware-shipment-create" @endif>
                                <dt>{{ $opsPanel ? 'Desk shipment status' : 'Shipment' }}</dt>
                                <dd>
                                    @php
                                        $deskShipmentStatusLabel = $cancelledPreShipment
                                            ? 'Cancelled (Pre-Pickup)'
                                            : ($opsPanel ? $shipmentVisibility->deskShipmentStatus : $shipment->status);
                                    @endphp
                                    {{ $deskShipmentStatusLabel }}
                                </dd>
                            </div>
                            <div>
                                <dt>Method</dt>
                                <dd>{{ $shipment->shippingMethodLabel ?? $shipment->provider }}</dd>
                            </div>
                            @if($carrierInDispatch)
                                <div>
                                    <dt>Selected courier</dt>
                                    <dd>{{ $shipment->courier ?? 'Not selected' }}</dd>
                                </div>
                                <div>
                                    <dt>Payment</dt>
                                    <dd>{{ $shipment->payment }}</dd>
                                </div>
                                <div>
                                    <dt>Payment mode</dt>
                                    <dd>{{ $shipment->collectionModeLabel }}</dd>
                                </div>
                                <div @if(! $shipment->isExternalShipping && ! $shipment->canAssignAwb) id="hardware-awb" @endif>
                                    <dt>AWB</dt>
                                    <dd>
                                        <span class="hf-id">{{ $shipment->awb ?? 'Not assigned' }}</span>
                                        @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                            'value' => $shipment->awb,
                                            'label' => 'AWB',
                                        ])
                                    </dd>
                                </div>
                            @else
                                <div>
                                    <dt>Payment</dt>
                                    <dd>{{ $shipment->payment }}</dd>
                                </div>
                                <div>
                                    <dt>Payment mode</dt>
                                    <dd>{{ $shipment->collectionModeLabel }}</dd>
                                </div>
                            @endif
                            @if(! $opsPanel && $shipment->providerShipmentId)
                                <div>
                                    <dt>Provider shipment</dt>
                                    <dd>
                                        <span class="hf-id">{{ $shipment->providerShipmentId }}</span>
                                        @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                            'value' => $shipment->providerShipmentId,
                                            'label' => 'Shiprocket shipment ID',
                                        ])
                                    </dd>
                                </div>
                            @endif
                        </dl>

                        @if($opsPanel)
                            @include('inventory.hardware-fulfilments.fragments.shipment-operational-visibility', [
                                'shipmentVisibility' => $shipmentVisibility,
                            ])
                        @endif

                        <p class="hf-show-kicker mt-3">Route &amp; Parcel</p>
                        <dl class="hf-show-kv">
                            <div class="hf-kv-wide">
                                <dt>Pickup location</dt>
                                <dd>
                                    @if($shipment->pickupBranch || $shipment->pickupLocation)
                                        {{ $shipment->pickupBranch ?? '—' }}{{ $shipment->pickupLocation ? ' · '.$shipment->pickupLocation : '' }}
                                    @else
                                        Not derived yet
                                    @endif
                                </dd>
                            </div>
                            <div class="hf-kv-wide">
                                <dt>Shipping address</dt>
                                <dd>{{ $shipment->shipTo ?? 'Incomplete' }}</dd>
                            </div>
                            <div>
                                <dt>Country</dt>
                                <dd>{{ $shipment->country ?: 'India' }}</dd>
                            </div>
                            <div class="hf-kv-wide">
                                <dt>Parcel</dt>
                                <dd>
                                    @if($shipment->parcel)
                                        {{ $shipment->parcel }}
                                        @if($shipment->actualWeight || $shipment->volumetricWeight)
                                            <div class="text-muted small w-100">
                                                @if($shipment->actualWeight)Actual Weight: {{ $shipment->actualWeight }}@endif
                                                @if($shipment->actualWeight && $shipment->volumetricWeight) · @endif
                                                @if($shipment->volumetricWeight)Volumetric Weight: {{ $shipment->volumetricWeight }}@endif
                                            </div>
                                        @endif
                                    @else
                                        Not attached
                                    @endif
                                </dd>
                            </div>
                            @if($shipment->trackingUrl && $carrierInDispatch)
                                <div class="hf-kv-wide">
                                    <dt>Tracking URL</dt>
                                    <dd><a href="{{ $shipment->trackingUrl }}" target="_blank" rel="noopener noreferrer">{{ $shipment->trackingUrl }}</a></dd>
                                </div>
                            @endif
                            @if(! $shipment->isExternalShipping && (filled($shipment->awb) || $shipment->canRequestPickup || $shipment->pickupStatus === 'Requested' || $shipment->manifestStatus === 'Available' || $shipment->readyForPickup || $shipment->canMarkReadyForPickup))
                                <div class="hf-kv-wide">
                                    <dt>Manifest / pickup</dt>
                                    <dd class="text-muted small fw-normal">
                                        @if($shipment->pickupStatus === 'Requested')
                                            Pickup requested
                                            @if($shipment->pickupRequestedAt)
                                                · {{ $shipment->pickupRequestedAt }}
                                            @endif
                                        @else
                                            Pickup not requested
                                        @endif
                                        · {{ $shipment->manifestStatus === 'Available' ? 'Manifest generated' : 'Manifest not generated' }}
                                        · {{ $shipment->readyForPickup ? 'Ready for pickup' : 'Not marked ready' }}
                                    </dd>
                                </div>
                            @endif
                        </dl>

                        @if($shipment->providerRejection)
                            <p class="text-danger small mt-3 mb-0">{{ $shipment->providerRejection }}</p>
                            <p class="text-muted small mb-0">Courier is selected. Shipment creation was attempted and the provider rejected it. No provider shipment, AWB, or label exists.</p>
                        @endif

                        @if($shipment->blockers !== [])
                            <ul class="hf-ship-blockers text-danger small mt-3 mb-0">
                                @foreach($shipment->blockers as $blocker)
                                    <li>{{ $blocker }}</li>
                                @endforeach
                            </ul>
                        @endif

                        @if($shipment->canAttachSnapshot)
                            <form method="POST" action="{{ route('inventory.hardware-fulfilments.parcel-snapshot.store', $fulfilment) }}" id="hardware-parcel-snapshot-form" class="mt-3">
                                @csrf
                                <p class="text-muted small mb-2">
                                    Attach the verified packaging for this product.
                                    @if($shipment->catalogPackaging)
                                        {{ $shipment->catalogPackaging }}.
                                    @endif
                                    This does not change the order.
                                </p>
                                <button type="submit" class="btn btn-outline-primary" id="hardware-parcel-snapshot-submit">Attach verified packaging</button>
                            </form>
                        @endif
                    </div>

                    @if($shipment->canAttachMeasuredParcel)
                        <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-parcel-measure']) id="hardware-parcel-measure">
                            @if($activeAnchor === 'hardware-parcel-measure')
                                <p class="hf-show-kicker">Active step</p>
                            @endif
                            @include('inventory.hardware-fulfilments.fragments.action-measure-parcel', [
                                'ajax' => false,
                                'formId' => 'hardware-show-measured-parcel-form',
                            ])
                        </div>
                    @endif

                    @if($shipment->isExternalShipping)
                        <div @class(['hf-show-sub', 'is-active' => in_array($activeAnchor, ['hardware-external-shipment', 'hardware-external-dispatch'], true)]) id="hardware-external-shipment">
                            @if(in_array($activeAnchor, ['hardware-external-shipment', 'hardware-external-dispatch'], true))
                                <p class="hf-show-kicker">Active step</p>
                            @endif
                            <p class="hf-show-kicker">External shipment</p>
                            @if($shipment->canRecordExternalShipment)
                                <form method="POST"
                                      action="{{ route('inventory.hardware-fulfilments.external-shipment.store', $fulfilment) }}"
                                      enctype="multipart/form-data"
                                      id="hardware-show-external-shipment-form"
                                      class="mt-3">
                                    @csrf
                                    @include('inventory.hardware-fulfilments.fragments.external-shipment-form-fields', [
                                        'formIdPrefix' => 'hardware-show-external',
                                        'ready' => $shipment,
                                    ])
                                    <button type="submit" class="btn btn-primary mt-3">Record Shipment</button>
                                </form>
                            @else
                                <dl class="hf-show-kv">
                                    <div>
                                        <dt>Courier</dt>
                                        <dd>{{ $shipment->courier ?? '—' }}</dd>
                                    </div>
                                    <div>
                                        <dt>AWB</dt>
                                        <dd>
                                            <span class="hf-id">{{ $shipment->awb ?? '—' }}</span>
                                            @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                                'value' => $shipment->awb,
                                                'label' => 'AWB',
                                            ])
                                        </dd>
                                    </div>
                                    @if($shipment->trackingUrl)
                                        <div class="hf-kv-wide">
                                            <dt>Tracking URL</dt>
                                            <dd><a href="{{ $shipment->trackingUrl }}" target="_blank" rel="noopener noreferrer">{{ $shipment->trackingUrl }}</a></dd>
                                        </div>
                                    @endif
                                </dl>
                                @if($shipment->canUploadExternalLabel)
                                    <form method="POST" action="{{ route('inventory.hardware-fulfilments.external-label.store', $fulfilment) }}" enctype="multipart/form-data" class="mt-3">
                                        @csrf
                                        <label class="form-label" for="hardware-show-external-label">Upload label (optional)</label>
                                        <input class="form-control mb-2" id="hardware-show-external-label" type="file" name="document" accept="application/pdf,image/jpeg,image/png">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">Upload Label</button>
                                    </form>
                                @endif
                                @if($shipment->canDownloadExternalLabel)
                                    <p class="mt-3 mb-0">
                                        <a href="{{ route('inventory.hardware-fulfilments.external-label.download', $fulfilment) }}">Download External Label</a>
                                    </p>
                                @endif
                                @if($shipment->canUploadExternalManifest)
                                    <form method="POST" action="{{ route('inventory.hardware-fulfilments.external-manifest.store', $fulfilment) }}" enctype="multipart/form-data" class="mt-3">
                                        @csrf
                                        <label class="form-label" for="hardware-show-external-manifest">Upload manifest (optional)</label>
                                        <input class="form-control mb-2" id="hardware-show-external-manifest" type="file" name="document" accept="application/pdf,image/jpeg,image/png">
                                        <button type="submit" class="btn btn-outline-primary btn-sm">Upload Manifest</button>
                                    </form>
                                @endif
                                @if($shipment->canDownloadExternalManifest)
                                    <p class="mt-3 mb-0">
                                        <a href="{{ route('inventory.hardware-fulfilments.external-manifest.download', $fulfilment) }}">Download External Manifest</a>
                                    </p>
                                @endif
                                @if($shipment->canExternalDispatch)
                                    <div id="hardware-external-dispatch">
                                        <form method="POST" action="{{ route('inventory.hardware-fulfilments.external-dispatch.store', $fulfilment) }}" class="mt-3">
                                            @csrf
                                            <p class="text-muted small mb-2">Marks this external shipment as dispatched.</p>
                                            <button type="submit" class="btn btn-primary">Mark Dispatched</button>
                                        </form>
                                    </div>
                                @endif
                            @endif
                        </div>
                    @endif

                    @if($courierSectionVisible)
                        <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-courier']) id="hardware-courier">
                            @if($activeAnchor === 'hardware-courier')
                                <p class="hf-show-kicker">Active step</p>
                            @endif
                            <p class="hf-show-kicker">Courier</p>
                            @if($shipment->recommendationNote !== '')
                                <p class="small mb-2 {{ $shipment->recommendationReturned ? 'text-success' : 'text-muted' }}">{{ $shipment->recommendationNote }}</p>
                            @endif
                            @if($shipment->canFetchCourierOptions)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.courier-options.store', $fulfilment) }}" id="hardware-courier-options-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Requests current courier options from Shiprocket using the verified pickup postcode, delivery pincode, and parcel weight. Options expire and must be fetched again if shipment inputs change.</p>
                                    <button type="submit" class="btn btn-outline-primary" id="hardware-courier-options-submit">Get Courier Options</button>
                                </form>
                            @endif
                            @if($shipment->canSelectCourier)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.courier.store', $fulfilment) }}" id="hardware-courier-select-form" class="mt-3">
                                    @csrf
                                    <label class="form-label" for="hardware-courier-id">Courier / service</label>
                                    <select class="form-select" id="hardware-courier-id" name="courier_id" required>
                                        <option value="">Select a returned courier</option>
                                        @foreach($shipment->courierOptions as $option)
                                            @php
                                                $optionLabel = $option['courier_name'] ?? $option['courier_id'];
                                                if (! empty($option['courier_type'])) {
                                                    $optionLabel .= ' · '.$option['courier_type'];
                                                }
                                                if (! empty($option['mode'])) {
                                                    $optionLabel .= ' · '.$option['mode'];
                                                }
                                                if ($option['rate'] !== null) {
                                                    $optionLabel .= ' · '.$option['rate'];
                                                }
                                                if (! empty($option['estimated_delivery'])) {
                                                    $optionLabel .= ' · '.$option['estimated_delivery'];
                                                }
                                                $optionLabel .= ' · '.$shipment->collectionModeLabel;
                                                if (! empty($option['provider_recommended'])) {
                                                    $optionLabel .= ' · Shiprocket Recommended';
                                                }
                                            @endphp
                                            <option value="{{ $option['courier_id'] }}" @selected($shipment->selectedCourierId === $option['courier_id'])>
                                                {{ $optionLabel }}
                                            </option>
                                        @endforeach
                                    </select>
                                    <button type="submit" class="btn btn-outline-primary mt-3" id="hardware-courier-select-submit">Select Courier</button>
                                </form>
                            @endif
                        </div>
                    @endif

                    @if(! $shipment->isExternalShipping)
                        @if($shipment->canCreate)
                            <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-shipment-create']) id="hardware-shipment-create">
                                @if($activeAnchor === 'hardware-shipment-create')
                                    <p class="hf-show-kicker">Active step</p>
                                @endif
                                <p class="hf-show-kicker">Shipment</p>
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.shipment.store', $fulfilment) }}" id="hardware-shipment-form" class="mt-3">
                                    @csrf
                                    <div class="hf-alloc-confirm mb-3">
                                        <p class="text-muted small text-uppercase fw-semibold mb-2">Confirm shipment</p>
                                        <dl>
                                            <dt>Order</dt>
                                            <dd>{{ $shipment->order }}</dd>
                                            <dt>Product</dt>
                                            <dd>{{ $shipment->product ?? '—' }}</dd>
                                            <dt>Serial</dt>
                                            <dd>
                                                @include('inventory.hardware-fulfilments.fragments.serial-summary', [
                                                    'serials' => $shipment->serials,
                                                    'expected' => $shipment->quantity,
                                                    'id' => 'hardware-show-shipment-serials',
                                                ])
                                            </dd>
                                            <dt>Invoice</dt>
                                            <dd>
                                                {{ $shipment->invoice }}
                                                @if($canViewInvoice && $invoiceShowUrl)
                                                    · <a href="{{ $invoiceShowUrl }}">View invoice</a>
                                                @endif
                                            </dd>
                                            <dt>Pickup location</dt>
                                            <dd>{{ $shipment->pickupLocation }}</dd>
                                            <dt>Ship-to</dt>
                                            <dd>{{ $shipment->shipTo }}</dd>
                                            <dt>Parcel</dt>
                                            <dd>{{ $shipment->parcel }}</dd>
                                            <dt>Courier</dt>
                                            <dd>{{ $shipment->courier ?? 'Not selected' }}</dd>
                                            <dt>Payment mode</dt>
                                            <dd>{{ $shipment->collectionModeLabel }}</dd>
                                            <dt>Provider</dt>
                                            <dd>{{ $shipment->provider }}</dd>
                                        </dl>
                                    </div>
                                    <button type="submit" class="btn btn-primary" id="hardware-shipment-submit">{{ $shipment->actionLabel }}</button>
                                </form>
                            </div>
                        @endif

                        @if($shipment->canAssignAwb)
                            <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-awb']) id="hardware-awb">
                                @if($activeAnchor === 'hardware-awb')
                                    <p class="hf-show-kicker">Active step</p>
                                @endif
                                <p class="hf-show-kicker">AWB</p>
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.awb.store', $fulfilment) }}" id="hardware-awb-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Assigns an AWB with the selected Shiprocket courier. The AWB is not invented.</p>
                                    <button type="submit" class="btn btn-outline-primary" id="hardware-awb-submit">Assign AWB</button>
                                </form>
                            </div>
                        @endif

                        <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-label']) id="hardware-label">
                            @if($activeAnchor === 'hardware-label')
                                <p class="hf-show-kicker">Active step</p>
                            @endif
                            <p class="hf-show-kicker">Shipping label</p>
                            @if($shipment->canGenerateLabel && ($activeAnchor ?? null) !== 'hardware-label')
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.label.store', $fulfilment) }}" id="hardware-label-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Generates the official Shiprocket shipping label. Print and paste it on the parcel.</p>
                                    <button type="submit" class="btn btn-outline-primary" id="hardware-label-submit">Generate Shipping Label</button>
                                </form>
                            @elseif($shipment->canGenerateLabel && ($activeAnchor ?? null) === 'hardware-label')
                                <p class="text-muted small mt-2 mb-0">Use <strong>Generate Shipping Label</strong> in the current step bar above.</p>
                            @endif
                        </div>

                        <div @class(['hf-show-sub', 'is-active' => $activeAnchor === 'hardware-manifest-pickup']) id="hardware-manifest-pickup">
                            @if($activeAnchor === 'hardware-manifest-pickup')
                                <p class="hf-show-kicker">Active step</p>
                            @endif
                            <p class="hf-show-kicker">Manifest / Pickup</p>
                            @if($shipment->canRequestPickup)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.pickup.store', $fulfilment) }}" id="hardware-pickup-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Requests pickup from Shiprocket for this shipment. This does not mark the order dispatched.</p>
                                    <button type="submit" class="btn btn-outline-primary" id="hardware-pickup-submit">Request Pickup</button>
                                </form>
                            @elseif($cancelledPreShipment)
                                <p class="mt-3 mb-0" id="hardware-pickup-requested-status">Cancelled before pickup</p>
                            @elseif($shipment->pickupStatus === 'Requested')
                                <p class="mt-3 mb-0" id="hardware-pickup-requested-status">Pickup Requested</p>
                            @endif
                            @if($shipment->canReconcileCourierReassignment)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.courier-reassignment-reconcile.store', $fulfilment) }}" id="hardware-courier-reassignment-reconcile-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Use when Shiprocket reassigned this shipment to a new courier or AWB in Admin. Desk will align local AWB/courier, clear the stale label, and refresh provider tracking. Regenerate the label afterward.</p>
                                    <button type="submit" class="btn btn-outline-warning" id="hardware-courier-reassignment-reconcile-submit">Reconcile Courier Reassignment</button>
                                </form>
                            @endif
                            @if($shipment->canGenerateManifest)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.manifest.store', $fulfilment) }}" id="hardware-manifest-form" class="mt-3">
                                    @csrf
                                    <p class="text-muted small mb-2">Generates a Shiprocket manifest for this shipment after pickup is requested. Manifests can include more than one shipment at the provider.</p>
                                    <button type="submit" class="btn btn-outline-primary" id="hardware-manifest-submit">Generate Manifest</button>
                                </form>
                            @endif
                            @if($shipment->canMarkReadyForPickup)
                                <p class="text-muted small mt-3 mb-0">Use <strong>Mark Ready for Pickup</strong> in the current step bar above.</p>
                            @endif
                        </div>
                    @endif
                </section>
            </div>

            <div class="col-lg-4">
                <div class="hf-show-context">
                    @foreach($requirements as $line)
                        @php
                            $lineRequiresSerial = (bool) ($line['requires_serial'] ?? false);
                            $lineAllocatedQty = (int) ($line['allocated_qty'] ?? 0);
                            $lineQty = (int) $line['qty'];
                            $lineSerials = $line['allocated_serials'] ?? [];
                            $lineSerialCopy = implode(', ', \App\Support\HardwareFulfilment\HardwareAllocatedSerialDisplay::normalize($lineSerials));
                            if ($lineRequiresSerial) {
                                $lineComplete = $lineQty > 0 && $lineAllocatedQty >= $lineQty;
                                $linePartial = $lineAllocatedQty > 0 && $lineAllocatedQty < $lineQty;
                                if ($lineComplete) {
                                    $lineSerialStatus = 'Allocated';
                                } elseif ($linePartial) {
                                    $lineSerialStatus = 'Partial ('.$lineAllocatedQty.' of '.$lineQty.')';
                                } else {
                                    $lineSerialStatus = 'Not allocated';
                                }
                            } else {
                                $lineComplete = $lineQty > 0 && $lineAllocatedQty >= $lineQty;
                                $linePartial = false;
                                $lineSerialStatus = $lineComplete ? 'Quantity stock allocated' : 'Quantity stock pending';
                            }
                            $lineTone = $lineComplete ? 'ready' : ($linePartial ? 'pending' : 'neutral');
                        @endphp
                        <div
                            class="hf-show-card mb-3"
                            data-item-id="{{ $line['commerce_order_item_id'] }}"
                            data-qty="{{ $line['qty'] }}"
                            data-product="{{ $line['description'] }}"
                            data-sku="{{ $line['inventory_sku'] ?? $line['sku'] ?? '' }}"
                        >
                            <p class="hf-show-kicker">Product &amp; Serial</p>
                            <div class="d-flex flex-wrap justify-content-between gap-2 mb-2">
                                <div>
                                    <div class="fw-semibold">{{ $line['description'] }}</div>
                                    <div class="text-muted small">
                                        SKU {{ $line['inventory_sku'] ?? $line['sku'] ?? 'unset' }}
                                        @if($line['model_id']) · model {{ $line['model_id'] }} @endif
                                        @if($line['catalog_sku']) · {{ $line['catalog_sku'] }} @endif
                                        @if($line['rdserviceid']) · bundled RD #{{ $line['rdserviceid'] }} @endif
                                    </div>
                                </div>
                                <span @class(['hf-badge', 'hf-badge--'.$lineTone])>{{ $lineSerialStatus }}</span>
                            </div>
                            <dl class="hf-show-kv hf-show-kv--stacked">
                                <div>
                                    <dt>Quantity</dt>
                                    <dd>{{ $lineQty }}</dd>
                                </div>
                                @if($lineRequiresSerial)
                                    <div>
                                        <dt>Serial</dt>
                                        <dd>
                                            @include('inventory.hardware-fulfilments.fragments.serial-summary', [
                                                'serials' => $lineSerials,
                                                'expected' => $lineQty,
                                                'id' => 'hardware-show-line-serial-'.$line['commerce_order_item_id'],
                                            ])
                                            @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                                'value' => $lineSerialCopy,
                                                'label' => 'serial number',
                                            ])
                                        </dd>
                                    </div>
                                @endif
                                <div>
                                    <dt>{{ $lineRequiresSerial ? 'Serial status' : 'Stock status' }}</dt>
                                    <dd><span class="text-nowrap">{{ $lineSerialStatus }}</span></dd>
                                </div>
                            </dl>
                            @if($canAllocate && ! $lineComplete)
                                @if($lineRequiresSerial)
                                    <p class="hf-alloc-qty mt-2 mb-1">{{ $lineQty === 1 ? '1 serial required' : $lineQty.' serials required' }}</p>
                                @else
                                    <p class="hf-alloc-qty mt-2 mb-1">{{ $lineQty === 1 ? '1 quantity' : $lineQty.' quantity' }} · deducted with serial allocation</p>
                                @endif
                                <p class="text-muted small mb-0">
                                    Available {{ $line['available_qty'] }}
                                    · Delhi {{ $line['available_by_branch']['DELHI-RETAIL'] ?? 0 }}
                                    · Mumbai {{ $line['available_by_branch']['MUMBAI'] ?? 0 }}
                                </p>
                            @endif
                            @if(! $line['map_ready'])
                                <p class="text-danger small mb-0 mt-2">Owner SKU map is missing for this model_id. Allocation is blocked.</p>
                            @endif
                        </div>
                    @endforeach

                    <div @class(['hf-show-card mb-3', 'is-active' => $activeAnchor === 'hardware-invoice']) id="hardware-invoice">
                        @if($activeAnchor === 'hardware-invoice')
                            <p class="hf-show-kicker">Active step</p>
                        @endif
                        <p class="hf-show-kicker">Invoice</p>
                        @if($shipment->invoice)
                            <div class="d-flex flex-wrap align-items-center gap-2">
                                <div class="fw-semibold hf-id">{{ $shipment->invoice }}</div>
                                @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                    'value' => $shipment->invoice,
                                    'label' => 'invoice number',
                                ])
                                @if($canViewInvoice && $invoiceShowUrl)
                                    <a href="{{ $invoiceShowUrl }}" id="hardware-invoice-view" class="btn btn-sm btn-outline-secondary">View invoice</a>
                                @endif
                                @if($canViewInvoice && $invoicePdfUrl)
                                    <a href="{{ $invoicePdfUrl }}" id="hardware-invoice-pdf" class="btn btn-sm btn-outline-secondary">GST PDF</a>
                                @endif
                            </div>
                        @else
                            <p class="mb-2">Not issued</p>
                            @if($canIssueInvoice ?? false)
                                <form method="POST" action="{{ route('inventory.hardware-fulfilments.invoice.store', $fulfilment) }}" id="hardware-invoice-issue-form">
                                    @csrf
                                    <button type="submit" class="btn btn-primary" data-confirm="Issue the hardware GST invoice for this one order?">Issue Hardware Invoice</button>
                                </form>
                            @endif
                        @endif
                    </div>

                    <div class="hf-show-card mb-3" id="hardware-tracking">
                        <p class="hf-show-kicker">Tracking timeline</p>
                        @if($cancelledPreShipment)
                            <span class="hf-badge hf-badge--danger">Cancelled before pickup</span>
                        @elseif($trackStatus)
                            <span @class(['hf-badge', 'hf-badge--'.$trackTone])>{{ $trackHeadline }}</span>
                            @if($trackRefresh)
                                <p class="hf-track-meta mb-0 mt-2">
                                    Last synced {{ $trackRefresh }}
                                    @if($trackFreshness === 'stale')
                                        · stale
                                    @elseif($trackFreshness === 'missing')
                                        · missing
                                    @endif
                                </p>
                            @endif
                            @if($trackLastScanDiffers)
                                <p class="hf-track-meta mb-0">{{ $shipment->lastScanActivity }}</p>
                            @endif
                        @else
                            <p class="text-muted small mb-0">No tracking updates yet</p>
                        @endif
                        @if($trackEvents->isNotEmpty())
                            <details class="hf-track-history">
                                <summary>Tracking history ({{ $trackEvents->count() }})</summary>
                                <ol class="hf-track-list">
                                    @foreach($trackEvents as $event)
                                        <li>
                                            @if($event->created_at)
                                                <time datetime="{{ $event->created_at->toIso8601String() }}">{{ $event->created_at->timezone(config('app.timezone'))->format('d M Y, H:i') }}</time>
                                            @endif
                                            <span @class(['hf-badge', 'hf-badge--neutral'])>{{ $event->activity }}</span>
                                            @if($event->awb)
                                                <span>AWB {{ $event->awb }}</span>
                                            @endif
                                            @if($event->external_shipment_id)
                                                <span>{{ $event->external_shipment_id }}</span>
                                            @endif
                                        </li>
                                    @endforeach
                                </ol>
                            </details>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        <details class="hf-show-card hf-show-advanced" id="hardware-shipment-details">
            <summary>
                <span>Advanced Details &amp; Shiprocket API Audit ({{ $auditCount }})</span>
            </summary>
            <div class="hf-show-advanced-body">
                <dl class="hf-show-kv">
                    @if($opsPanel)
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
                            <dt>Shiprocket order id</dt>
                            <dd>
                                <span class="hf-id">{{ $shipmentVisibility->externalOrderId ?? '—' }}</span>
                                @include('inventory.hardware-fulfilments.fragments.copy-button', [
                                    'value' => $shipmentVisibility->externalOrderId,
                                    'label' => 'Shiprocket order ID',
                                ])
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
                            <dt>Last Shiprocket API (audit)</dt>
                            <dd>{{ $shipmentVisibility->lastProviderApiAt }}</dd>
                        </div>
                        <div>
                            <dt>Desk pickup evidence</dt>
                            <dd>{{ $shipmentVisibility->deskPickupEvidence }}</dd>
                        </div>
                        @if($shipmentVisibility->sanitizedProviderRejection)
                            <div class="hf-kv-wide">
                                <dt>Provider rejection</dt>
                                <dd>{{ $shipmentVisibility->sanitizedProviderRejection }}</dd>
                            </div>
                        @endif
                    @endif
                    <div>
                        <dt>Customer</dt>
                        <dd>{{ $shipment->customer ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt>Phone</dt>
                        <dd>{{ $shipment->phone ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt>Email</dt>
                        <dd>{{ $shipment->email ?: '—' }}</dd>
                    </div>
                    <div>
                        <dt>Verified packaging</dt>
                        <dd>
                            @if($shipment->catalogPackaging)
                                {{ $shipment->catalogPackaging }}{{ $shipment->catalogVerified ? ' (verified)' : '' }}
                            @else
                                Unknown until serials are allocated
                            @endif
                        </dd>
                    </div>
                    <div>
                        <dt>Shipment no</dt>
                        <dd>{{ $shipment->shipmentNo ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Provider shipment</dt>
                        <dd>{{ $shipment->providerShipmentId ?? '—' }}</dd>
                    </div>
                    <div>
                        <dt>Manifest id</dt>
                        <dd>{{ $shipment->manifestId ?? '—' }}</dd>
                    </div>
                </dl>
                @if($boundShipment?->events?->isNotEmpty())
                    <div class="mt-3">
                        <p class="hf-show-kicker">Shipment events</p>
                        <ul class="small mb-0 ps-3">
                            @foreach($boundShipment->events as $event)
                                <li>
                                    {{ $event->activity }}
                                    @if($event->awb)
                                        · AWB {{ $event->awb }}
                                    @endif
                                    @if($event->external_shipment_id)
                                        · {{ $event->external_shipment_id }}
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
                @if($auditRows !== [])
                    <div class="mt-3">
                        <p class="hf-show-kicker">Shiprocket API audit (sanitized)</p>
                        <ul class="hf-audit-list mb-0">
                            @foreach($auditRows as $row)
                                <li>
                                    {{ $row->recordedAtIst }}
                                    · {{ $row->detailLine }}
                                    @if($row->providerMessage)
                                        <span class="text-muted"> — {{ $row->providerMessage }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endif
            </div>
        </details>
    </div>
@endsection

@push('scripts')
    <script>
        (function () {
            const form = document.getElementById('hardware-serial-allocate-form');
            if (!form) {
                return;
            }

            const searchUrl = @json(route('inventory.hardware-fulfilments.serials.search', $fulfilment));
            const submit = document.getElementById('hardware-serial-submit');
            const confirmBox = document.getElementById('hardware-serial-confirm');
            const confirmRows = document.getElementById('hardware-serial-confirm-rows');
            const clientError = document.getElementById('hardware-serial-client-error');
            const pickers = [];

            function escapeHtml(value) {
                return String(value)
                    .replace(/&/g, '&amp;')
                    .replace(/</g, '&lt;')
                    .replace(/>/g, '&gt;')
                    .replace(/"/g, '&quot;');
            }

            function branchLabel(code) {
                const value = String(code || '');
                if (value.toUpperCase() === 'DELHI-RETAIL') {
                    return 'Delhi';
                }

                return value;
            }

            function lineCard(itemId) {
                return document.querySelector('[data-item-id="' + itemId + '"]');
            }

            function renderSelected(picker) {
                picker.selected.innerHTML = picker.chosen.map(function (row) {
                    return '<li class="small mb-1">'
                        + escapeHtml(row.serial_number)
                        + ' · '
                        + escapeHtml(branchLabel(row.branch_code) || 'unknown branch')
                        + '<input type="hidden" name="serials[' + picker.itemId + '][]" value="'
                        + escapeHtml(row.serial_number)
                        + '"></li>';
                }).join('');
            }

            function uniqueBranches() {
                const codes = {};
                pickers.forEach(function (picker) {
                    picker.chosen.forEach(function (row) {
                        if (row.branch_code) {
                            codes[row.branch_code] = true;
                        }
                    });
                });
                return Object.keys(codes);
            }

            function selectionComplete() {
                return pickers.every(function (picker) {
                    return picker.chosen.length === picker.qty;
                });
            }

            function updateConfirm() {
                const branches = uniqueBranches();
                const mixed = branches.length > 1;
                const ready = selectionComplete() && !mixed;

                if (clientError) {
                    clientError.classList.toggle('d-none', !mixed);
                    clientError.textContent = mixed
                        ? 'Selected serials are at more than one physical branch. Choose serials from one location.'
                        : '';
                }

                if (!confirmBox || !confirmRows || !submit) {
                    return;
                }

                confirmBox.classList.toggle('d-none', !ready);
                confirmBox.hidden = !ready;
                submit.disabled = !ready;

                if (!ready) {
                    confirmRows.innerHTML = '';
                    return;
                }

                confirmRows.innerHTML = pickers.map(function (picker) {
                    const card = lineCard(picker.itemId);
                    const product = card ? card.getAttribute('data-product') : '';
                    const sku = card ? card.getAttribute('data-sku') : '';
                    return picker.chosen.map(function (row) {
                        return '<dt>Product</dt><dd>' + escapeHtml(product) + '</dd>'
                            + '<dt>SKU</dt><dd>' + escapeHtml(sku) + '</dd>'
                            + '<dt>Serial</dt><dd>' + escapeHtml(row.serial_number) + '</dd>'
                            + '<dt>Physical branch</dt><dd>' + escapeHtml(branchLabel(row.branch_code)) + '</dd>'
                            + '<dt>Quantity</dt><dd>1</dd>';
                    }).join('');
                }).join('');
            }

            function renderResults(picker, serials) {
                picker.results.innerHTML = '';
                if (!serials.length) {
                    picker.results.textContent = 'No available serials.';
                    return;
                }

                serials.forEach(function (row) {
                    const selected = picker.chosen.some(function (item) {
                        return item.serial_number === row.serial_number;
                    });
                    const button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'hf-alloc-serial' + (selected ? ' is-selected' : '');
                    button.innerHTML = '<span><strong>' + escapeHtml(row.serial_number) + '</strong></span>'
                        + '<small>' + escapeHtml(branchLabel(row.branch_code)) + '</small>';
                    button.addEventListener('click', function () {
                        if (selected) {
                            picker.chosen = picker.chosen.filter(function (item) {
                                return item.serial_number !== row.serial_number;
                            });
                        } else if (picker.chosen.length < picker.qty) {
                            picker.chosen.push({
                                serial_number: row.serial_number,
                                branch_code: row.branch_code || '',
                            });
                        }
                        renderSelected(picker);
                        renderResults(picker, serials);
                        updateConfirm();
                    });
                    picker.results.appendChild(button);
                });
            }

            function search(picker) {
                const params = new URLSearchParams({
                    commerce_order_item_id: String(picker.itemId),
                    q: picker.input.value || '',
                });

                fetch(searchUrl + '?' + params.toString(), {
                    headers: { 'Accept': 'application/json' },
                }).then(function (response) {
                    return response.json().then(function (payload) {
                        return { ok: response.ok, payload: payload };
                    });
                }).then(function (result) {
                    if (!result.ok) {
                        const errors = result.payload.errors || {};
                        picker.results.textContent = (errors.branch || errors.serials || [result.payload.message || 'Search failed.'])[0];
                        return;
                    }
                    renderResults(picker, result.payload.serials || []);
                }).catch(function () {
                    picker.results.textContent = 'Search failed.';
                });
            }

            document.querySelectorAll('[data-picker-for]').forEach(function (card) {
                const itemId = card.getAttribute('data-picker-for');
                const line = lineCard(itemId);
                const picker = {
                    itemId: itemId,
                    qty: Number(line ? line.getAttribute('data-qty') : '0'),
                    input: card.querySelector('.js-serial-query'),
                    results: card.querySelector('.js-serial-results'),
                    selected: card.querySelector('.js-serial-selected'),
                    chosen: [],
                    timer: null,
                };
                pickers.push(picker);
                picker.input.addEventListener('input', function () {
                    window.clearTimeout(picker.timer);
                    picker.timer = window.setTimeout(function () {
                        search(picker);
                    }, 250);
                });
                search(picker);
            });

            form.addEventListener('submit', function (event) {
                if (!selectionComplete() || uniqueBranches().length > 1 || submit.disabled) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Allocating…';
            });
        })();

        (function () {
            const form = document.getElementById('hardware-invoice-issue-form');
            if (!form) {
                return;
            }
            form.addEventListener('submit', function (event) {
                if (!window.confirm('Issue the hardware GST invoice for this one order?')) {
                    event.preventDefault();
                }
            });
        })();

        (function () {
            const form = document.getElementById('hardware-shipment-form');
            const submit = document.getElementById('hardware-shipment-submit');
            if (!form || !submit) {
                return;
            }

            form.addEventListener('submit', function (event) {
                if (!window.confirm('Create this Shiprocket shipment once with the derived pickup, serial, invoice, address, parcel, and selected courier shown above?')) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Creating shipment…';
            });
        })();

        (function () {
            const form = document.getElementById('hardware-courier-options-form');
            const submit = document.getElementById('hardware-courier-options-submit');
            if (!form || !submit) {
                return;
            }

            form.addEventListener('submit', function (event) {
                if (!window.confirm('Request current courier options from Shiprocket for this fulfilment?')) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Requesting couriers…';
            });
        })();

        (function () {
            const form = document.getElementById('hardware-courier-select-form');
            const submit = document.getElementById('hardware-courier-select-submit');
            if (!form || !submit) {
                return;
            }

            form.addEventListener('submit', function (event) {
                if (!window.confirm('Use this Shiprocket courier for the subsequent shipment create?')) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Selecting courier…';
            });
        })();

        (function () {
            const form = document.getElementById('hardware-awb-form');
            const submit = document.getElementById('hardware-awb-submit');
            if (!form || !submit) {
                return;
            }

            form.addEventListener('submit', function (event) {
                if (!window.confirm('Assign an AWB with the selected Shiprocket courier? The AWB will not be invented.')) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Assigning AWB…';
            });
        })();

        (function () {
            const form = document.getElementById('hardware-parcel-snapshot-form');
            const submit = document.getElementById('hardware-parcel-snapshot-submit');
            if (!form || !submit) {
                return;
            }

            form.addEventListener('submit', function (event) {
                if (!window.confirm('Attach the verified packaging to this fulfilment? The order will not be changed.')) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = 'Attaching…';
            });
        })();

        [
            ['hardware-label-form', 'hardware-label-submit', 'Generate the official Shiprocket shipping label?', 'Generating label…'],
            ['hardware-pickup-form', 'hardware-pickup-submit', 'Request Shiprocket pickup for this shipment?', 'Requesting pickup…'],
            ['hardware-manifest-form', 'hardware-manifest-submit', 'Generate the Shiprocket manifest for this shipment?', 'Generating manifest…'],
            ['hardware-ready-form', 'hardware-ready-submit', 'Mark this fulfilment ready for pickup?', 'Saving…'],
        ].forEach(function (row) {
            const form = document.getElementById(row[0]);
            const submit = document.getElementById(row[1]);
            if (!form || !submit) {
                return;
            }
            form.addEventListener('submit', function (event) {
                if (!window.confirm(row[2])) {
                    event.preventDefault();
                    return;
                }
                submit.disabled = true;
                submit.textContent = row[3];
            });
        });

        (function () {
            document.addEventListener('click', function (event) {
                const button = event.target.closest('[data-hw-copy]');
                if (!button || !navigator.clipboard || !navigator.clipboard.writeText) {
                    return;
                }
                const value = button.getAttribute('data-hw-copy') || '';
                if (!value) {
                    return;
                }
                const label = button.querySelector('.hf-copy-icon');
                navigator.clipboard.writeText(value).then(function () {
                    button.classList.add('is-copied');
                    if (label) {
                        label.textContent = 'Copied';
                    }
                    window.setTimeout(function () {
                        button.classList.remove('is-copied');
                        if (label) {
                            label.textContent = 'Copy';
                        }
                    }, 1200);
                });
            });
        })();

        (function () {
            document.querySelectorAll('[data-post-rto-picker]').forEach(function (card) {
                const searchUrl = card.getAttribute('data-search-url');
                const itemId = card.getAttribute('data-item-id');
                const input = card.querySelector('.js-post-rto-serial-query');
                const results = card.querySelector('.js-post-rto-serial-results');
                const target = card.querySelector('input[name="replacement_serial"]');
                if (!input || !results || !target || !searchUrl || !itemId) {
                    return;
                }

                let timer = null;

                function render(serials) {
                    results.innerHTML = '';
                    if (!serials.length) {
                        results.textContent = 'No available serials.';
                        return;
                    }

                    serials.forEach(function (row) {
                        const button = document.createElement('button');
                        button.type = 'button';
                        button.className = 'list-group-item list-group-item-action';
                        button.textContent = row.serial_number + (row.branch_code ? ' · ' + row.branch_code : '');
                        button.addEventListener('click', function () {
                            target.value = row.serial_number;
                        });
                        results.appendChild(button);
                    });
                }

                function search() {
                    const url = new URL(searchUrl, window.location.origin);
                    url.searchParams.set('commerce_order_item_id', itemId);
                    url.searchParams.set('q', input.value.trim());
                    fetch(url.toString(), { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } })
                        .then(function (response) {
                            return response.json().then(function (payload) {
                                return { ok: response.ok, payload: payload };
                            });
                        })
                        .then(function (result) {
                            if (!result.ok) {
                                results.textContent = 'Search failed.';
                                return;
                            }
                            render(result.payload.serials || []);
                        })
                        .catch(function () {
                            results.textContent = 'Search failed.';
                        });
                }

                input.addEventListener('input', function () {
                    window.clearTimeout(timer);
                    timer = window.setTimeout(search, 250);
                });
                search();
            });
        })();
    </script>
@endpush
