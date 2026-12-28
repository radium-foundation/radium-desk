<?php

namespace App\Services\HardwareFulfilment\Data;

use App\Enums\HardwareAwaitingFulfilmentReason;
use App\Enums\HardwareFulfilmentOperationalStage;
use App\Enums\HardwareFulfilmentState;
use App\Enums\HardwareOperationsSection;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Services\HardwareFulfilment\HardwarePhysicalStockCommitment;
use App\Services\HardwareFulfilment\HardwarePostRtoActionEligibility;
use App\Services\HardwareFulfilment\HardwareSkuMapService;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use App\Services\StatutoryInvoice\BuyerGstin;
use App\Support\HardwareFulfilment\HardwareFulfilmentActivityTimestamps;
use App\Support\HardwareFulfilment\HardwareWorkspaceTransitStatus;

final class HardwareFulfilmentOperationalClassifier
{
    public const START_FULFILMENT_BLOCKER = 'Isolated ingest requires a verified Box handoff payload. Desk does not invent one from the support order.';

    public function fromAwaiting(Order $order, ?CommerceOrder $commerce = null): HardwareFulfilmentOperationalRow
    {
        $commerce = $this->uniqueCommerce($order, $commerce);
        $reason = HardwareAwaitingFulfilmentClassifier::reason($order, $commerce);
        $paid = $order->isCashfreeVerified();
        $created = $order->created_at?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $source = $this->sourcePrefix((string) $order->order_id);
        $catalog = HardwareFulfilmentProductLines::resolve($commerce, $order);
        $presentation = $this->awaitingPresentation($reason, $order);

        return new HardwareFulfilmentOperationalRow(
            sourceId: (string) $order->order_id,
            orderDateIst: $created?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForOrder($order),
            customer: trim((string) ($order->customer_name ?? '')) ?: '—',
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== '' ? $catalog['quantity'] : '—',
            payment: $paid ? 'Paid' : 'Unpaid',
            fulfilmentStatus: 'None',
            serialStatus: $order->isSerialLocked() ? 'On support order' : 'Not allocated',
            invoiceStatus: 'None',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: $presentation['stage'],
            nextAction: $presentation['nextAction'],
            nextUrl: $presentation['nextUrl'],
            blocker: $presentation['blocker'],
            fulfilmentId: null,
            supportOrderId: (int) $order->id,
            hasFulfilment: false,
            source: $source,
            section: HardwareOperationsSection::fromStage($presentation['stage']),
            nextAnchor: null,
            mutatingAction: $presentation['mutatingAction'],
            packagePhotoRecorded: false,
            statusLabel: $presentation['statusLabel'],
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            productStatusLabel: $catalog['missing'] ? $this->missingProductLabel($reason) : null,
            isB2bCustomer: $this->isB2bCommerce($commerce),
        );
    }

    public function fromRin(Order $order, ?CommerceOrder $commerce = null): HardwareFulfilmentOperationalRow
    {
        $created = $order->created_at?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $paid = $order->isCashfreeVerified();
        $catalog = HardwareFulfilmentProductLines::resolve($commerce, $order);
        $reason = HardwareAwaitingFulfilmentReason::Rin;

        return new HardwareFulfilmentOperationalRow(
            sourceId: (string) $order->order_id,
            orderDateIst: $created?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForOrder($order),
            customer: trim((string) ($order->customer_name ?? '')) ?: '—',
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== '' ? $catalog['quantity'] : '—',
            payment: $paid ? 'Paid' : 'Unpaid',
            fulfilmentStatus: 'None',
            serialStatus: 'Not allocated',
            invoiceStatus: 'None',
            shipmentStatus: 'None',
            awbStatus: 'None',
            stage: HardwareFulfilmentOperationalStage::BlockedReview,
            nextAction: 'View',
            nextUrl: route('dashboard.orders.customer-360', $order),
            blocker: $reason->operatorNote(),
            fulfilmentId: null,
            supportOrderId: (int) $order->id,
            hasFulfilment: false,
            source: 'RIN',
            section: HardwareOperationsSection::Exceptions,
            nextAnchor: null,
            mutatingAction: false,
            packagePhotoRecorded: false,
            statusLabel: 'Blocked',
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            productStatusLabel: $catalog['missing'] ? $reason->label() : null,
            isB2bCustomer: $this->isB2bCommerce($commerce),
        );
    }

