<?php

namespace App\Support\StatutoryInvoice;

final class StatutoryInvoiceNumber
{
    public const PATTERN = '/^INV-\d{2,}$/';

    /**
     * GST credit notes are stored on statutory_invoices.invoice_number.
     * This repo uses a CN- prefix (CN-2026-0001, CN-0001), not CRN-.
     */
    public const CREDIT_NOTE_PATTERN = '/^CN-[A-Z0-9]+(?:-[A-Z0-9]+)*$/';

    public const SERVICE_ORDER_PATTERN = '/^SVC-\d+$/';

    public static function normalize(string $identifier): string
    {
        return strtoupper(trim($identifier));
    }

    public static function looksLike(string $identifier): bool
    {
        return preg_match(self::PATTERN, self::normalize($identifier)) === 1;
    }

    public static function looksLikeCreditNote(string $identifier): bool
    {
        return preg_match(self::CREDIT_NOTE_PATTERN, self::normalize($identifier)) === 1;
    }

    public static function looksLikeServiceOrderReference(string $identifier): bool
    {
        return preg_match(self::SERVICE_ORDER_PATTERN, self::normalize($identifier)) === 1;
    }
}
