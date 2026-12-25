<?php

namespace App\Services\Customer360;

use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Order;

final class GoogleBusinessReviewLocator
{
    public const BRANCH_MUMBAI = 'mumbai';

    public const BRANCH_DELHI = 'delhi';

    /** @var list<string> */
    private const MUMBAI_STATES = [
        'MAHARASHTRA',
        'GUJARAT',
        'GOA',
        'DADRA AND NAGAR HAVELI',
        'DAMAN AND DIU',
        'DADRA AND NAGAR HAVELI AND DAMAN AND DIU',
        'DNHDD',
        'MADHYA PRADESH',
        'CHHATTISGARH',
        'CHATTISGARH',
        'KARNATAKA',
        'TELANGANA',
        'ANDHRA PRADESH',
        'TAMIL NADU',
        'KERALA',
        'PUDUCHERRY',
        'PONDICHERRY',
    ];

    /** @var list<string> */
    private const DELHI_STATES = [
        'DELHI',
        'NEW DELHI',
        'NCT OF DELHI',
        'HARYANA',
        'PUNJAB',
        'CHANDIGARH',
        'UTTAR PRADESH',
        'UTTARAKHAND',
        'UTTARANCHAL',
        'HIMACHAL PRADESH',
        'JAMMU AND KASHMIR',
        'JAMMU & KASHMIR',
        'LADAKH',
        'RAJASTHAN',
        'BIHAR',
        'JHARKHAND',
        'WEST BENGAL',
        'ODISHA',
        'ORISSA',
        'ASSAM',
        'ARUNACHAL PRADESH',
        'MANIPUR',
        'MEGHALAYA',
        'MIZORAM',
        'NAGALAND',
        'SIKKIM',
        'TRIPURA',
    ];

    public function mumbaiUrl(): ?string
    {
        return $this->safeUrl((string) config('services.reviews.google_business_mumbai_url', ''));
    }

    public function delhiUrl(): ?string
    {
        return $this->safeUrl((string) config('services.reviews.google_business_delhi_url', ''));
    }

    public function urlForBranch(string $branch): ?string
    {
        return $branch === self::BRANCH_DELHI ? $this->delhiUrl() : $this->mumbaiUrl();
    }

    /**
     * @return array{branch: string, url: string, mumbai_url: string, delhi_url: string}|null
     */
    public function resolve(Order $order, ?string $overrideBranch = null): ?array
    {
        $mumbai = $this->mumbaiUrl();
        $delhi = $this->delhiUrl();
        if ($mumbai === null || $delhi === null) {
            $legacy = $this->safeUrl((string) config('services.reviews.google_business_url', ''));
            if ($legacy === null) {
                return null;
            }

            return [
                'branch' => self::BRANCH_MUMBAI,
                'url' => $legacy,
                'mumbai_url' => $legacy,
                'delhi_url' => $legacy,
            ];
        }

        $branch = $this->normalizeBranch($overrideBranch) ?? $this->recommendedBranch($order);

        return [
            'branch' => $branch,
            'url' => $branch === self::BRANCH_DELHI ? $delhi : $mumbai,
            'mumbai_url' => $mumbai,
            'delhi_url' => $delhi,
        ];
    }

    public function recommendedBranch(Order $order): string
    {
        $commerce = $this->commerceOrder($order);
        $fromBranch = $this->branchFromCode(
            (string) ($commerce?->branch_code ?? ''),
            $this->fulfilmentBranchHint($order),
        );
        if ($fromBranch !== null) {
            return $fromBranch;
        }

        $state = $this->customerState($order, $commerce);
        $fromState = $this->branchFromState($state);
        if ($fromState !== null) {
            return $fromState;
        }

        $fromPin = $this->branchFromPincode($this->customerPincode($commerce));
        if ($fromPin !== null) {
            return $fromPin;
        }

        return self::BRANCH_MUMBAI;
    }

    public function normalizeBranch(?string $branch): ?string
    {
        $value = strtolower(trim((string) $branch));

        return in_array($value, [self::BRANCH_MUMBAI, self::BRANCH_DELHI], true) ? $value : null;
    }

    private function commerceOrder(Order $order): ?CommerceOrder
    {
        return CommerceOrder::query()
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_order_id', (string) $order->order_id)
                    ->orWhere('source_id', (string) $order->order_id);
            })
            ->orderByDesc('id')
            ->first();
    }

    private function fulfilmentBranchHint(Order $order): string
    {
        $fulfilment = HardwareFulfilment::query()
            ->where('source_id', $order->order_id)
            ->orderByDesc('id')
            ->first();

        return trim((string) ($fulfilment->issuer_location ?? ''));
    }

    private function branchFromCode(string ...$hints): ?string
    {
        foreach ($hints as $hint) {
            $value = strtoupper(trim($hint));
            if ($value === '') {
                continue;
            }
            if (str_contains($value, 'MUMBAI') || str_contains($value, 'BOM')) {
                return self::BRANCH_MUMBAI;
            }
            if (str_contains($value, 'DELHI') || str_contains($value, 'DEL')) {
                return self::BRANCH_DELHI;
            }
        }

        return null;
    }

    private function customerState(Order $order, ?CommerceOrder $commerce): string
    {
        $candidates = [
            $commerce?->billing_state,
            $commerce?->place_of_supply_state,
            is_array($commerce?->billing_address_structured) ? ($commerce->billing_address_structured['state'] ?? null) : null,
            is_array($commerce?->shipping_address_structured) ? ($commerce->shipping_address_structured['state'] ?? null) : null,
            is_array($commerce?->metadata) ? ($commerce->metadata['source_state'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            $state = strtoupper(trim((string) $candidate));
            if ($state !== '') {
                return $state;
            }
        }

        return '';
    }

    private function customerPincode(?CommerceOrder $commerce): string
    {
        $candidates = [
            is_array($commerce?->billing_address_structured) ? ($commerce->billing_address_structured['pincode'] ?? null) : null,
            is_array($commerce?->shipping_address_structured) ? ($commerce->shipping_address_structured['pincode'] ?? null) : null,
        ];

        foreach ($candidates as $candidate) {
            $pin = preg_replace('/\D+/', '', (string) $candidate) ?? '';
            if (strlen($pin) >= 2) {
                return $pin;
            }
        }

        return '';
    }

    private function branchFromState(string $state): ?string
    {
        if ($state === '') {
            return null;
        }

        foreach (self::MUMBAI_STATES as $mumbai) {
            if ($state === $mumbai || str_contains($state, $mumbai)) {
                return self::BRANCH_MUMBAI;
            }
        }

        foreach (self::DELHI_STATES as $delhi) {
            if ($state === $delhi || str_contains($state, $delhi)) {
                return self::BRANCH_DELHI;
            }
        }

        return null;
    }

    private function branchFromPincode(string $pincode): ?string
    {
        if ($pincode === '') {
            return null;
        }

        $prefix2 = (int) substr($pincode, 0, 2);
        $prefix1 = (int) substr($pincode, 0, 1);

        if (in_array($prefix1, [4, 5, 6], true) || ($prefix2 >= 36 && $prefix2 <= 39)) {
            return self::BRANCH_MUMBAI;
        }

        if (in_array($prefix1, [1, 2, 7, 8], true) || ($prefix2 >= 30 && $prefix2 <= 34)) {
            return self::BRANCH_DELHI;
        }

        return null;
    }

    private function safeUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return null;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        return $url;
    }
}
