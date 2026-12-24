<?php

namespace App\Services;

use App\Enums\CommercialState;
use App\Enums\SerialInsightStatus;
use App\Enums\ServiceCaseCloseReasonForClosing;
use App\Models\Incident;
use App\Models\Order;
use App\Services\Commercial\CommercialStateResolver;
use App\Services\HardwareFulfilment\HardwareSupportOrderIdentitySyncService;
use App\Services\SerialValidation\SerialInsightService;
use App\Services\SerialValidation\SerialPlaceholderService;
use Illuminate\Validation\ValidationException;

class ServiceCaseCloseRequirementService
{
    public function __construct(
        private readonly SerialPlaceholderService $placeholderService,
        private readonly SerialInsightService $serialInsightService,
        private readonly CommercialStateResolver $commercialStateResolver,
        private readonly HardwareSupportOrderIdentitySyncService $hardwareSupportOrderIdentitySync,
    ) {}

    /**
     * @return array<string, string>
     */
    public function validate(
        Incident $incident,
        bool $serialNumberUnavailable,
        bool $referenceNumberUnavailable,
        ?ServiceCaseCloseReasonForClosing $reasonForClosing = null,
    ): array {
        $messages = [];
        $skipIdentityRequirements = $this->shouldSkipIdentityRequirements($incident, $reasonForClosing);

        if (! $referenceNumberUnavailable && ! $skipIdentityRequirements && ! filled(trim((string) $incident->reference_no))) {
            $messages['reference_no'] = 'Reference Number is required before closing this service case.';
        }

        $order = $incident->order;

        if (! $serialNumberUnavailable && ! $skipIdentityRequirements && ! $this->skipsHardwareCloseRequirements($order)) {
            if ($order === null || ! filled(trim((string) $order->serial_number))) {
                $messages['serial_number'] = 'Serial Number is required before closing this service case.';
            } elseif ($this->placeholderService->isPlaceholder((string) $order->serial_number)) {
                $messages['serial_number'] = 'Serial Number is required before closing this service case.';
            } elseif ($this->serialNeedsCorrection($order)) {
                $messages['serial_number'] = 'Serial number must be verified or corrected before closing this service case.';
            }
        }

        return $messages;
    }

    private function shouldSkipIdentityRequirements(
        Incident $incident,
        ?ServiceCaseCloseReasonForClosing $reasonForClosing,
    ): bool {
        if ($reasonForClosing === ServiceCaseCloseReasonForClosing::CustomerCancelled) {
            return true;
        }

        if (! $this->commercialStateResolver->enabled()) {
            return false;
        }

        return $this->commercialStateResolver->forIncident($incident)->state === CommercialState::RefundCompleted;
    }

    private function skipsHardwareCloseRequirements(?Order $order): bool
    {
        if ($order === null) {
            return false;
        }

        return $order->isInquiryOrder() || $order->isRemoteSupportOrder();
    }

    private function serialNeedsCorrection(Order $order): bool
    {
        if ($this->hardwareSupportOrderIdentitySync->supportOrderSerialTrustedByDeskInventory($order)) {
            return false;
        }

        $insight = $this->serialInsightService->analyze($order);

        return in_array($insight->status, [
            SerialInsightStatus::Suspicious,
            SerialInsightStatus::Warning,
        ], true);
    }

    /**
     * @throws ValidationException
     */
    public function ensureRequirementsMet(
        Incident $incident,
        bool $serialNumberUnavailable,
        bool $referenceNumberUnavailable,
        ?ServiceCaseCloseReasonForClosing $reasonForClosing = null,
    ): void {
        $messages = $this->validate(
            $incident,
            $serialNumberUnavailable,
            $referenceNumberUnavailable,
            $reasonForClosing,
        );

        if ($messages !== []) {
            throw ValidationException::withMessages($messages);
        }
    }
}
