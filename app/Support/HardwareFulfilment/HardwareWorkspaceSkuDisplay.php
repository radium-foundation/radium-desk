<?php

namespace App\Support\HardwareFulfilment;

use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Services\HardwareFulfilment\HardwareSkuMapService;

/**
 * Hardware Workspace product-pill SKU. Display only.
 * Mapping lookup stays HardwareSkuMapService (channel, model_id).
 */
final class HardwareWorkspaceSkuDisplay
{
    public static function forItem(?CommerceOrder $commerce, CommerceOrderItem $item): string
    {
        $mapped = self::mappedInventorySku($commerce, $item);
        if ($mapped !== null) {
            return $mapped;
        }

        $catalogSku = trim((string) ($item->catalog_sku ?? ''));
        if ($catalogSku !== '' && ! self::isNumericToken($catalogSku)) {
            return $catalogSku;
        }

        $modelId = self::modelId($item);
        if ($modelId !== null) {
            return (string) $modelId;
        }

        return '';
    }

    public static function tooltip(string $sku, ?int $modelId): string
    {
        $sku = trim($sku);
        if ($sku === '') {
            return '';
        }

        $title = 'SKU '.$sku;
        if ($modelId !== null && $modelId > 0 && (string) $modelId !== $sku) {
            $title .= ' · Model '.$modelId;
        }

        return $title;
    }

    private static function mappedInventorySku(?CommerceOrder $commerce, CommerceOrderItem $item): ?string
    {
        if ($commerce === null) {
            return null;
        }

        $modelId = self::modelId($item);
        if ($modelId === null) {
            return null;
        }

        $product = app(HardwareSkuMapService::class)->findProduct($commerce->channel, $modelId);
        $sku = trim((string) ($product?->sku ?? ''));

        return $sku !== '' ? $sku : null;
    }

    private static function modelId(CommerceOrderItem $item): ?int
    {
        if ($item->model_id === null) {
            return null;
        }

        $modelId = (int) $item->model_id;

        return $modelId > 0 ? $modelId : null;
    }

    private static function isNumericToken(string $value): bool
    {
        return preg_match('/^\d+$/', $value) === 1;
    }
}
