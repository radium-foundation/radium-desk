<?php

namespace App\Support\StatutoryInvoice;

/**
 * Customer-facing Mode of Payment labels for statutory invoices.
 * Stored payment_method values stay unchanged; this is display-only.
 */
final class CustomerFacingPaymentMode
{
    public static function label(?string $method): string
    {
        $raw = trim((string) $method);
        if ($raw === '') {
            return '';
        }

        $normalized = strtolower(str_replace(['-', ' '], '_', $raw));

        return match ($normalized) {
            'cashfree' => 'Online CF',
            'upi' => 'UPI',
            'radium_money', 'wallet', 'central_wallet' => 'Radium Money',
            'bank_transfer' => 'Bank Transfer',
            'neft' => 'NEFT',
            'imps' => 'IMPS',
            'rtgs' => 'RTGS',
            'cash' => 'Cash',
            'cod' => 'Cash on Delivery',
            default => self::titleCase($raw),
        };
    }

    private static function titleCase(string $value): string
    {
        $spaced = trim((string) preg_replace('/[_-]+/', ' ', $value));

        return mb_convert_case($spaced, MB_CASE_TITLE, 'UTF-8');
    }
}
