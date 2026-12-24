<?php

namespace App\Services\HardwareFulfilment\Data;

use App\Enums\HardwareAwaitingFulfilmentReason;
use App\Enums\HardwareDashboardQueue;
use App\Enums\HardwareFulfilmentOperationalStage;
use App\Enums\HardwareOperationsSection;
use App\Enums\HardwareWorkspaceFilter;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Support\AppDateFormatter;
use App\Support\HardwareFulfilment\HardwareAllocatedSerialDisplay;
use App\Support\HardwareFulfilment\HardwareWorkspaceSerialDisplay;
use Illuminate\Support\Carbon;

final class HardwareFulfilmentOperationalRow
{
    public function __construct(
        public readonly string $sourceId,
        public readonly string $orderDateIst,
        public readonly string $lastActionDateIst,
        public readonly string $customer,
        public readonly string $product,
        public readonly string $sku,
        public readonly string $quantity,
        public readonly string $payment,
        public readonly string $fulfilmentStatus,
        public readonly string $serialStatus,
        public readonly string $invoiceStatus,
        public readonly string $shipmentStatus,
        public readonly string $awbStatus,
        public readonly HardwareFulfilmentOperationalStage $stage,
        public readonly string $nextAction,
        public readonly ?string $nextUrl,
        public readonly ?string $blocker,
        public readonly ?int $fulfilmentId,
        public readonly ?int $supportOrderId,
        public readonly bool $hasFulfilment,
        public readonly string $source = 'RDE',
        public readonly HardwareOperationsSection $section = HardwareOperationsSection::NeedsFulfilment,
        public readonly ?string $nextAnchor = null,
        public readonly bool $mutatingAction = false,
        public readonly bool $packagePhotoRecorded = false,
        public readonly ?string $statusLabel = null,
        /** @var list<array{label: string, short_label?: string, sku?: string, qty: ?int}> */
        public readonly array $productLines = [],
        public readonly bool $productMissing = false,
        /** @var list<string> */
        public readonly array $allocatedSerialNumbers = [],
        public readonly ?int $expectedSerialQuantity = null,
        public readonly ?string $productStatusLabel = null,
        public readonly bool $isB2bCustomer = false,
    ) {}

    public function isShippedWorkspaceItem(): bool
    {
        return $this->stage === HardwareFulfilmentOperationalStage::Completed;
    }

    public function isProductMappingRequired(): bool
    {
        if ($this->statusLabel === HardwareAwaitingFulfilmentReason::ProductMappingRequired->label()) {
            return true;
        }

        return $this->source === 'RIN' && ! $this->hasFulfilment;
    }

    public function isCompletedPresentation(): bool
    {
        return $this->stage === HardwareFulfilmentOperationalStage::Delivered
            || $this->stage === HardwareFulfilmentOperationalStage::Completed;
    }

