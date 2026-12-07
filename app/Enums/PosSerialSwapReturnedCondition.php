<?php

namespace App\Enums;

/**
 * Disposition of the unit taken back during an equal-value same-SKU POS serial swap.
 * This does not change the issued GST invoice or posted finance journals.
 */
enum PosSerialSwapReturnedCondition: string
{
    case Resaleable = 'resaleable';
    case Defective = 'defective';

    public function serialStatus(): InventorySerialStatus
    {
        return match ($this) {
            self::Resaleable => InventorySerialStatus::Available,
            self::Defective => InventorySerialStatus::Damaged,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Resaleable => 'Resaleable → Available',
            self::Defective => 'Defective / Damaged → Damaged',
        };
    }

    public function reducesAvailableStock(): bool
    {
        return $this === self::Defective;
    }
}
