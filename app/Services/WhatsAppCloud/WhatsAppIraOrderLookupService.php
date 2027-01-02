<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\WhatsAppTemplate;
use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\WhatsAppTemplateDispatch;
use App\Support\BusinessOrderId;

class WhatsAppIraOrderLookupService
{
    private const ORDER_ID_PATTERN = '/\b(RDS|RBP|RB|RDP|RN|RNP|RDE|RIN|RBX)\d{3,}\b/i';

    private const TRACKING_AWB_PATTERN = '/\b(\d{12,16})\b/';

    /** @var list<string> */
    private const HARDWARE_DISPATCH_PHRASES = [
        'when send my device',
        'when will my device ship',
        'show my order details',
        'dispatch status',
        'kab ship hoga',
        'kab milega',
        'device kab aayega',
        'order status',
        'tracking status',
    ];

    /** @var list<string> */
    private const ESCALATION_KEYWORDS = [
        'refund',
        'cancel',
        'fraud',
        'complaint',
        'legal',
        'police',
        'damaged',
        'broken',
        'defective',
        'wrong',
        'exchange',
        'return',
        'not working',
        'issue',
        'problem',
    ];

    public function __construct(
        private readonly WhatsAppIraPhoneOwnership $ownership,
    ) {}

    public function extractOrderId(string $body): ?string
    {
        if (preg_match(self::ORDER_ID_PATTERN, $body, $matches) !== 1) {
            return null;
        }

        $parsed = BusinessOrderId::parse($matches[0]);

        return $parsed['id'] ?? strtoupper($matches[0]);
    }

