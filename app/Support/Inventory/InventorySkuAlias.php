<?php

namespace App\Support\Inventory;

final class InventorySkuAlias
{
    /**
     * Legacy catalog SKUs that resolve to the current Desk inventory SKU.
     *
     * @var array<string, string>
     */
    private const ALIASES = [
        'PEVCLEAKIT' => 'RBEVOLISCK',
    ];

    public static function canonical(?string $sku): string
    {
        $normalized = strtoupper(trim((string) $sku));
        if ($normalized === '') {
            return '';
        }

        return self::ALIASES[$normalized] ?? $normalized;
    }

    public static function isAlias(?string $sku): bool
    {
        $normalized = strtoupper(trim((string) $sku));

        return $normalized !== '' && isset(self::ALIASES[$normalized]);
    }
}
