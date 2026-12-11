<?php

namespace App\Services\Oem\Startek\Data;

final class StartekRenewalQuoteData
{
    /**
     * @param  list<string>  $serials
     */
    public function __construct(
        public readonly array $serials,
        public readonly string $plan,
        public readonly int $selfCount,
        public readonly int $otherCount,
        public readonly ?string $subscriptionTypeLabel,
        public readonly float $selfPrice,
        public readonly float $otherPrice,
        public readonly float $discountSelf,
        public readonly float $discountOther,
        public readonly float $gst,
        public readonly float $totalPayable,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'serials' => $this->serials,
            'plan' => $this->plan,
            'self_count' => $this->selfCount,
            'other_count' => $this->otherCount,
            'subscription_type' => $this->subscriptionTypeLabel,
            'self_price' => $this->selfPrice,
            'other_price' => $this->otherPrice,
            'discount_self' => $this->discountSelf,
            'discount_other' => $this->discountOther,
            'gst' => $this->gst,
            'total_payable' => $this->totalPayable,
        ];
    }
}