    public function containsEscalationKeyword(string $normalizedBody): bool
    {
        foreach (self::ESCALATION_KEYWORDS as $keyword) {
            if (str_contains($normalizedBody, $keyword)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return null|array{reply: string}
     */
    public function lookup(string $body, string $normalizedBody, string $waId): ?array
    {
        $awb = $this->extractTrackingAwb($body);
        if ($awb !== null) {
            $byAwb = $this->lookupByAwb($awb, $waId);
            if ($byAwb !== null) {
                return $byAwb;
            }
        }

        if ($this->isHardwareDispatchQuery($normalizedBody)) {
            $dispatch = $this->lookupLatestHardwareDispatch($waId, $normalizedBody);
            if ($dispatch !== null) {
                return $dispatch;
            }
        }

        $orderId = $this->extractOrderId($body);
        if ($orderId === null) {
            return null;
        }

        if ($this->containsEscalationKeyword($normalizedBody)) {
            return null;
        }

        $deskOrder = Order::query()->where('order_id', $orderId)->first();
        $commerce = CommerceOrder::query()
            ->where(function ($query) use ($orderId): void {
                $query->where('source_id', $orderId)
                    ->orWhere('order_no', $orderId)
                    ->orWhere('source_order_id', $orderId);
            })
            ->orderByDesc('id')
            ->first();

        if ($deskOrder === null && $commerce === null) {
            return null;
        }

        if ($deskOrder !== null && ! $this->ownership->senderOwnsDeskOrder($waId, $deskOrder)) {
            return null;
        }

        if ($commerce !== null && $deskOrder === null && ! $this->ownership->senderOwnsCommerceOrder($waId, $commerce)) {
            return null;
        }

        if ($commerce !== null && $deskOrder !== null && ! $this->ownership->senderOwnsCommerceOrder($waId, $commerce)
            && ! $this->ownership->senderOwnsDeskOrder($waId, $deskOrder)) {
            return null;
        }

        if ($this->isSensitiveTerminalState($deskOrder, $commerce)) {
            return null;
        }

        if ($deskOrder !== null && $this->isRdServiceOrder($deskOrder)) {
            return ['reply' => $this->rdReply($deskOrder)];
        }

        if ($commerce !== null) {
            $hardwareReply = $this->hardwareReply($commerce);
            if ($hardwareReply !== null) {
                return ['reply' => $hardwareReply];
            }
        }

        return null;
    }

    private function isRdServiceOrder(Order $order): bool
    {
        $parsed = BusinessOrderId::parse((string) $order->order_id);
        if ($parsed === null) {
            return str_starts_with(strtoupper((string) $order->order_id), 'RD');
        }

        return ($parsed['hardware'] ?? true) === false;
    }

    private function rdReply(Order $order): string
    {
        $orderId = (string) $order->order_id;
        $reference = trim((string) ($order->transaction_id ?? ''));
        $serial = trim((string) ($order->serial_number ?? ''));
        $completed = $reference !== '' && ! $order->isAlreadyWhitelistedRef();

        if ($completed) {
            return 'Hi, your Service for '.$orderId.' is already active. We\'ve also sent the driver guide. Are you facing any issue while using the device? Please let us know, we\'ll be happy to help you.';
        }

        $reply = 'Hi, we\'ve received your order '.$orderId.' and your Service is currently in process. You\'ll get the confirmation and driver guide shortly. Let us know if you need any help.';
        if ($serial === '') {
            $reply .= ' If you can, please share your device serial number here so we can process it faster.';
        }

        return $reply;
    }

    private function hardwareReply(CommerceOrder $commerce): ?string
    {
        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()
            ->where('commerce_order_id', $commerce->id)
            ->orderByDesc('id')
            ->first();

        return $this->formatHardwareShipmentReply($commerce, $shipment);
    }

    /**
     * @return null|array{reply: string}
     */
    private function lookupByAwb(string $awb, string $waId): ?array
    {
        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()->where('awb', $awb)->orderByDesc('id')->first();
        if ($shipment === null) {
            return null;
        }

        $commerce = CommerceOrder::query()->find($shipment->commerce_order_id);
        if ($commerce === null || ! $this->ownership->senderOwnsCommerceOrder($waId, $commerce)) {
            return null;
        }

        if ($this->isSensitiveTerminalState(null, $commerce)) {
            return null;
        }

        $reply = $this->formatHardwareShipmentReply($commerce, $shipment, preferAwb: $awb);
        if ($reply === null) {
            return null;
        }

        return ['reply' => $reply];
    }

    /**
     * @return null|array{reply: string}
     */
    private function lookupLatestHardwareDispatch(string $waId, string $normalizedBody): ?array
    {
        if ($this->containsEscalationKeyword($normalizedBody)) {
            return null;
        }

        $variants = $this->ownership->expandPhoneScope($this->ownership->ownedPhoneVariants($waId));
        if ($variants === []) {
            return null;
        }

        $commerce = CommerceOrder::query()
            ->whereIn('customer_phone', $variants)
            ->where(function ($query): void {
                $query->where('source_id', 'like', 'RBP%')
                    ->orWhere('source_id', 'like', 'RDP%')
                    ->orWhere('order_no', 'like', 'RBP%')
                    ->orWhere('order_no', 'like', 'RDP%');
            })
            ->orderByDesc('received_at')
            ->orderByDesc('id')
            ->first();

        if ($commerce === null || ! $this->ownership->senderOwnsCommerceOrder($waId, $commerce)) {
            return null;
        }

        if ($this->isSensitiveTerminalState(null, $commerce)) {
            return null;
        }

        /** @var Shipment|null $shipment */
        $shipment = Shipment::query()
            ->where('commerce_order_id', $commerce->id)
            ->orderByDesc('id')
            ->first();

        $reply = $this->formatHardwareShipmentReply($commerce, $shipment);
        if ($reply === null) {
            $reply = $this->formatHardwareProcessingReply($commerce);
        }

        return $reply === null ? null : ['reply' => $reply];
    }

    public function extractTrackingAwb(string $body): ?string
    {
        if (preg_match(self::TRACKING_AWB_PATTERN, $body, $matches) !== 1) {
            return null;
        }

        $awb = trim($matches[1]);

        return strlen($awb) >= 12 && strlen($awb) <= 16 ? $awb : null;
    }

    public function isHardwareDispatchQuery(string $normalizedBody): bool
    {
        foreach (self::HARDWARE_DISPATCH_PHRASES as $phrase) {
            if (str_contains($normalizedBody, $phrase)) {
                return true;
            }
        }

        return false;
    }

    private function formatHardwareProcessingReply(CommerceOrder $commerce): ?string
    {
        $orderId = (string) ($commerce->source_id ?: $commerce->order_no);
        if (! $this->isHardwareOrderId($orderId)) {
            return null;
        }

        /** @var HardwareFulfilment|null $fulfilment */
        $fulfilment = HardwareFulfilment::query()
            ->where('commerce_order_id', $commerce->id)
            ->orderByDesc('id')
            ->first();

        $stateLabel = 'being packed and prepared for dispatch';
        if ($fulfilment !== null) {
            $state = (string) ($fulfilment->state?->value ?? '');
            if (in_array($state, ['shipment_created', 'awb_assigned'], true)) {
                $stateLabel = 'packed and awaiting courier pickup';
            } elseif (in_array($state, ['serials_allocated', 'invoice_issued', 'ready_for_fulfilment'], true)) {
                $stateLabel = 'being processed in our warehouse';
            }
        }

        return 'Hi, your hardware order '.$orderId.' is '.$stateLabel.'. We\'ll share live tracking details as soon as it ships.';
    }

    private function formatHardwareShipmentReply(CommerceOrder $commerce, ?Shipment $shipment, ?string $preferAwb = null): ?string
    {
        $orderId = (string) ($commerce->source_id ?: $commerce->order_no);
        if (! $this->isHardwareOrderId($orderId)) {
            return null;
        }

        if ($shipment === null) {
            return null;
        }

        $awb = trim((string) ($preferAwb ?? $shipment->awb ?? ''));
        if ($awb === '') {
            return null;
        }

        $normalized = ShiprocketTrackNormalized::tryFrom((string) ($shipment->provider_track_normalized ?? ''));
        if (in_array($normalized, [ShiprocketTrackNormalized::Rto, ShiprocketTrackNormalized::Ndr], true)) {
            return null;
        }

        $status = trim((string) ($shipment->provider_track_status ?? ''));
        if ($status === '') {
            $status = match ($normalized) {
                ShiprocketTrackNormalized::OutForDelivery => 'Out for Delivery',
                ShiprocketTrackNormalized::Delivered => 'Delivered',
                ShiprocketTrackNormalized::InTransit,
                ShiprocketTrackNormalized::PickedUp,
                ShiprocketTrackNormalized::OutForPickup,
                ShiprocketTrackNormalized::PickupQueued => 'In Transit',
                default => $this->fallbackTrackingLabel($shipment),
            };
        }

        if ($status === '') {
            $status = 'In Transit';
        }

        $courier = trim((string) ($shipment->courier_name ?? ''));
        $courierPart = $courier !== '' ? $courier : 'your courier';
        $trackingUrl = trim((string) ($shipment->tracking_url ?? ''));
        $trackingSuffix = $trackingUrl !== '' && str_starts_with(strtolower($trackingUrl), 'http')
            ? ' Track here: '.$trackingUrl
            : '';

        return 'Hi, your order '.$orderId.' has been shipped with '.$courierPart.'. AWB '.$awb.' — status: '.$status.'.'.$trackingSuffix;
    }

    private function isHardwareOrderId(string $orderId): bool
    {
        $upper = strtoupper(trim($orderId));

        return str_starts_with($upper, 'RBP') || str_starts_with($upper, 'RDP');
    }

    private function fallbackTrackingLabel(Shipment $shipment): string
    {
        $raw = strtolower(trim((string) ($shipment->provider_track_status ?? '')));
        if (str_contains($raw, 'out for delivery')) {
            return 'Out for Delivery';
        }
        if (str_contains($raw, 'delivered') && ! str_contains($raw, 'rto')) {
            return 'Delivered';
        }
        if (str_contains($raw, 'transit') || str_contains($raw, 'shipped')) {
            return 'In Transit';
        }

        return '';
    }

    private function isSensitiveTerminalState(?Order $deskOrder, ?CommerceOrder $commerce): bool
    {
        if ($commerce !== null) {
            $payment = strtolower(trim((string) ($commerce->payment_status ?? '')));
            if (in_array($payment, ['refunded', 'cancelled', 'canceled', 'failed'], true)) {
                return true;
            }
            if (in_array($commerce->status, [CommerceOrderStatus::Rejected, CommerceOrderStatus::Failed], true)) {
                return true;
            }

            $shipment = Shipment::query()
                ->where('commerce_order_id', $commerce->id)
                ->orderByDesc('id')
                ->first();
            $normalized = ShiprocketTrackNormalized::tryFrom((string) ($shipment?->provider_track_normalized ?? ''));
            if (in_array($normalized, [ShiprocketTrackNormalized::Rto, ShiprocketTrackNormalized::Ndr], true)) {
                return true;
            }
            $track = strtolower((string) ($shipment?->provider_track_status ?? ''));
            if (str_contains($track, 'rto') || str_contains($track, 'exception') || str_contains($track, 'hold')) {
                return true;
            }
        }

        if ($deskOrder !== null) {
            $legacy = strtolower(trim((string) ($deskOrder->legacy_order_status ?? '')));
            foreach (['refund', 'cancel', 'rto', 'hold', 'exception'] as $needle) {
                if ($legacy !== '' && str_contains($legacy, $needle)) {
                    return true;
                }
            }
        }

        return false;
    }

    private function driverGuideAlreadySent(Order $order): bool
    {
        return WhatsAppTemplateDispatch::query()
            ->where('order_id', $order->id)
            ->where('template_key', WhatsAppTemplate::DriverInstallationGuide->value)
            ->exists();
    }
}
