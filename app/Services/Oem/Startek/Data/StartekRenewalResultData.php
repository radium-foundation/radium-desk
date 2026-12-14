<?php

namespace App\Services\Oem\Startek\Data;

final class StartekRenewalResultData
{
    public const STATUS_PREVIEW = 'preview';

    public const STATUS_RENEWED = 'renewed';

    public const STATUS_INELIGIBLE = 'ineligible';

    public const STATUS_FAILED = 'failed';

    public const STATUS_UNCERTAIN = 'uncertain';

    /**
     * @param  array<string, mixed>|null  $quote
     * @param  array<string, mixed>|null  $device
     */
    public function __construct(
        public readonly string $serial,
        public readonly string $plan,
        public readonly string $status,
        public readonly ?string $oemReference,
        public readonly ?string $previousValidityDate,
        public readonly ?string $newValidityDate,
        public readonly float $totalPayable,
        public readonly ?float $walletBefore,
        public readonly ?float $walletAfter,
        public readonly string $message,
        public readonly bool $dryRun,
        public readonly bool $renewalAllowed,
        public readonly ?string $previewToken = null,
        public readonly ?array $quote = null,
        public readonly ?array $device = null,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'serial' => $this->serial,
            'plan' => $this->plan,
            'status' => $this->status,
            'oem_reference' => $this->oemReference,
            'previous_validity_date' => $this->previousValidityDate,
            'new_validity_date' => $this->newValidityDate,
            'total_payable' => $this->totalPayable,
            'wallet_before' => $this->walletBefore,
            'wallet_after' => $this->walletAfter,
            'message' => $this->message,
            'dry_run' => $this->dryRun,
            'renewal_allowed' => $this->renewalAllowed,
            'preview_token' => $this->previewToken,
            'quote' => $this->quote,
            'device' => $this->device,
        ];
    }
}
