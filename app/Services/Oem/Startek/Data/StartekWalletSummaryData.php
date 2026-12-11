<?php

namespace App\Services\Oem\Startek\Data;

final class StartekWalletSummaryData
{
    /**
     * @param  array<string, float|null>  $discountedPrices
     * @param  array<string, float|null>  $listPrices
     */
    public function __construct(
        public readonly float $availableCredit,
        public readonly array $listPrices,
        public readonly array $discountedPrices,
        public readonly ?string $selfDiscountPercent,
        public readonly ?string $otherDiscountPercent,
        public readonly bool $fromCache,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'available_credit' => $this->availableCredit,
            'list_prices' => $this->listPrices,
            'discounted_prices' => $this->discountedPrices,
            'self_discount_percent' => $this->selfDiscountPercent,
            'other_discount_percent' => $this->otherDiscountPercent,
            'from_cache' => $this->fromCache,
        ];
    }
}