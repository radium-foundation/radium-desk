<?php

namespace App\Services\Oem\Startek\Data;

final class StartekDeviceInfoData
{
    public function __construct(
        public readonly string $serial,
        public readonly ?string $deviceCode,
        public readonly ?string $firmware,
        public readonly ?string $validityRaw,
        public readonly ?string $validityDate,
        public readonly ?string $warrantyRaw,
        public readonly ?string $warrantyDate,
        public readonly bool $isBlocked,
        public readonly ?string $lastRegistration,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'serial' => $this->serial,
            'device_code' => $this->deviceCode,
            'firmware' => $this->firmware,
            'validity_raw' => $this->validityRaw,
            'validity_date' => $this->validityDate,
            'warranty_raw' => $this->warrantyRaw,
            'warranty_date' => $this->warrantyDate,
            'is_blocked' => $this->isBlocked,
            'last_registration' => $this->lastRegistration,
        ];
    }
}