<?php

namespace App\Support\HardwareFulfilment;

/**
 * Hardware workspace row action label presentation only.
 */
final class HardwareWorkspaceActionDisplay
{
    public static function compactLabel(string $nextAction): string
    {
        return match ($nextAction) {
            'Ship & Generate Label' => 'Ship & Label',
            default => $nextAction,
        };
    }
}
