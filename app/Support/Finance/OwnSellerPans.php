<?php

namespace App\Support\Finance;

use App\Services\StatutoryInvoice\BuyerGstin;

/**
 * Legal-entity PANs derived from configured seller GSTINs.
 * An empty config identifies nobody, so receivables stay unfiltered.
 */
final class OwnSellerPans
{
    /**
     * @return list<string>
     */
    public static function all(): array
    {
        $pans = [];
        foreach (self::sellerGstins() as $gstin) {
            $pan = self::panFromGstin($gstin);
            if ($pan !== null && ! in_array($pan, $pans, true)) {
                $pans[] = $pan;
            }
        }

        return $pans;
    }

    public static function panFromGstin(?string $gstin): ?string
    {
        if (! BuyerGstin::isValid($gstin)) {
            return null;
        }

        $normalized = BuyerGstin::normalize($gstin);

        return $normalized === null ? null : substr($normalized, 2, 10);
    }

    /**
     * @return list<string>
     */
    private static function sellerGstins(): array
    {
        $gstins = [];
        $locations = config('statutory_invoices.location_series.locations', []);
        if (is_array($locations)) {
            foreach ($locations as $location) {
                if (! is_array($location)) {
                    continue;
                }
                $gstin = $location['gstin'] ?? null;
                if (is_string($gstin) && trim($gstin) !== '') {
                    $gstins[] = $gstin;
                }
            }
        }

        $scope = config('statutory_invoices.gstin_scope');
        if (is_string($scope) && trim($scope) !== '') {
            $gstins[] = $scope;
        }

        return $gstins;
    }
}