    private function missingProductLabel(HardwareAwaitingFulfilmentReason $reason): string
    {
        return match ($reason) {
            HardwareAwaitingFulfilmentReason::Hold => 'Owner HOLD / recovery authorization required',
            HardwareAwaitingFulfilmentReason::Blocked => 'Blocked until authorized',
            default => $reason->label(),
        };
    }

    public function fromFulfilment(HardwareFulfilment $fulfilment, HardwareShipmentReadiness $ready): HardwareFulfilmentOperationalRow
    {
        if ($fulfilment->state === HardwareFulfilmentState::CancelledHistoricalDuplicate) {
            return $this->cancelledHistoricalDuplicateRow($fulfilment);
        }

        if ($fulfilment->state === HardwareFulfilmentState::CancelledPreShipment) {
            return $this->cancelledPreShipmentRow($fulfilment, $ready);
        }

        if ($fulfilment->state === HardwareFulfilmentState::RtoReplacementClosed) {
            return $this->postRtoResolutionRow(
                $fulfilment,
                $ready,
                statusLabel: 'RTO Replacement Closed',
                fulfilmentStatus: 'RTO REPLACEMENT CLOSED',
                blocker: $this->postRtoReplacementBlocker($fulfilment),
            );
        }

        if ($fulfilment->state === HardwareFulfilmentState::RtoClosedNoReship) {
            return $this->postRtoResolutionRow(
                $fulfilment,
                $ready,
                statusLabel: 'RTO Closed — No Reship',
                fulfilmentStatus: 'RTO CLOSED — NO RESHIP',
                blocker: $this->postRtoNoReshipBlocker($fulfilment),
            );
        }

        $order = $fulfilment->commerceOrder;
        $date = $order?->ordered_at ?? $order?->paid_at ?? $fulfilment->ingested_at ?? $fulfilment->created_at;
        $ist = $date?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $fulfilment->loadMissing('supportOrder');
        $catalog = HardwareFulfilmentProductLines::resolve($order, $fulfilment->supportOrder);
        $sourceId = (string) $fulfilment->source_id;
        $ownerBlocked = HardwareFulfilmentEligibility::isFrozenForFulfilment($sourceId, $order)
            || HardwareFulfilmentEligibility::isHoldSourceId($sourceId)
            || HardwareFulfilmentEligibility::isBlockedUntilAuthorized($sourceId);
        $readinessBlocker = (! $ownerBlocked && $fulfilment->state === HardwareFulfilmentState::Ingested)
            ? HardwareFulfilmentEligibility::isolatedTargetBlocker($fulfilment, $order)
            : null;
        $mappingMissing = ! $ownerBlocked
            && $fulfilment->state !== HardwareFulfilmentState::Ingested
            && $this->missingSkuMap($fulfilment, $order);
        $unrecoverableProviderError = $this->providerRejectionIsUnrecoverable($ready, $ownerBlocked);

        [$stage, $nextAction, $anchor, $statusLabel] = $this->stageAndAction(
            $fulfilment,
            $ready,
            $ownerBlocked,
            $readinessBlocker,
            $mappingMissing,
        );
        $photoRecorded = $ready->packagePhotoRecorded();
        $section = HardwareOperationsSection::fromStage($stage, $unrecoverableProviderError);
        if ($unrecoverableProviderError) {
            $stage = HardwareFulfilmentOperationalStage::BlockedReview;
            $nextAction = 'View';
            $anchor = null;
            $section = HardwareOperationsSection::Exceptions;
            $statusLabel = 'Blocked';
        }

        $statusLabel = HardwareWorkspaceTransitStatus::resolve(
            currentLabel: $statusLabel,
            normalized: $ready->providerTrackNormalized,
            providerStatus: $ready->providerTrackStatus,
            lastScanActivity: $ready->lastScanActivity,
            edd: $ready->providerEddAt,
        );

        $nextUrl = route('inventory.hardware-fulfilments.show', $fulfilment);
        $mutating = ! $ownerBlocked
            && ! $unrecoverableProviderError
            && ! $mappingMissing
            && ! in_array($nextAction, ['Ready', 'View', 'Completed'], true);

        $blocker = $ownerBlocked
            ? 'Owner-blocked. Do not advance from this queue.'
            : ($mappingMissing
                ? HardwareAwaitingFulfilmentReason::ProductMappingRequired->operatorNote()
                : ($readinessBlocker ?: ($ready->providerRejection ?: ($ready->blockers[0] ?? null))));

        return new HardwareFulfilmentOperationalRow(
            sourceId: $sourceId,
            orderDateIst: $ist?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForFulfilment($fulfilment),
            customer: $ready->customer ?: '—',
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== ''
                ? $catalog['quantity']
                : ($ready->quantity !== null ? (string) $ready->quantity : '—'),
            payment: $ready->payment,
            fulfilmentStatus: $ready->isExternalShipping
                ? $this->externalFulfilmentStatusLabel($fulfilment)
                : strtoupper(str_replace('_', ' ', $fulfilment->state?->value ?? 'unknown')),
            serialStatus: $ready->serials !== [] ? implode(', ', $ready->serials) : 'Not allocated',
            invoiceStatus: $ready->invoice ?: 'None',
            shipmentStatus: $ready->status,
            awbStatus: $ready->awb ?: 'Not assigned',
            stage: $stage,
            nextAction: $nextAction,
            nextUrl: $nextUrl,
            blocker: $blocker,
            fulfilmentId: (int) $fulfilment->id,
            supportOrderId: $fulfilment->support_order_id !== null ? (int) $fulfilment->support_order_id : null,
            hasFulfilment: true,
            source: $this->sourcePrefix($sourceId),
            section: $section,
            nextAnchor: $anchor,
            mutatingAction: $mutating,
            packagePhotoRecorded: $photoRecorded,
            statusLabel: $statusLabel,
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            allocatedSerialNumbers: $ready->serials,
            expectedSerialQuantity: $ready->quantity,
            productStatusLabel: $catalog['missing']
                ? ($mappingMissing ? HardwareAwaitingFulfilmentReason::ProductMappingRequired->label() : 'Product data missing')
                : null,
            isB2bCustomer: $this->isB2bCommerce($order),
        );
    }

