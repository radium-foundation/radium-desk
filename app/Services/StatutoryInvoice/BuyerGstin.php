<?php

namespace App\Services\StatutoryInvoice;

use App\Support\Finance\GstStateCodes;

final class BuyerGstin
{
    private const CHECK_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';

    public static function normalize(?string $gstin): ?string
    {
        if ($gstin === null) {
            return null;
        }

        $value = strtoupper(preg_replace('/\s+/', '', trim($gstin)) ?? '');

        return $value === '' ? null : $value;
    }

    public static function isValid(?string $gstin): bool
    {
        $value = self::normalize($gstin);
        if ($value === null) {
            return false;
        }

        return (bool) preg_match('/^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/', $value);
    }

    public static function stateCode(?string $gstin): ?string
    {
        $value = self::normalize($gstin);
        if ($value === null || ! self::isValid($value)) {
            return null;
        }

        return substr($value, 0, 2);
    }

    /**
     * Official GSTIN mod-36 check digit over the first 14 characters.
     */
    public static function hasValidChecksum(?string $gstin): bool
    {
        $value = self::normalize($gstin);
        if ($value === null || strlen($value) !== 15) {
            return false;
        }

        $sum = 0;
        $weight = 1;

        for ($index = 0; $index < 14; $index++) {
            $code = strpos(self::CHECK_ALPHABET, $value[$index]);
            if ($code === false) {
                return false;
            }

            $product = $weight * $code;
            $sum += intdiv($product, 36) + ($product % 36);
            $weight = $weight === 1 ? 2 : 1;
        }

        $checkIndex = (36 - ($sum % 36)) % 36;

        return $value[14] === self::CHECK_ALPHABET[$checkIndex];
    }

    public static function isValidStrict(?string $gstin): bool
    {
        if (! self::isValid($gstin)) {
            return false;
        }

        $value = self::normalize($gstin);
        if ($value === null) {
            return false;
        }

        return self::hasRecognizedStateCode(substr($value, 0, 2))
            && self::hasValidChecksum($value);
    }

    private static function hasRecognizedStateCode(string $code): bool
    {
        if (GstStateCodes::isKnownCode($code)) {
            return true;
        }

        return in_array($code, ['97', '99'], true);
    }
}
