<?php

namespace App\Services\HardwareFulfilment\Data;

use App\Models\CommerceOrder;
use App\Models\CommerceOrderItem;
use App\Models\Order;
use App\Services\HardwareFulfilment\HardwareFulfilmentEligibility;
use App\Support\HardwareFulfilment\HardwareConfigurableVariantDisplay;

/**
 * Presentation catalog from existing order/product relations.
 * Does not invent names or call providers.
 */
final class HardwareFulfilmentProductLines
{
    /**
     * @return array{
     *     lines: list<array{label: string, short_label: string, sku: string, qty: ?int}>,
     *     missing: bool,
     *     compact: string,
     *     product: string,
     *     quantity: string
     * }
     */
    public static function resolve(?CommerceOrder $commerce, ?Order $support = null): array
    {
        $lines = self::fromCommerce($commerce);
        if ($lines === [] && $support !== null) {
            $name = trim((string) ($support->product_name ?? ''));
            if ($name !== '') {
                $lines[] = [
                    'label' => $name,
                    'short_label' => $name,
                    'sku' => '',
                    'qty' => null,
                ];
            }
        }

        if ($lines === []) {
            return [
                'lines' => [],
                'missing' => true,
                'compact' => 'Product data missing',
                'product' => '',
                'quantity' => '',
            ];
        }

        $qtyTotal = 0;
        $hasQty = false;
        foreach ($lines as $line) {
            if ($line['qty'] !== null) {
                $qtyTotal += $line['qty'];
                $hasQty = true;
            }
        }

        return [
            'lines' => $lines,
            'missing' => false,
            'compact' => self::compact($lines),
            'product' => $lines[0]['label'],
            'quantity' => $hasQty ? (string) $qtyTotal : '',
        ];
    }

    /**
     * @return list<array{label: string, short_label: string, sku: string, qty: ?int}>
     */
    private static function fromCommerce(?CommerceOrder $commerce): array
    {
        if ($commerce === null) {
            return [];
        }

        $lines = [];
        foreach ($commerce->items as $item) {
            if (! $item instanceof CommerceOrderItem) {
                continue;
            }
            if (! HardwareFulfilmentEligibility::isPhysicalCommerceItem($item)) {
                continue;
            }

            $label = HardwareConfigurableVariantDisplay::operatorLabel($item);
            if ($label === '' || $label === 'Exact variant unavailable') {
                continue;
            }

            $shortLabel = HardwareConfigurableVariantDisplay::label($item);
            if ($shortLabel === '' || $shortLabel === 'Exact variant unavailable') {
                $shortLabel = $label;
            }

            $sku = trim((string) ($item->sku ?: $item->catalog_sku ?: ''));

            $lines[] = [
                'label' => $label,
                'short_label' => $shortLabel,
                'sku' => $sku,
                'qty' => $item->qty !== null ? (int) $item->qty : null,
            ];
        }

        return $lines;
    }

    /**
     * @param  list<array{label: string, qty: ?int}>  $lines
     */
    public static function compact(array $lines): string
    {
        if ($lines === []) {
            return 'Product data missing';
        }

        $first = $lines[0];
        $head = $first['qty'] !== null
            ? $first['label'].' · '.$first['qty'].' Q'
            : $first['label'];
        $extra = count($lines) - 1;

        return $extra > 0 ? $head.' +'.$extra : $head;
    }
}
