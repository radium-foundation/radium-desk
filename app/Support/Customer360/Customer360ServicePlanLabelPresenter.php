<?php

namespace App\Support\Customer360;

/**
 * Presentation-only compact labels for internal Customer 360 surfaces.
 */
final class Customer360ServicePlanLabelPresenter
{
    public static function compactForAgent(?string $label): ?string
    {
        if (! filled($label)) {
            return null;
        }

        $trimmed = trim((string) $label);

        if (preg_match('/^(\d+)\s*[-]?\s*Year\s+Unlimited$/i', $trimmed, $matches) === 1) {
            return $matches[1].'Y U';
        }

        return $trimmed;
    }
}
