<?php

namespace App\Services\Oem\Startek\Data;

final class StartekActivationResultData
{
    public const STATUS_PREVIEW = 'preview';

    public const STATUS_SUCCESS = 'success';

    public const STATUS_ALREADY_ACTIVE = 'already_active';

    public const STATUS_RENEWAL_REQUIRED = 'renewal_required';

    public const STATUS_BLOCKED = 'blocked';

    public const STATUS_INELIGIBLE = 'ineligible';

    public const STATUS_INVALID_SERIAL = 'invalid_serial';

    public const STATUS_INSUFFICIENT_BALANCE = 'insufficient_balance';

    public const STATUS_ERROR = 'error';

    /**
     * @param  array<string, mixed>  $previewFormFields
     * @param  array<string, mixed>  $device
     */
    public function __construct(
        public readonly string $serial,
        public readonly string $status,
        public readonly ?string $oemReference,
        public readonly ?string $validityDate,
        public readonly ?string $message,
        public readonly bool $dryRun,
        public readonly array $previewFormFields = [],
        public readonly array $device = [],
        public readonly bool $activationAllowed = false,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'serial' => $this->serial,
            'status' => $this->status,
            'oem_reference' => $this->oemReference,
            'validity_date' => $this->validityDate,
            'message' => $this->message,
            'dry_run' => $this->dryRun,
            'preview_form_fields' => $this->previewFormFields,
            'device' => $this->device,
            'activation_allowed' => $this->activationAllowed,
        ];
    }
}