    public function matchesWorkspaceFilter(HardwareWorkspaceFilter $filter): bool
    {
        return match ($filter) {
            HardwareWorkspaceFilter::All => true,
            HardwareWorkspaceFilter::NeedsAction => $this->isProductMappingRequired()
                || $this->stage === HardwareFulfilmentOperationalStage::AwaitingSerial
                || $this->stage === HardwareFulfilmentOperationalStage::AwaitingInvoice
                || $this->stage === HardwareFulfilmentOperationalStage::ReadyForShipment
                || $this->stage === HardwareFulfilmentOperationalStage::AwbPending,
            HardwareWorkspaceFilter::MappingRequired => $this->isProductMappingRequired(),
            HardwareWorkspaceFilter::AwaitingSerial => $this->stage === HardwareFulfilmentOperationalStage::AwaitingSerial,
            HardwareWorkspaceFilter::AwbPending => $this->stage === HardwareFulfilmentOperationalStage::AwbPending,
            HardwareWorkspaceFilter::Shipping => in_array($this->stage, [
                HardwareFulfilmentOperationalStage::LabelPackingPending,
                HardwareFulfilmentOperationalStage::PickupManifestPending,
                HardwareFulfilmentOperationalStage::ReadyForPickup,
                HardwareFulfilmentOperationalStage::OutForPickup,
                HardwareFulfilmentOperationalStage::PickedUp,
                HardwareFulfilmentOperationalStage::InTransit,
            ], true),
            HardwareWorkspaceFilter::OutForPickup => $this->stage === HardwareFulfilmentOperationalStage::OutForPickup,
            HardwareWorkspaceFilter::ReadyForPickup => $this->stage === HardwareFulfilmentOperationalStage::ReadyForPickup,
            HardwareWorkspaceFilter::InTransit => $this->stage === HardwareFulfilmentOperationalStage::InTransit,
            HardwareWorkspaceFilter::PickedUp => $this->stage === HardwareFulfilmentOperationalStage::PickedUp,
            HardwareWorkspaceFilter::Completed, HardwareWorkspaceFilter::Delivered => $this->isCompletedPresentation(),
            HardwareWorkspaceFilter::Review => false,
            HardwareWorkspaceFilter::Ready => $this->dashboardQueue() === HardwareDashboardQueue::Ready
                && $this->stage !== HardwareFulfilmentOperationalStage::AwaitingFulfilment,
            HardwareWorkspaceFilter::Exceptions => $this->dashboardQueue() === HardwareDashboardQueue::Exceptions,
            HardwareWorkspaceFilter::Pickup => $this->dashboardQueue() === HardwareDashboardQueue::Pickup,
            HardwareWorkspaceFilter::Scheduled => $this->stage === HardwareFulfilmentOperationalStage::AwaitingFulfilment,
        };
    }

    public function operatorStatus(): string
    {
        return $this->statusLabel ?? $this->stage->label();
    }

    public function dashboardQueue(): HardwareDashboardQueue
    {
        return HardwareDashboardQueue::fromStage($this->stage, $this->packagePhotoRecorded);
    }

    public function orderDateDisplay(): string
    {
        return $this->formatIstDisplay($this->orderDateIst, 'd M · g:i A');
    }

    public function orderDateDisplayCompact(): string
    {
        return $this->formatIstDisplay($this->orderDateIst, 'd M g:i A');
    }

    public function lastActionDateDisplay(): string
    {
        return $this->formatIstDisplay($this->lastActionDateIst, 'd M · g:i A');
    }

    public function lastActionDateDisplayCompact(): string
    {
        return $this->formatIstDisplay($this->lastActionDateIst, 'd M g:i A');
    }

    public function orderDateTitle(): string
    {
        return $this->formatIstTitle($this->orderDateIst);
    }

    public function lastActionDateTitle(): string
    {
        return $this->formatIstTitle($this->lastActionDateIst);
    }

    public function compactTimelineDisplay(): string
    {
        $order = $this->parseIst($this->orderDateIst);
        $last = $this->parseIst($this->lastActionDateIst);

        if ($order === null) {
            return '—';
        }

        $range = AppDateFormatter::gridTimelineRange($order, $last ?? $order);

        return $range ?? '—';
    }

    public function compactTimelineTitle(): string
    {
        $orderTitle = $this->orderDateTitle();
        $lastTitle = $this->lastActionDateTitle();

        if ($orderTitle === '—' && $lastTitle === '—') {
            return '—';
        }

        return 'Order: '.$orderTitle.' · Last action: '.$lastTitle;
    }

    public function serialStatusLabel(): string
    {
        if ($this->allocatedSerials() !== []) {
            return $this->serialDisplay();
        }

        if ($this->serialStatus === 'On support order') {
            return 'On support order';
        }

        return 'Awaiting allocation';
    }

    public function fulfilmentStatusLabel(): string
    {
        return $this->operatorStatus();
    }

    /**
     * @return list<string>
     */
    public function allocatedSerials(): array
    {
        $serials = HardwareAllocatedSerialDisplay::normalize($this->allocatedSerialNumbers);
        if ($serials !== []) {
            return $serials;
        }

        $raw = trim($this->serialStatus);
        if ($raw === '' || in_array($raw, ['Not allocated', 'None', 'On support order', '—'], true)) {
            return [];
        }

        return HardwareAllocatedSerialDisplay::normalize(array_map('trim', explode(',', $raw)));
    }

