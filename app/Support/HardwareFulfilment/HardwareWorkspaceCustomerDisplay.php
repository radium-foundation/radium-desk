<?php

namespace App\Support\HardwareFulfilment;

/**
 * Hardware workspace customer column presentation only.
 */
final class HardwareWorkspaceCustomerDisplay
{
    public static function firstNameTitleCase(?string $fullName): string
    {
        $normalized = trim(preg_replace('/\s+/u', ' ', (string) $fullName) ?? '');

        if ($normalized === '') {
            return '—';
        }

        $parts = preg_split('/\s+/u', $normalized, 2) ?: [];
        $first = trim((string) ($parts[0] ?? ''));

        if ($first === '') {
            return '—';
        }

        return mb_convert_case(mb_strtolower($first, 'UTF-8'), MB_CASE_TITLE, 'UTF-8');
    }

    public static function normalizeFullName(?string $fullName): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $fullName) ?? '');
    }
}
