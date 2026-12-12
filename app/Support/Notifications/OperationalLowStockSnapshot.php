<?php

namespace App\Support\Notifications;

use App\Models\InventoryStockBalance;
use Illuminate\Support\Collection;

class OperationalLowStockSnapshot
{
    /**
     * @return Collection<int, array{sku: string, name: string, qty: int}>
     */
    public function itemsAtOrBelowThreshold(?int $threshold = null): Collection
    {
        $threshold ??= (int) config('notifications.low_stock_threshold', 5);

        return InventoryStockBalance::query()
            ->join('inventory_products', 'inventory_products.id', '=', 'inventory_stock_balances.product_id')
            ->where('inventory_products.is_active', true)
            ->where('inventory_products.is_serialized', true)
            ->groupBy('inventory_products.id', 'inventory_products.sku', 'inventory_products.name')
            ->selectRaw('inventory_products.sku as sku')
            ->selectRaw('inventory_products.name as name')
            ->selectRaw('COALESCE(SUM(inventory_stock_balances.available_qty), 0) as qty')
            ->havingRaw('COALESCE(SUM(inventory_stock_balances.available_qty), 0) <= ?', [$threshold])
            ->orderBy('qty')
            ->orderBy('sku')
            ->get()
            ->map(fn ($row): array => [
                'sku' => (string) $row->sku,
                'name' => (string) $row->name,
                'qty' => (int) $row->qty,
            ])
            ->values();
    }
}