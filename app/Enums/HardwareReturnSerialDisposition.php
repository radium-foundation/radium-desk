<?php

namespace App\Enums;

enum HardwareReturnSerialDisposition: string
{
    case Available = 'available';
    case Damaged = 'damaged';
    case LostInTransit = 'lost_in_transit';
    case Keep = 'keep';

    public function label(): string
    {
        return match ($this) {
            self::Available => 'Available (Resaleable)',
            self::Damaged => 'Damaged',
            self::LostInTransit => 'Lost in Transit',
            self::Keep => 'Keep allocated',
        };
    }

    public function releases(): bool
    {
        return $this !== self::Keep;
    }

    public function inventoryStatus(): InventorySerialStatus
    {
        return match ($this) {
            self::Available => InventorySerialStatus::Available,
            self::Damaged, self::LostInTransit => InventorySerialStatus::Damaged,
            self::Keep => InventorySerialStatus::Sold,
        };
    }
}
