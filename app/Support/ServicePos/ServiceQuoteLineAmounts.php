<?php

namespace App\Support\ServicePos;

use Illuminate\Validation\ValidationException;

/**
 * Sell Services line pricing. The counter script must use this same order:
 * round subtotal, subtract the flat discount, round taxable value, round GST,
 * then round the line total.
 */
final class ServiceQuoteLineAmounts
{
    public const QTY_MIN = 1;

    public const QTY_MAX = 9999;

    public const MONEY_MAX_CENTS = 999999999999;

    public const MONEY_MAX_LABEL = '9999999999.99';

    public const GST_RATE_MAX_CENTS = 99999;

    /**
     * @return array{
     *     qty: int,
     *     unit_price: float,
     *     discount: float,
     *     gst_rate: float,
     *     line_subtotal: float,
     *     taxable: float,
     *     tax_total: float,
     *     line_total: float
     * }
     */
    public static function price(int $qty, float $unitPrice, float $discount, float $gstRate): array
    {
        $unitPrice = round($unitPrice, 2);
        $discount = round($discount, 2);
        $gstRate = round($gstRate, 2);
        $lineSubtotal = round($unitPrice * $qty, 2);
        $taxable = round($lineSubtotal - $discount, 2);
        $taxTotal = round($taxable * ($gstRate / 100), 2);
        $lineTotal = round($taxable + $taxTotal, 2);

        return [
            'qty' => $qty,
            'unit_price' => $unitPrice,
            'discount' => $discount,
            'gst_rate' => $gstRate,
            'line_subtotal' => $lineSubtotal,
            'taxable' => $taxable,
            'tax_total' => $taxTotal,
            'line_total' => $lineTotal,
        ];
    }

    public static function quantity(mixed $qty, string $field): int
    {
        if (is_int($qty)) {
            $value = $qty;
        } elseif (is_string($qty) && preg_match('/^[0-9]+$/', $qty) === 1) {
            $normalized = ltrim($qty, '0');
            if ($normalized === '') {
                $normalized = '0';
            }
            if (strlen($normalized) > strlen((string) self::QTY_MAX)) {
                self::rejectQuantity($field);
            }
            $value = (int) $normalized;
        } else {
            self::rejectQuantity($field);
        }

        if ($value < self::QTY_MIN || $value > self::QTY_MAX) {
            self::rejectQuantity($field);
        }

        return $value;
    }

    /**
     * @param  array{
     *     unit_price: float,
     *     discount: float,
     *     gst_rate: float,
     *     line_subtotal: float,
     *     taxable: float,
     *     tax_total: float,
     *     line_total: float
     * }  $priced
     */
    public static function assertLineFits(array $priced, int $index): void
    {
        $errors = [];
        $prefix = "lines.{$index}";

        if (! self::fitsDecimal12($priced['unit_price'])) {
            $errors["{$prefix}.unit_price_ex_gst"] = 'Unit price exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($priced['discount'])) {
            $errors["{$prefix}.discount"] = 'Discount exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsGstRate($priced['gst_rate'])) {
            $errors["{$prefix}.gst_rate"] = 'GST rate exceeds the allowed amount of 999.99.';
        }

        $quantityMessages = [];
        if (! self::fitsDecimal12($priced['line_subtotal'])) {
            $quantityMessages[] = 'Line subtotal exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($priced['taxable'])) {
            $quantityMessages[] = 'Taxable value exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($priced['line_total'])) {
            $quantityMessages[] = 'Line total exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if ($quantityMessages !== []) {
            $errors["{$prefix}.qty"] = implode(' ', $quantityMessages);
        }
        if (! self::fitsDecimal12($priced['tax_total'])) {
            $errors["{$prefix}.gst_rate"] = trim(
                ($errors["{$prefix}.gst_rate"] ?? '').' Tax amount exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.'
            );
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    public static function assertHeaderFits(float $subtotal, float $taxTotal, float $discount, float $total): void
    {
        $messages = [];
        if (! self::fitsDecimal12($subtotal)) {
            $messages[] = 'Quote subtotal exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($taxTotal)) {
            $messages[] = 'Quote tax exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($discount)) {
            $messages[] = 'Quote discount exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }
        if (! self::fitsDecimal12($total)) {
            $messages[] = 'Quote total exceeds the allowed amount of '.self::MONEY_MAX_LABEL.'.';
        }

        if ($messages === []) {
            return;
        }

        throw ValidationException::withMessages([
            'lines' => implode(' ', $messages),
        ]);
    }

    public static function fitsDecimal12(float $amount): bool
    {
        if (! is_finite($amount)) {
            return false;
        }

        $rounded = round($amount, 2);
        if (! is_finite($rounded)) {
            return false;
        }

        $cents = (int) round($rounded * 100);

        return $cents <= self::MONEY_MAX_CENTS && $cents >= -self::MONEY_MAX_CENTS;
    }

    public static function fitsGstRate(float $amount): bool
    {
        if (! is_finite($amount)) {
            return false;
        }

        $cents = (int) round(round($amount, 2) * 100);

        return $cents <= self::GST_RATE_MAX_CENTS && $cents >= -self::GST_RATE_MAX_CENTS;
    }

    private static function rejectQuantity(string $field): never
    {
        throw ValidationException::withMessages([
            $field => 'Quantity must be a whole number from 1 to 9999.',
        ]);
    }
}
