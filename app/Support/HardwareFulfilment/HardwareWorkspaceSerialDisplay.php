<?php

namespace App\Support\HardwareFulfilment;

/**
 * Hardware dashboard grid serial presentation (display only).
 */
final class HardwareWorkspaceSerialDisplay
{
    private const MAX_FULL_LENGTH = 10;

    private const TAIL_LENGTH = 8;

    public static function gridCompact(?string $serial): string
    {
        $value = trim((string) $serial);

        if ($value === '' || $value === '—') {
            return '—';
        }

        $length = mb_strlen($value, 'UTF-8');

        if ($length <= self::MAX_FULL_LENGTH) {
            return $value;
        }

        return '…'.mb_substr($value, -self::TAIL_LENGTH, null, 'UTF-8');
    }
}
