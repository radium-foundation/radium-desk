<?php

namespace App\Services\Inventory\Data;

use App\Services\StatutoryInvoice\Data\StatutoryMintEligibilityResult;

final class PosSalePlaceOfSupplyCorrectionResult
{
    public function __construct(
        public readonly string $previousPlace,
        public readonly string $newPlace,
        public readonly bool $taxClassificationChanged,
        public readonly StatutoryMintEligibilityResult $eligibility,
        public readonly int $correctionId,
    ) {}
}
