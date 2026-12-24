<?php

namespace App\Support\Oem;

use App\Models\Order;

/**
 * Maps resolved Desk device models to OEM warranty-check vendors.
 * Does not alter device model resolution on orders.
 */
final class OemWarrantyCheckVendorResolver
{
    public function resolveForOrder(Order $order): ?OemWarrantyCheckVendor
    {
        $model = $this->normalizeModelName($order->displayDeviceModelName());

        if ($model === null) {
            return null;
        }

        if (str_starts_with($model, 'fm 220')) {
            return OemWarrantyCheckVendor::Startek;
        }

        if ($this->isMarc11Model($model)) {
            return OemWarrantyCheckVendor::Mantra;
        }

        return match ($model) {
            'mis 100', 'mfs 110' => OemWarrantyCheckVendor::Mantra,
            'mso e3' => OemWarrantyCheckVendor::Morpho,
            'pb 1000' => null,
            default => null,
        };
    }

    private function normalizeModelName(?string $modelName): ?string
    {
        if (! filled($modelName)) {
            return null;
        }

        $collapsed = preg_replace('/\s+/', ' ', strtolower(trim($modelName)));

        return is_string($collapsed) && $collapsed !== '' ? $collapsed : null;
    }

    private function isMarc11Model(string $model): bool
    {
        $compact = str_replace(' ', '', $model);

        return in_array($compact, ['marc11', 'marc11l1'], true)
            || in_array($model, ['marc 11', 'marc 11 l1'], true);
    }
}
