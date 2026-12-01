<?php

namespace App\Services\Inventory;

use App\Enums\InventorySaleStatus;
use App\Models\InventorySale;
use App\Models\InventorySalePlaceOfSupplyCorrection;
use App\Models\StatutoryInvoice;
use App\Models\User;
use App\Services\Inventory\Data\PosSalePlaceOfSupplyCorrectionResult;
use App\Services\StatutoryInvoice\StatutoryMintEligibility;
use App\Support\Finance\IndianStates;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class PosSalePlaceOfSupplyCorrectionService
{
    public function __construct(
        private readonly StatutoryMintEligibility $eligibility,
        private readonly PosSalePlaceOfSupplyTaxClassification $taxClassification,
    ) {}

    public function correct(
        InventorySale $sale,
        User $actor,
        string $newPlaceOfSupplyState,
        string $reason,
    ): PosSalePlaceOfSupplyCorrectionResult {
        $newPlaceOfSupplyState = trim($newPlaceOfSupplyState);
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required for this correction.',
            ]);
        }

        if (! IndianStates::contains($newPlaceOfSupplyState)) {
            throw ValidationException::withMessages([
                'place_of_supply_state' => 'Select a valid Indian place of supply state.',
            ]);
        }

        return DB::transaction(function () use ($sale, $actor, $newPlaceOfSupplyState, $reason): PosSalePlaceOfSupplyCorrectionResult {
            $locked = InventorySale::query()->lockForUpdate()->find($sale->id);
            if ($locked === null) {
                throw ValidationException::withMessages([
                    'sale' => 'Sale could not be found.',
                ]);
            }

            $this->assertEligibleForCorrection($locked);

            $previous = is_string($locked->place_of_supply_state) ? trim($locked->place_of_supply_state) : '';
            $taxChanged = $this->taxClassification->classificationChanged(
                $previous !== '' ? $previous : null,
                $newPlaceOfSupplyState,
                $locked,
            );

            $locked->update(['place_of_supply_state' => $newPlaceOfSupplyState]);

            $audit = InventorySalePlaceOfSupplyCorrection::query()->create([
                'inventory_sale_id' => $locked->id,
                'sale_no' => (string) $locked->sale_no,
                'actor_user_id' => $actor->id,
                'previous_place_of_supply_state' => $previous !== '' ? $previous : null,
                'new_place_of_supply_state' => $newPlaceOfSupplyState,
                'reason' => $reason,
                'tax_classification_changed' => $taxChanged,
                'event_type' => InventorySalePlaceOfSupplyCorrection::EVENT_PLACE_OF_SUPPLY_CORRECTED,
            ]);

            $fresh = $locked->fresh(['lines.product', 'customer', 'branch']) ?? $locked;
            $mintEligibility = $this->eligibility->evaluateSale($fresh);

            return new PosSalePlaceOfSupplyCorrectionResult(
                previousPlace: $previous,
                newPlace: $newPlaceOfSupplyState,
                taxClassificationChanged: $taxChanged,
                eligibility: $mintEligibility,
                correctionId: (int) $audit->id,
            );
        });
    }

    public function acknowledgeTaxReview(InventorySale $sale, User $actor, string $reason): void
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A reason is required to acknowledge tax review.',
            ]);
        }

        DB::transaction(function () use ($sale, $actor): void {
            $locked = InventorySale::query()->lockForUpdate()->find($sale->id);
            if ($locked === null) {
                throw ValidationException::withMessages([
                    'sale' => 'Sale could not be found.',
                ]);
            }

            $pending = $this->pendingTaxReviewCorrection($locked->id);
            if ($pending === null) {
                throw ValidationException::withMessages([
                    'sale' => 'No pending tax review is required for this sale.',
                ]);
            }

            $pending->update([
                'tax_review_acknowledged_at' => now(),
                'tax_review_acknowledged_by' => $actor->id,
            ]);
        });
    }

    public function pendingTaxReviewBlocksIssuance(InventorySale $sale): bool
    {
        return $this->pendingTaxReviewCorrection((int) $sale->id) !== null;
    }

    private function pendingTaxReviewCorrection(int $saleId): ?InventorySalePlaceOfSupplyCorrection
    {
        return InventorySalePlaceOfSupplyCorrection::query()
            ->where('inventory_sale_id', $saleId)
            ->where('tax_classification_changed', true)
            ->whereNull('tax_review_acknowledged_at')
            ->orderByDesc('id')
            ->first();
    }

    public function assertEligibleForCorrection(InventorySale $sale): void
    {
        if ($sale->status !== InventorySaleStatus::Completed) {
            throw ValidationException::withMessages([
                'sale' => 'Only completed sales can be corrected.',
            ]);
        }

        if ($sale->statutory_invoice_id !== null) {
            throw ValidationException::withMessages([
                'sale' => 'This sale already has a statutory GST invoice.',
            ]);
        }

        if (StatutoryInvoice::query()->where('inventory_sale_id', $sale->id)->exists()) {
            throw ValidationException::withMessages([
                'sale' => 'A statutory invoice is already linked to this sale.',
            ]);
        }
    }
}
