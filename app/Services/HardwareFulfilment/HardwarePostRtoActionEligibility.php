<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentSerialStatus;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\HardwareFulfilmentSerial;
use App\Models\Shipment;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Post-RTO hardware actions apply after the original serial was released and the
 * fulfilment would otherwise remain in Needs Action / Awaiting Serial.
 */
final class HardwarePostRtoActionEligibility
{
    public function __construct(
        private readonly HardwareReturnSerialReleaseEligibility $returnRelease,
    ) {}

    public function isEligible(HardwareFulfilment $fulfilment): bool
    {
        return $this->ineligibilityMessage($fulfilment) === null;
    }

    public function assertEligible(HardwareFulfilment $fulfilment): void
    {
        $message = $this->ineligibilityMessage($fulfilment);
        if ($message === null) {
            return;
        }

        throw ValidationException::withMessages([
            'fulfilment' => $message,
        ]);
    }

    public function hasActiveAllocatedSerials(HardwareFulfilment $fulfilment): bool
    {
        return $this->activeAllocatedSerials($fulfilment)->isNotEmpty();
    }

    /**
     * Standalone refund after RTO return processing: verified courier RTO plus return serial release, zero active serials.
     */
    public function qualifiesReturnedRtoForStandaloneRefund(HardwareFulfilment $fulfilment): bool
    {
        if ($this->hasActiveAllocatedSerials($fulfilment)) {
            return false;
        }

        if (! $this->hasReturnSerialReleaseEvent($fulfilment)) {
            return false;
        }

        return $this->hasVerifiedShipmentRtoEvidence($fulfilment);
    }

    public function hasReturnSerialReleaseEvent(HardwareFulfilment $fulfilment): bool
    {
        $fulfilment->loadMissing('events');

        if ($fulfilment->relationLoaded('events')) {
            foreach ($fulfilment->events as $event) {
                if (($event->payload['reason'] ?? null) === HardwareReturnSerialReleaseService::EVENT_REASON) {
                    return true;
                }
            }
        }

        return HardwareFulfilmentEvent::query()
            ->where('hardware_fulfilment_id', $fulfilment->id)
            ->where('payload->reason', HardwareReturnSerialReleaseService::EVENT_REASON)
            ->exists();
    }

    public function hasVerifiedShipmentRtoEvidence(HardwareFulfilment $fulfilment): bool
    {
        return $this->shipmentIndicatesRto($fulfilment);
    }

    /**
     * @return Collection<int, HardwareFulfilmentSerial>
     */
    public function activeAllocatedSerials(HardwareFulfilment $fulfilment): Collection
    {
        return $this->returnRelease->allocatedSerials($fulfilment);
    }

    private function ineligibilityMessage(HardwareFulfilment $fulfilment): ?string
    {
        if (! $this->isOpenNeedsActionCandidate($fulfilment)) {
            return 'This fulfilment is already closed or is not awaiting post-RTO resolution.';
        }

        if ($this->hasActiveAllocatedSerials($fulfilment)) {
            return 'Post-RTO actions require zero active allocated serials. Receive and release the return serial first.';
        }

        if (! $this->hasRtoEvidence($fulfilment)) {
            return 'Post-RTO actions are only available for RTO fulfilments or after an RTO return serial release.';
        }

        return null;
    }

    private function isOpenNeedsActionCandidate(HardwareFulfilment $fulfilment): bool
    {
        $state = $fulfilment->state;
        if ($state === null || $state->isTerminal() || $state->isPostRtoResolution()) {
            return false;
        }

        if (in_array($state, [
            HardwareFulfilmentState::CancelledHistoricalDuplicate,
            HardwareFulfilmentState::CancelledPreShipment,
        ], true)) {
            return false;
        }

        $resolution = trim((string) ($fulfilment->metadata['post_rto_resolution'] ?? ''));
        if ($resolution !== '') {
            return false;
        }

        return true;
    }

    private function hasRtoEvidence(HardwareFulfilment $fulfilment): bool
    {
        if ($this->hasVerifiedShipmentRtoEvidence($fulfilment)) {
            return true;
        }

        return $this->hasReturnSerialReleaseEvent($fulfilment);
    }

    private function shipmentIndicatesRto(HardwareFulfilment $fulfilment): bool
    {
        $shipment = $this->shipment($fulfilment);
        if ($shipment === null) {
            return false;
        }

        $haystack = strtolower(trim(implode(' ', array_filter([
            (string) $shipment->provider_track_status,
            (string) $shipment->last_scan_activity,
            (string) $shipment->provider_track_normalized,
        ], static fn (string $part): bool => trim($part) !== ''))));

        $normalized = strtolower(trim((string) ($shipment->provider_track_normalized ?? '')));

        return $normalized === ShiprocketTrackNormalized::Rto->value
            || ShiprocketTrackingNormalizer::indicatesRto($haystack);
    }

    private function shipment(HardwareFulfilment $fulfilment): ?Shipment
    {
        $fulfilment->loadMissing('shipment');
        if ($fulfilment->shipment !== null) {
            return $fulfilment->shipment;
        }

        if ($fulfilment->shipment_id === null) {
            return null;
        }

        return Shipment::query()->find($fulfilment->shipment_id);
    }
}