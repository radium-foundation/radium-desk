<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\CommerceOrderStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\WhatsAppTemplate;
use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\WhatsAppTemplateDispatch;
use App\Support\BusinessOrderId;

class WhatsAppIraOrderLookupService
{
    private const ORDER_ID_PATTERN = '/\b(RDS|RBP|RB|RDP|RN|RNP|RDE|RIN|RBX)\d{3,}\b/i';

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
            $parts = [
                'Order '.$orderId.' is Active/Completed.',
                'Reference No.: '.$reference.'.',
            ];
            if ($serial !== '') {
                $parts[] = 'Serial No.: '.$serial.'.';
            }
            if ($this->driverGuideAlreadySent($order)) {
                $parts[] = 'The Driver Installation Guide was already sent to your registered number.';
            }

            return implode(' ', $parts);
        }

        $reply = 'Order '.$orderId.' has confirmed payment. RD activation is currently in queue.';
        if ($serial === '') {
            $reply .= ' Please share your device serial number right here so the team can process it faster.';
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

        $awb = trim((string) ($shipment?->awb ?? ''));
        if ($shipment === null || $awb === '') {
            return null;
        }

        $normalized = ShiprocketTrackNormalized::tryFrom((string) ($shipment->provider_track_normalized ?? ''));
        if (in_array($normalized, [ShiprocketTrackNormalized::Rto, ShiprocketTrackNormalized::Ndr], true)) {
            return null;
        }

        $status = match ($normalized) {
            ShiprocketTrackNormalized::OutForDelivery => 'Out for Delivery',
            ShiprocketTrackNormalized::Delivered => 'Delivered',
            ShiprocketTrackNormalized::InTransit,
            ShiprocketTrackNormalized::PickedUp,
            ShiprocketTrackNormalized::OutForPickup,
            ShiprocketTrackNormalized::PickupQueued => 'In Transit',
            default => $this->fallbackTrackingLabel($shipment),
        };

        if (! in_array($status, ['In Transit', 'Out for Delivery', 'Delivered'], true)) {
            return null;
        }

        $orderId = (string) ($commerce->source_id ?: $commerce->order_no);
        $courier = trim((string) ($shipment->courier_name ?? ''));
        $courierPart = $courier !== '' ? $courier : 'courier';

        return 'Order '.$orderId.': '.$courierPart.', AWB '.$awb.', latest status '.$status.'.';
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
