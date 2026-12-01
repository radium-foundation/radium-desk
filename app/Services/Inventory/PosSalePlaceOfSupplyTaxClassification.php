<?php

namespace App\Services\Inventory;

use App\Models\InventorySale;
use App\Services\StatutoryInvoice\StatutoryLocationSeries;
use App\Support\Finance\GstStateCodes;

/**
 * Compares intra-state vs inter-state classification before and after a POS place-of-supply change.
 */
final class PosSalePlaceOfSupplyTaxClassification
{
    public function __construct(
        private readonly StatutoryLocationSeries $locations,
    ) {}

    public function classificationChanged(?string $previousPlace, string $newPlace, InventorySale $sale): bool
    {
        $previous = is_string($previousPlace) ? trim($previousPlace) : '';
        if ($previous === '') {
            return false;
        }

        $sellerCode = $this->sellerStateCode($sale);
        if ($sellerCode === null) {
            return false;
        }

        $oldCode = GstStateCodes::codeForName($previous);
        $newCode = GstStateCodes::codeForName($newPlace);
        if ($oldCode === null || $newCode === null) {
            return false;
        }

        $wasIntra = $sellerCode === $oldCode;
        $willBeIntra = $sellerCode === $newCode;

        return $wasIntra !== $willBeIntra;
    }

    public function sellerStateCode(InventorySale $sale): ?string
    {
        $sale->loadMissing('branch');
        $location = $this->locations->resolveFromBranchCode($sale->branch?->code);
        if ($location === null) {
            return null;
        }

        return $this->locations->gstStateCode($location);
    }
}
