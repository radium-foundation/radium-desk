<?php

namespace App\Services\Shipping;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\Shipment;
use App\Services\Shipping\Data\ShiprocketTrackResult;

final class ShipmentProviderTrackRefreshService
{
    public const RESULT_UPDATED = 'updated';

    public const RESULT_SKIPPED_TERMINAL = 'skipped_terminal';

    public const RESULT_SKIPPED_COOLDOWN = 'skipped_cooldown';

    public const RESULT_INVALID_AWB = 'invalid_awb';

    public const RESULT_SKIPPED_PROVIDER = 'skipped_provider';

    public function __construct(
        private readonly ShiprocketGateway $gateway,
        private readonly ShipmentProviderTrackPersister $persister,
    ) {}

    public function refresh(Shipment $shipment, bool $respectCooldown = true): string
    {
        if ($this->gateway instanceof NullShiprocketGateway) {
            return self::RESULT_SKIPPED_PROVIDER;
        }

        if ($shipment->isExternal()) {
            return self::RESULT_SKIPPED_TERMINAL;
        }

        $awb = trim((string) $shipment->awb);
        if ($awb === '') {
            return self::RESULT_INVALID_AWB;
        }

        if ($this->isTerminal($shipment)) {
            return self::RESULT_SKIPPED_TERMINAL;
        }

        if ($respectCooldown && $this->withinCooldown($shipment)) {
            return self::RESULT_SKIPPED_COOLDOWN;
        }

        if ($this->isCancelledFulfilment($shipment)) {
            return self::RESULT_SKIPPED_TERMINAL;
        }

        try {
            $track = $this->trackForShipment($shipment, $awb);
        } catch (ShiprocketRetryableException $exception) {
            throw $exception;
        } catch (ShiprocketNonRetryableException) {
            return self::RESULT_INVALID_AWB;
        }

        if ($track->error !== null && trim($track->error) !== '' && $track->retryable) {
            throw new ShiprocketRetryableException((string) $track->error);
        }

        if ($track->status === 'rejected' || ($track->error !== null && ! $track->retryable)) {
            return self::RESULT_INVALID_AWB;
        }

        $normalized = ShiprocketTrackingNormalizer::normalize($track);
        $this->persister->persist($shipment, $track, $normalized);

        return self::RESULT_UPDATED;
    }

    public function isTerminal(Shipment $shipment): bool
    {
        return trim((string) $shipment->provider_track_normalized) === ShiprocketTrackNormalized::Delivered->value;
    }

    public function withinCooldown(Shipment $shipment): bool
    {
        $trackedAt = $shipment->provider_tracked_at;
        if ($trackedAt === null) {
            return false;
        }

        $hours = (int) config('hardware_shipment_tracking.awb_cooldown_hours', 6);

        return $trackedAt->greaterThan(now()->subHours($hours));
    }

    private function isCancelledFulfilment(Shipment $shipment): bool
    {
        $shipment->loadMissing('hardwareFulfilment');
        $state = $shipment->hardwareFulfilment?->state;

        return $state !== null && in_array($state, [
            HardwareFulfilmentState::CancelledHistoricalDuplicate,
            HardwareFulfilmentState::CancelledPreShipment,
        ], true);
    }

    private function trackForShipment(Shipment $shipment, string $awb): ShiprocketTrackResult
    {
        $context = ShiprocketApiAuditContext::fromShipment($shipment);

        return ShiprocketApiAuditScope::run(
            $context,
            fn () => $this->gateway->trackByAwb($awb),
        );
    }
}