    private function isB2bCommerce(?CommerceOrder $commerce): bool
    {
        if ($commerce === null) {
            return false;
        }

        return BuyerGstin::isValid($commerce->buyer_gstin);
    }

    /**
     * @return array{stage: HardwareFulfilmentOperationalStage, nextAction: string, nextUrl: string, blocker: string, mutatingAction: bool, statusLabel: string}
     */
    private function awaitingPresentation(HardwareAwaitingFulfilmentReason $reason, Order $order): array
    {
        if ($reason === HardwareAwaitingFulfilmentReason::RecoveredCommerce) {
            return [
                'stage' => HardwareFulfilmentOperationalStage::AwaitingFulfilment,
                'nextAction' => 'Open Fulfilment',
                'nextUrl' => route('inventory.hardware-fulfilments.awaiting.action-dialog', $order),
                'blocker' => $reason->operatorNote(),
                'mutatingAction' => true,
                'statusLabel' => $reason->label(),
            ];
        }

        if ($reason === HardwareAwaitingFulfilmentReason::ReviewCandidate) {
            return [
                'stage' => HardwareFulfilmentOperationalStage::AwaitingFulfilment,
                'nextAction' => 'Review',
                'nextUrl' => route('dashboard.orders.customer-360', $order),
                'blocker' => self::START_FULFILMENT_BLOCKER,
                'mutatingAction' => false,
                'statusLabel' => 'Awaiting Fulfilment',
            ];
        }

        if ($reason === HardwareAwaitingFulfilmentReason::AwaitingHandoff) {
            return [
                'stage' => HardwareFulfilmentOperationalStage::AwaitingFulfilment,
                'nextAction' => 'View',
                'nextUrl' => route('dashboard.orders.customer-360', $order),
                'blocker' => $reason->operatorNote(),
                'mutatingAction' => false,
                'statusLabel' => $reason->label(),
            ];
        }

        return [
            'stage' => HardwareFulfilmentOperationalStage::BlockedReview,
            'nextAction' => 'View',
            'nextUrl' => route('dashboard.orders.customer-360', $order),
            'blocker' => $reason->operatorNote(),
            'mutatingAction' => false,
            'statusLabel' => match ($reason) {
                HardwareAwaitingFulfilmentReason::Hold => 'Owner HOLD / recovery authorization required',
                HardwareAwaitingFulfilmentReason::SplitTender,
                HardwareAwaitingFulfilmentReason::ProductMappingRequired => $reason->label(),
                HardwareAwaitingFulfilmentReason::Frozen => 'Frozen',
                default => 'Blocked',
            },
        ];
    }

