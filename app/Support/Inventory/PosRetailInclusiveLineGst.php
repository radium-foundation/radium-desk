<?php

namespace App\Support\Inventory;

/**
 * POS cart line math aligned with {@see \App\Services\Inventory\PosSaleService} and
 * inclusive-gross projection used for hardware ({@see \App\Services\HardwareFulfilment\HardwareInclusiveGstReconciler}).
 */
final class PosRetailInclusiveLineGst
{
    public const PAISA_TOLERANCE = 1;

    /**
     * @return array{taxable: float, tax: float, line_total: float}
     */
    public static function fromExclusive(float $unitPrice, int $qty, float $lineDiscount, float $gstRate): array
    {
        $lineSubtotal = self::money($unitPrice * $qty);
        $taxable = self::money(max(0, $lineSubtotal - $lineDiscount));
        $tax = self::money($taxable * ($gstRate / 100));
        $lineTotal = self::money($taxable + $tax);

        return [
            'taxable' => $taxable,
            'tax' => $tax,
            'line_total' => $lineTotal,
        ];
    }

    /**
     * Back-calculate ex-GST unit price from a GST-inclusive line total.
     *
     * @return array{unit_price: float, taxable: float, tax: float, line_total: float}
     */
    public static function unitPriceFromInclusiveLine(float $lineInclGst, int $qty, float $lineDiscount, float $gstRate): array
    {
        $gross = self::money(max(0, $lineInclGst));
        if ($qty < 1) {
            $qty = 1;
        }

        if ($gross <= 0) {
            return [
                'unit_price' => 0.0,
                'taxable' => 0.0,
                'tax' => 0.0,
                'line_total' => 0.0,
            ];
        }

        $grossPaise = self::paise($gross);
        $taxablePaise = self::paise(self::money($gross / (1 + ($gstRate / 100))));
        $taxPaise = $grossPaise - $taxablePaise;
        $taxable = self::fromPaise($taxablePaise);
        $tax = self::fromPaise($taxPaise);

        $lineSubtotalNeeded = self::money($taxable + $lineDiscount);
        $unitPrice = self::money($lineSubtotalNeeded / $qty);

        $forward = self::fromExclusive($unitPrice, $qty, $lineDiscount, $gstRate);
        $forwardPaise = self::paise($forward['line_total']);

        if (abs($forwardPaise - $grossPaise) > self::PAISA_TOLERANCE) {
            $adjustedUnit = self::money($unitPrice + 0.01);
            $forwardAdjusted = self::fromExclusive($adjustedUnit, $qty, $lineDiscount, $gstRate);
            if (abs(self::paise($forwardAdjusted['line_total']) - $grossPaise) < abs($forwardPaise - $grossPaise)) {
                $unitPrice = $adjustedUnit;
                $forward = $forwardAdjusted;
            } else {
                $adjustedUnit = self::money(max(0, $unitPrice - 0.01));
                $forwardAdjusted = self::fromExclusive($adjustedUnit, $qty, $lineDiscount, $gstRate);
                if (abs(self::paise($forwardAdjusted['line_total']) - $grossPaise) < abs($forwardPaise - $grossPaise)) {
                    $unitPrice = $adjustedUnit;
                    $forward = $forwardAdjusted;
                }
            }
        }

        return [
            'unit_price' => $unitPrice,
            'taxable' => $forward['taxable'],
            'tax' => $forward['tax'],
            'line_total' => $forward['line_total'],
        ];
    }

    private static function money(float $amount): float
    {
        return round($amount, 2);
    }

    private static function paise(float $amount): int
    {
        return (int) round(self::money($amount) * 100);
    }

    private static function fromPaise(int $paise): float
    {
        return round($paise / 100, 2);
    }
}