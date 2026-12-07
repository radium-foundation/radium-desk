<?php

namespace App\Services\StatutoryInvoice;

use App\Support\Finance\IndianStates;

/**
 * Maps legacy RadiumBox billing state labels to current Indian GST state names.
 */
final class RadiumBoxLegacyBillingStateResolver
{
    public static function resolve(?string $state): ?string
    {
        if ($state === null) {
            return null;
        }

        $trimmed = trim($state);
        if ($trimmed === '') {
            return null;
        }

        return IndianStates::canonical($trimmed) ?? $trimmed;
    }
}