    /**
     * @return array{0: HardwareFulfilmentOperationalStage, 1: string, 2: string|null, 3: string}
     */
    private function stageAndAction(
        HardwareFulfilment $fulfilment,
        HardwareShipmentReadiness $ready,
        bool $blocked,
        ?string $readinessBlocker = null,
        bool $mappingMissing = false,
    ): array {
        if ($blocked) {
            return [HardwareFulfilmentOperationalStage::BlockedReview, 'View', null, 'Blocked'];
        }

        if ($fulfilment->state === HardwareFulfilmentState::Ingested) {
            if ($readinessBlocker !== null) {
                return [HardwareFulfilmentOperationalStage::BlockedReview, 'View', null, 'Ingested'];
            }

            return [
                HardwareFulfilmentOperationalStage::AwaitingFulfilment,
                'Ready for Fulfilment',
                'hardware-mark-ready',
                'Ingested',
            ];
        }

        if (in_array($fulfilment->state, [HardwareFulfilmentState::Shipped, HardwareFulfilmentState::Synced], true)) {
            $track = $this->resolvedCourierTrack($ready);

            return [
                HardwareFulfilmentOperationalStage::Completed,
                'Ready',
                null,
                ($track !== null && $track->overridesReadyForPickup())
                    ? $track->workspaceStatusLabel()
                    : 'Completed',
            ];
        }

        if (! $this->allocationReady($ready)) {
            if ($mappingMissing) {
                return [
                    HardwareFulfilmentOperationalStage::BlockedReview,
                    'View',
                    null,
                    HardwareAwaitingFulfilmentReason::ProductMappingRequired->label(),
                ];
            }

            if (app(HardwarePostRtoActionEligibility::class)->isEligible($fulfilment)) {
                return [
                    HardwareFulfilmentOperationalStage::BlockedReview,
                    'Post-RTO Action',
                    'hardware-post-rto-actions',
                    'Post-RTO Pending',
                ];
            }

            $order = $fulfilment->commerceOrder;
            if ($order !== null && app(HardwarePhysicalStockCommitment::class)->isQuantityOnlyOrder($order)) {
                return [
                    HardwareFulfilmentOperationalStage::AwaitingSerial,
                    'Allocate Stock',
                    'hardware-quantity-allocate-form',
                    'Awaiting Stock',
                ];
            }

            return [HardwareFulfilmentOperationalStage::AwaitingSerial, 'Allocate Serial', 'hardware-serial-allocate-form', 'Awaiting Serial'];
        }

        if ($ready->invoice === null || $ready->invoice === '') {
            return [HardwareFulfilmentOperationalStage::AwaitingInvoice, 'Issue Invoice', 'hardware-invoice', 'Awaiting Invoice'];
        }

        if ($ready->isExternalShipping) {
            return $this->externalStageAndAction($fulfilment, $ready);
        }

        if (! $ready->alreadyCreated) {
            [$label, $anchor] = $this->shipmentPrepAction($ready);

            return [HardwareFulfilmentOperationalStage::ReadyForShipment, $label, $anchor, 'Ready for Shipment'];
        }

        if (! filled($ready->awb)) {
            if ($ready->canShipAndGenerateLabel) {
                return [HardwareFulfilmentOperationalStage::AwbPending, 'Ship & Generate Label', 'hardware-ship-and-label', 'AWB Pending'];
            }

            return [HardwareFulfilmentOperationalStage::AwbPending, 'Assign AWB', 'hardware-awb', 'AWB Pending'];
        }

        $track = $this->resolvedCourierTrack($ready);
        if ($track?->overridesReadyForPickup()) {
            return [
                $track->operationalStage(),
                'View',
                null,
                $track->workspaceStatusLabel(),
            ];
        }

        if ($ready->labelUrl === null) {
            $labelStatus = ShiprocketTrackingNormalizer::isPickupErrorLabel($ready->providerTrackStatus)
                ? 'Pickup Error'
                : 'Label Pending';

            if (filled($ready->awb)) {
                return [HardwareFulfilmentOperationalStage::LabelPackingPending, 'Generate Label', 'hardware-label', $labelStatus];
            }

            if ($ready->canShipAndGenerateLabel) {
                return [HardwareFulfilmentOperationalStage::LabelPackingPending, 'Ship & Generate Label', 'hardware-ship-and-label', $labelStatus];
            }

            return [HardwareFulfilmentOperationalStage::LabelPackingPending, 'Generate Label', 'hardware-label', $labelStatus];
        }

        if ($ready->pickupStatus === 'Not requested') {
            return [HardwareFulfilmentOperationalStage::PickupManifestPending, 'Request Pickup', 'hardware-manifest-pickup', 'Label generated'];
        }

        if ($ready->manifestStatus === 'Not generated') {
            return [HardwareFulfilmentOperationalStage::PickupManifestPending, 'Generate Manifest', 'hardware-manifest-pickup', 'Pickup Requested'];
        }

        if ($ready->readyForPickup) {
            return [HardwareFulfilmentOperationalStage::ReadyForPickup, 'Ready', 'hardware-manifest-pickup', 'Ready for Pickup'];
        }

        if ($ready->alreadyCreated && filled($ready->awb)) {
            return [HardwareFulfilmentOperationalStage::PickupManifestPending, 'Ready', 'hardware-manifest-pickup', 'Ready for Pickup'];
        }

        return [HardwareFulfilmentOperationalStage::ShipmentCreated, 'View', null, 'Shipment Created'];
    }

