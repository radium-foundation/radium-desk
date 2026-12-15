<?php

namespace App\Services\Inventory;

use App\Enums\InventoryMovementType;
use App\Models\InventoryBranch;
use App\Models\InventoryMovement;
use App\Models\InventoryProduct;

class InventoryLowStockThresholdService
{
    /**
     * Genuine customer-sale and hardware-fulfilment deductions.
     * POS sales and hardware allocation both write this type with a negative qty.
     * Transfers, stock-in, openings, adjustments, returns, and cancellations are excluded.
     */
    public const OUTFLOW_MOVEMENT_TYPE = InventoryMovementType::Sale;

    /**
     * @return array{
     *     eligible: bool,
     *     threshold: int,
     *     source: string,
     *     cover_days: int,
     *     lookback_days: int,
     *     outflow_qty: int
     * }
     */
    public function resolve(InventoryProduct $product, InventoryBranch $branch): array
    {
        $coverDays = $this->coverDays();
        $lookbackDays = $this->lookbackDays();

        if (! $this->branchIsEligible($branch)) {
            return [
                'eligible' => false,
                'threshold' => 0,
                'source' => 'ineligible',
                'cover_days' => $coverDays,
                'lookback_days' => $lookbackDays,
                'outflow_qty' => 0,
            ];
        }

        if ($product->reorder_level !== null) {
            return [
                'eligible' => true,
                'threshold' => (int) $product->reorder_level,
                'source' => 'manual',
                'cover_days' => $coverDays,
                'lookback_days' => $lookbackDays,
                'outflow_qty' => 0,
            ];
        }

        $outflow = $this->salesOutflowQty($product, $branch, $lookbackDays);
        if ($outflow <= 0) {
            return [
                'eligible' => true,
                'threshold' => 0,
                'source' => 'out_of_stock_only',
                'cover_days' => $coverDays,
                'lookback_days' => $lookbackDays,
                'outflow_qty' => 0,
            ];
        }

        return [
            'eligible' => true,
            'threshold' => (int) ceil(($outflow / $lookbackDays) * $coverDays),
            'source' => 'velocity',
            'cover_days' => $coverDays,
            'lookback_days' => $lookbackDays,
            'outflow_qty' => $outflow,
        ];
    }

    public function branchIsEligible(InventoryBranch $branch): bool
    {
        $code = strtoupper(trim((string) $branch->code));

        return $code !== '' && in_array($code, $this->allowedBranchCodes(), true);
    }

    /**
     * @return list<string>
     */
    public function allowedBranchCodes(): array
    {
        $configured = config('operational_role_alerts.low_stock_branch_codes', ['DELHI-RETAIL']);
        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }
        if (! is_array($configured)) {
            return ['DELHI-RETAIL'];
        }

        $codes = [];
        foreach ($configured as $code) {
            $normalized = strtoupper(trim((string) $code));
            if ($normalized !== '') {
                $codes[] = $normalized;
            }
        }

        return array_values(array_unique($codes));
    }

    public function coverDays(): int
    {
        return max(1, (int) config('operational_role_alerts.low_stock_cover_days', 7));
    }

    public function lookbackDays(): int
    {
        return max(1, (int) config('operational_role_alerts.low_stock_lookback_days', 30));
    }

    private function salesOutflowQty(InventoryProduct $product, InventoryBranch $branch, int $lookbackDays): int
    {
        $sum = InventoryMovement::query()
            ->where('product_id', $product->id)
            ->where('branch_id', $branch->id)
            ->where('type', self::OUTFLOW_MOVEMENT_TYPE)
            ->where('qty', '<', 0)
            ->where('occurred_at', '>=', now()->subDays($lookbackDays))
            ->sum('qty');

        return (int) abs((int) $sum);
    }
}
