<?php

namespace App\Enums;

/**
 * Desk-normalized Shiprocket tracking movement.
 * Only values mapped from verified provider strings/codes in
 * ShiprocketTrackingNormalizer. Unknown provider text stays unknown.
 */
enum ShiprocketTrackNormalized: string
{
    case PickupQueued = 'pickup_queued';
    case OutForPickup = 'out_for_pickup';
    case PickedUp = 'picked_up';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';
    case Ndr = 'ndr';
    case Rto = 'rto';
    case Unknown = 'unknown';

    /**
     * RTO delivered is represented as {@see self::Rto} with provider text such as "RTO Delivered".
     * It is intentionally not mapped to {@see self::Delivered} (customer delivery).
     */
    public function dashboardStatusLabel(): string
    {
        return match ($this) {
            self::PickupQueued => 'Pickup queued',
            self::OutForPickup => 'Out for Pickup',
            self::PickedUp => 'Picked Up',
            self::InTransit => 'In Transit',
            self::OutForDelivery => 'Out for Delivery',
            self::Delivered => 'Delivered',
            self::Ndr => 'NDR',
            self::Rto => 'RTO',
            self::Unknown => 'Unknown',
        };
    }

    /**
     * Hardware workspace STATUS pill. RTO and failed delivery stay distinct.
     */
    public function workspaceStatusLabel(): string
    {
        return match ($this) {
            self::Ndr => 'NDR / Failed',
            self::Rto => 'RTO',
            default => $this->dashboardStatusLabel(),
        };
    }

    /**
     * Higher means a newer courier milestone. Used when stored fields disagree.
     */
    public function movementRank(): int
    {
        return match ($this) {
            self::Unknown => 0,
            self::PickupQueued => 1,
            self::OutForPickup => 2,
            self::PickedUp => 3,
            self::InTransit => 4,
            self::OutForDelivery, self::Ndr, self::Rto => 5,
            self::Delivered => 6,
        };
    }

    public function customerVisibleLabel(): string
    {
        return $this->dashboardStatusLabel();
    }

    /**
     * True when provider movement is past Desk "Ready for Pickup".
     */
    public function overridesReadyForPickup(): bool
    {
        return in_array($this, [
            self::OutForPickup,
            self::PickedUp,
            self::InTransit,
            self::OutForDelivery,
            self::Delivered,
            self::Ndr,
            self::Rto,
        ], true);
    }

    public function operationalStage(): HardwareFulfilmentOperationalStage
    {
        return match ($this) {
            self::OutForPickup => HardwareFulfilmentOperationalStage::OutForPickup,
            self::PickedUp => HardwareFulfilmentOperationalStage::PickedUp,
            self::Delivered => HardwareFulfilmentOperationalStage::Delivered,
            self::InTransit, self::OutForDelivery => HardwareFulfilmentOperationalStage::InTransit,
            self::Ndr, self::Rto => HardwareFulfilmentOperationalStage::InTransit,
            default => HardwareFulfilmentOperationalStage::InTransit,
        };
    }
}