    /**
     * Cached courier options do not keep the operator on Select Courier
     * after a valid selection already permits create/reconcile.
     *
     * @return array{0: string, 1: string}
     */
    /**
     * @return array{0: HardwareFulfilmentOperationalStage, 1: string, 2: ?string, 3: string}
     */
    private function externalFulfilmentStatusLabel(HardwareFulfilment $fulfilment): string
    {
        return match ($fulfilment->state) {
            HardwareFulfilmentState::ShipmentCreated => 'EXTERNAL SHIPMENT RECORDED',
            HardwareFulfilmentState::AwbAssigned => 'EXTERNAL AWB ASSIGNED',
            HardwareFulfilmentState::Shipped,
            HardwareFulfilmentState::Synced => 'EXTERNAL SHIPPED',
            default => 'EXTERNAL '.strtoupper(str_replace('_', ' ', $fulfilment->state?->value ?? 'unknown')),
        };
    }

    private function externalStageAndAction(
        HardwareFulfilment $fulfilment,
        HardwareShipmentReadiness $ready,
    ): array {
        if (in_array($fulfilment->state, [HardwareFulfilmentState::Shipped, HardwareFulfilmentState::Synced], true)) {
            return [HardwareFulfilmentOperationalStage::Completed, 'Completed', null, 'External — Shipped'];
        }

        if ($ready->canRecordExternalShipment) {
            return [
                HardwareFulfilmentOperationalStage::ReadyForShipment,
                'Record External Shipment',
                'hardware-external-shipment',
                'External — Awaiting Shipment',
            ];
        }

        if ($ready->canExternalDispatch) {
            return [
                HardwareFulfilmentOperationalStage::ReadyForPickup,
                'Mark Dispatched',
                'hardware-external-dispatch',
                'External — Ready to Dispatch',
            ];
        }

        return [
            HardwareFulfilmentOperationalStage::ReadyForShipment,
            'Start Shipment',
            'hardware-external-shipment',
            'External — Awaiting Shipment',
        ];
    }

