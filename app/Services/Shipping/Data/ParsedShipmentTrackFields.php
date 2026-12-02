<?php

namespace App\Services\Shipping\Data;

use Carbon\Carbon;

final class ParsedShipmentTrackFields
{
    public function __construct(
        public readonly ?string $lastScanActivity = null,
        public readonly ?string $lastScanLocation = null,
        public readonly ?Carbon $lastScanAt = null,
        public readonly ?Carbon $providerEddAt = null,
        public readonly ?Carbon $providerDeliveredAt = null,
        public readonly ?string $trackingUrl = null,
    ) {}
}