    public function serialDisplay(): string
    {
        return HardwareAllocatedSerialDisplay::compact($this->allocatedSerials(), $this->expectedSerialQuantity);
    }

    public function workspaceSerialGridDisplay(): string
    {
        $serials = $this->allocatedSerials();
        $count = count($serials);

        if ($count === 0) {
            return '—';
        }

        $expected = $this->expectedSerialQuantity;
        if ($expected !== null && $expected > 0 && $count !== $expected) {
            return $this->serialDisplay();
        }

        $first = HardwareWorkspaceSerialDisplay::gridCompact($serials[0]);

        if ($count === 1) {
            return $first;
        }

        return $first.' +'.($count - 1);
    }

    public function serialsComplete(): bool
    {
        return HardwareAllocatedSerialDisplay::isComplete(
            $this->allocatedSerials(),
            $this->expectedSerialQuantity,
        );
    }

    public function productDisplay(): string
    {
        if ($this->productMissing) {
            $label = trim((string) $this->productStatusLabel);

            return $label !== '' ? $label : 'Product data missing';
        }

        $first = $this->productLines[0] ?? null;
        if (is_array($first)) {
            $primary = trim((string) ($first['primary'] ?? ''));
            if ($primary !== '') {
                return $primary;
            }
        }

        $product = trim($this->product);

        return $product !== '' ? $product : 'Product data missing';
    }

    /**
     * @return list<array{label: string, qty: ?int}>
     */
    public function productDetails(): array
    {
        return $this->productLines;
    }

    public function productHasMore(): bool
    {
        return count($this->productLines) > 1;
    }

    public function productExceptionAction(): ?string
    {
        if (! $this->productMissing) {
            return null;
        }

        if ($this->nextAction !== '' && $this->nextAction !== 'Review') {
            return $this->nextAction;
        }

        return $this->hasFulfilment ? 'Fix order' : 'View';
    }

    public function openOrderUrl(): ?string
    {
        if ($this->supportOrderId === null) {
            return null;
        }

        return route('orders.show', $this->supportOrderId);
    }

    public function customer360Url(): ?string
    {
        if ($this->supportOrderId === null) {
            return null;
        }

        return route('dashboard.orders.customer-360', $this->supportOrderId);
    }

    public function fulfilmentUrl(): ?string
    {
        if ($this->fulfilmentId === null) {
            return null;
        }

        return route('inventory.hardware-fulfilments.show', $this->fulfilmentId);
    }

    public function primaryUrl(): ?string
    {
        if ($this->mutatingAction && $this->nextUrl !== null) {
            return $this->nextAnchor !== null && $this->nextAnchor !== ''
                ? $this->nextUrl.'#'.$this->nextAnchor
                : $this->nextUrl;
        }

        if ($this->nextUrl === null) {
            return $this->customer360Url();
        }

        if ($this->nextAnchor !== null && $this->nextAnchor !== '') {
            return $this->nextUrl.'#'.$this->nextAnchor;
        }

        return $this->nextUrl;
    }

    public function awaitingActionDialogUrl(): ?string
    {
        if ($this->nextAction !== 'Open Fulfilment' || $this->supportOrderId === null) {
            return null;
        }

        return route('inventory.hardware-fulfilments.awaiting.action-dialog', $this->supportOrderId);
    }

    private function formatIstDisplay(string $raw, string $format): string
    {
        $parsed = $this->parseIst($raw);
        if ($parsed === null) {
            return '—';
        }

        return $parsed->format($format);
    }

    private function formatIstTitle(string $raw): string
    {
        $parsed = $this->parseIst($raw);

        return $parsed !== null
            ? $parsed->format('Y-m-d H:i').' IST'
            : '—';
    }

    private function parseIst(string $raw): ?Carbon
    {
        $raw = trim($raw);
        if ($raw === '' || $raw === '—') {
            return null;
        }

        try {
            $parsed = Carbon::createFromFormat(
                'Y-m-d H:i',
                $raw,
                HardwareFulfilmentEligibility::CUTOFF_TIMEZONE,
            );
        } catch (\Throwable) {
            return null;
        }

        return $parsed instanceof Carbon ? $parsed : null;
    }
}