    private function resolvedCourierTrack(HardwareShipmentReadiness $ready): ?ShiprocketTrackNormalized
    {
        if (! filled($ready->awb)) {
            return null;
        }

        return ShiprocketTrackingNormalizer::freshest(
            $ready->providerTrackNormalized,
            $ready->providerTrackStatus,
            $ready->lastScanActivity,
        );
    }

    private function shipmentPrepAction(HardwareShipmentReadiness $ready): array
    {
        if ($ready->canAttachMeasuredParcel) {
            return ['Enter Package Dimensions', 'hardware-parcel-measure'];
        }

        if ($ready->canShipAndGenerateLabel) {
            return ['Ship & Generate Label', 'hardware-ship-and-label'];
        }

        if ($ready->canConfirmRecommendedCourier) {
            return ['Confirm Recommended Courier', 'hardware-courier-confirm'];
        }

        if ($ready->canCreate) {
            return [$ready->actionLabel, 'hardware-shipment-create'];
        }

        if ($ready->canSelectCourier && $ready->selectedCourierId === null) {
            return ['Select Courier', 'hardware-courier'];
        }

        if ($ready->canFetchCourierOptions && $ready->selectedCourierId === null) {
            return ['Get Courier Options', 'hardware-courier'];
        }

        return [$ready->actionLabel, 'hardware-shipment-create'];
    }

    /**
     * An unbound local provider_rejected row is historical evidence, not a
     * permanent Blocked state, when create/courier/parcel retry is still open.
     */
    private function providerRejectionIsUnrecoverable(HardwareShipmentReadiness $ready, bool $ownerBlocked): bool
    {
        if ($ownerBlocked || $ready->alreadyCreated || ! filled($ready->providerRejection)) {
            return false;
        }

        if ($ready->canCreate
            || $ready->canFetchCourierOptions
            || $ready->canSelectCourier
            || $ready->canAttachMeasuredParcel) {
            return false;
        }

        if ($ready->serials === [] || $ready->invoice === null || $ready->invoice === '') {
            return false;
        }

        return true;
    }

    private function allocationReady(HardwareShipmentReadiness $ready): bool
    {
        return $ready->serials !== [] || $ready->stockCommitted;
    }

    private function stockCommitted(HardwareFulfilment $fulfilment, ?CommerceOrder $order): bool
    {
        if ($order === null) {
            return false;
        }

        return app(HardwarePhysicalStockCommitment::class)->isStockCommitted($fulfilment, $order);
    }

    private function missingSkuMap(HardwareFulfilment $fulfilment, ?CommerceOrder $order): bool
    {
        if ($order === null) {
            return false;
        }

        $order->loadMissing('items');
        $maps = app(HardwareSkuMapService::class);
        foreach ($order->items as $item) {
            if (! HardwareFulfilmentEligibility::isPhysicalCommerceItem($item)) {
                continue;
            }

            $modelId = $item->model_id !== null ? (int) $item->model_id : null;
            if ($maps->findProduct($fulfilment->channel, $modelId) === null) {
                return true;
            }
        }

        return false;
    }

    private function uniqueCommerce(Order $order, ?CommerceOrder $commerce): ?CommerceOrder
    {
        if ($commerce !== null) {
            $commerce->loadMissing('items');

            return $commerce;
        }

        $sourceId = strtoupper(trim((string) $order->order_id));
        $matches = CommerceOrder::query()
            ->with('items')
            ->where(function ($query) use ($order, $sourceId): void {
                $query->where('support_order_id', $order->id)
                    ->orWhereRaw('UPPER(source_id) = ?', [$sourceId]);
            })
            ->get()
            ->unique('id')
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /**
     * @param  array{lines?: list<array{sku?: string}>}  $catalog
     */
    private function presentedSku(array $catalog): string
    {
        $sku = trim((string) ($catalog['lines'][0]['sku'] ?? ''));

        return $sku !== '' ? $sku : '—';
    }

    private function sourcePrefix(string $sourceId): string
    {
        $normalized = strtoupper(trim($sourceId));
        if (str_starts_with($normalized, 'RIN')) {
            return 'RIN';
        }

        if (str_starts_with($normalized, 'RDP')) {
            return 'RDP';
        }

        return 'RDE';
    }

    private function cancelledPreShipmentRow(
        HardwareFulfilment $fulfilment,
        HardwareShipmentReadiness $ready,
    ): HardwareFulfilmentOperationalRow {
        $order = $fulfilment->commerceOrder;
        $date = $order?->ordered_at ?? $fulfilment->ingested_at ?? $fulfilment->created_at;
        $ist = $date?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $catalog = HardwareFulfilmentProductLines::resolve($order, $fulfilment->supportOrder);

        return new HardwareFulfilmentOperationalRow(
            sourceId: (string) $fulfilment->source_id,
            orderDateIst: $ist?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForFulfilment($fulfilment),
            customer: $ready->customer ?: ($order?->customer_name ?: '—'),
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== ''
                ? $catalog['quantity']
                : ($ready->quantity !== null ? (string) $ready->quantity : '—'),
            payment: $ready->payment,
            fulfilmentStatus: 'CANCELLED PRE SHIPMENT',
            serialStatus: 'Released',
            invoiceStatus: $ready->invoice ?: 'None',
            shipmentStatus: 'Cancelled (Pre-Pickup)',
            awbStatus: $ready->awb ?: 'Not assigned',
            stage: HardwareFulfilmentOperationalStage::BlockedReview,
            nextAction: 'View',
            nextUrl: route('inventory.hardware-fulfilments.show', $fulfilment),
            blocker: 'Cancelled before pickup — ready for refund / Radium Money',
            fulfilmentId: (int) $fulfilment->id,
            supportOrderId: $fulfilment->support_order_id !== null ? (int) $fulfilment->support_order_id : null,
            hasFulfilment: true,
            source: $this->sourcePrefix((string) $fulfilment->source_id),
            section: HardwareOperationsSection::Exceptions,
            nextAnchor: null,
            mutatingAction: false,
            packagePhotoRecorded: $ready->packagePhotoRecorded(),
            statusLabel: 'Cancelled before pickup',
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            allocatedSerialNumbers: [],
            expectedSerialQuantity: $ready->quantity,
            productStatusLabel: $catalog['missing'] ? 'Product data missing' : null,
            isB2bCustomer: $this->isB2bCommerce($order),
        );
    }

    private function cancelledHistoricalDuplicateRow(HardwareFulfilment $fulfilment): HardwareFulfilmentOperationalRow
    {
        $order = $fulfilment->commerceOrder;
        $date = $order?->ordered_at ?? $fulfilment->ingested_at ?? $fulfilment->created_at;
        $ist = $date?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $catalog = HardwareFulfilmentProductLines::resolve($order, $fulfilment->supportOrder);

        return new HardwareFulfilmentOperationalRow(
            sourceId: (string) $fulfilment->source_id,
            orderDateIst: $ist?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForFulfilment($fulfilment),
            customer: $order?->customer_name ?: '—',
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== '' ? $catalog['quantity'] : '—',
            payment: 'Paid',
            fulfilmentStatus: 'CANCELLED HISTORICAL DUPLICATE',
            serialStatus: 'Released',
            invoiceStatus: $fulfilment->statutoryInvoice?->invoice_number ?: 'None',
            shipmentStatus: 'Preserved',
            awbStatus: 'Not assigned',
            stage: HardwareFulfilmentOperationalStage::BlockedReview,
            nextAction: 'View',
            nextUrl: route('inventory.hardware-fulfilments.show', $fulfilment),
            blocker: 'Historical duplicate Desk fulfilment cancelled. Shipment evidence preserved.',
            fulfilmentId: (int) $fulfilment->id,
            supportOrderId: $fulfilment->support_order_id !== null ? (int) $fulfilment->support_order_id : null,
            hasFulfilment: true,
            source: $this->sourcePrefix((string) $fulfilment->source_id),
            section: HardwareOperationsSection::Exceptions,
            nextAnchor: null,
            mutatingAction: false,
            packagePhotoRecorded: false,
            statusLabel: 'Cancelled historical duplicate',
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            allocatedSerialNumbers: [],
            expectedSerialQuantity: null,
            productStatusLabel: null,
            isB2bCustomer: $this->isB2bCommerce($order),
        );
    }

    private function postRtoResolutionRow(
        HardwareFulfilment $fulfilment,
        HardwareShipmentReadiness $ready,
        string $statusLabel,
        string $fulfilmentStatus,
        string $blocker,
    ): HardwareFulfilmentOperationalRow {
        $order = $fulfilment->commerceOrder;
        $date = $order?->ordered_at ?? $fulfilment->ingested_at ?? $fulfilment->created_at;
        $ist = $date?->copy()->timezone(HardwareFulfilmentEligibility::CUTOFF_TIMEZONE);
        $catalog = HardwareFulfilmentProductLines::resolve($order, $fulfilment->supportOrder);
        $replacementSerial = trim((string) ($fulfilment->metadata['replacement_serial'] ?? ''));
        $serialStatus = $replacementSerial !== ''
            ? $replacementSerial
            : ($ready->serials !== [] ? implode(', ', $ready->serials) : 'Not allocated');

        return new HardwareFulfilmentOperationalRow(
            sourceId: (string) $fulfilment->source_id,
            orderDateIst: $ist?->format('Y-m-d H:i') ?? '—',
            lastActionDateIst: HardwareFulfilmentActivityTimestamps::lastActionIstForFulfilment($fulfilment),
            customer: $ready->customer ?: ($order?->customer_name ?: '—'),
            product: $catalog['compact'],
            sku: $this->presentedSku($catalog),
            quantity: $catalog['quantity'] !== ''
                ? $catalog['quantity']
                : ($ready->quantity !== null ? (string) $ready->quantity : '—'),
            payment: $ready->payment,
            fulfilmentStatus: $fulfilmentStatus,
            serialStatus: $serialStatus,
            invoiceStatus: $ready->invoice ?: 'None',
            shipmentStatus: $ready->status,
            awbStatus: $ready->awb ?: 'Not assigned',
            stage: HardwareFulfilmentOperationalStage::Completed,
            nextAction: 'View',
            nextUrl: route('inventory.hardware-fulfilments.show', $fulfilment),
            blocker: $blocker,
            fulfilmentId: (int) $fulfilment->id,
            supportOrderId: $fulfilment->support_order_id !== null ? (int) $fulfilment->support_order_id : null,
            hasFulfilment: true,
            source: $this->sourcePrefix((string) $fulfilment->source_id),
            section: HardwareOperationsSection::fromStage(HardwareFulfilmentOperationalStage::Completed),
            nextAnchor: null,
            mutatingAction: false,
            packagePhotoRecorded: $ready->packagePhotoRecorded(),
            statusLabel: $statusLabel,
            productLines: $catalog['lines'],
            productMissing: $catalog['missing'],
            allocatedSerialNumbers: $ready->serials,
            expectedSerialQuantity: $ready->quantity,
            productStatusLabel: null,
            isB2bCustomer: $this->isB2bCommerce($order),
        );
    }

    private function postRtoReplacementBlocker(HardwareFulfilment $fulfilment): string
    {
        $parts = ['Post-RTO replacement serial recorded and fulfilment closed out of Needs Action.'];
        $serial = trim((string) ($fulfilment->metadata['replacement_serial'] ?? ''));
        if ($serial !== '') {
            $parts[] = 'Replacement serial: '.$serial.'.';
        }
        $note = trim((string) ($fulfilment->metadata['replacement_note'] ?? ''));
        if ($note !== '') {
            $parts[] = $note;
        }

        return implode(' ', $parts);
    }

    private function postRtoNoReshipBlocker(HardwareFulfilment $fulfilment): string
    {
        $reason = trim((string) ($fulfilment->metadata['close_reason'] ?? ''));

        return $reason !== ''
            ? 'Closed without reship: '.$reason
            : 'Closed without reship. Stock unchanged.';
    }
}
