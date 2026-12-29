<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Enums\OutboxEventStatus;
use App\Enums\ShiprocketTrackNormalized;
use App\Enums\StatutoryInvoiceChannel;
use App\Enums\StatutoryInvoiceSourceType;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\OutboxEvent;
use App\Models\Shipment;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Ramsey\Uuid\Uuid;

class HardwareFulfilmentCallbackOutboxWriter
{
    public const EVENT_TYPE = 'hardware.box.callback';

    public const AGGREGATE_TYPE = 'hardware_fulfilment';

    /**
     * @return list<HardwareFulfilmentState>
     */
    public static function callbackWorthyStates(): array
    {
        return [
            HardwareFulfilmentState::SerialsAllocated,
            HardwareFulfilmentState::InvoiceIssued,
            HardwareFulfilmentState::ShipmentCreated,
            HardwareFulfilmentState::AwbAssigned,
            HardwareFulfilmentState::Shipped,
        ];
    }

    public static function idempotencyKey(HardwareFulfilment $fulfilment, HardwareFulfilmentState $state): string
    {
        return 'hardware:box-callback:'.$fulfilment->id.':'.$state->value;
    }

    public function enqueue(HardwareFulfilment $fulfilment, HardwareFulfilmentEvent $event): ?OutboxEvent
    {
        if (HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Frozen pending hardware orders cannot enqueue Box callbacks.',
            ]);
        }

        $state = $event->to_state;
        if (! in_array($state, self::callbackWorthyStates(), true)) {
            return null;
        }

        if ($state === HardwareFulfilmentState::Shipped
            && $fulfilment->state !== HardwareFulfilmentState::Shipped) {
            return null;
        }

        $eventId = (string) Str::uuid();

        return OutboxEvent::query()->firstOrCreate(
            ['idempotency_key' => self::idempotencyKey($fulfilment, $state)],
            [
                'event_type' => self::EVENT_TYPE,
                'aggregate_type' => self::AGGREGATE_TYPE,
                'aggregate_id' => $fulfilment->id,
                'payload' => HardwareFulfilmentCallbackPayload::build($fulfilment, $event, $eventId),
                'status' => OutboxEventStatus::Pending,
                'attempts' => 0,
                'available_at' => now(),
            ],
        );
    }

    public static function deliveredIdempotencyKey(int $fulfilmentId, int $shipmentId): string
    {
        return 'hardware:box-callback:'.$fulfilmentId.':delivered:'.$shipmentId;
    }

    /**
     * Enqueue the one-time `delivered` callback for a RadiumBox shipment.
     * An existing row with the same key is returned untouched, whatever its status.
     */
    public function enqueueDelivered(Shipment $shipment): ?OutboxEvent
    {
        if (trim((string) $shipment->provider_track_normalized) !== ShiprocketTrackNormalized::Delivered->value
            || trim((string) $shipment->awb) === ''
            || $shipment->isExternal()) {
            return null;
        }

        if (ShiprocketTrackingNormalizer::indicatesMisnormalizedDeliveredRaw(
            $shipment->provider_track_status,
            $shipment->last_scan_activity,
        )) {
            return null;
        }

        $fulfilment = $shipment->hardware_fulfilment_id !== null
            ? HardwareFulfilment::query()->with('commerceOrder')->find($shipment->hardware_fulfilment_id)
            : HardwareFulfilment::query()->with('commerceOrder')->where('shipment_id', $shipment->id)->first();

        if ($fulfilment === null || ! $this->acceptsDeliveredCallback($fulfilment, $shipment)) {
            return null;
        }

        $key = self::deliveredIdempotencyKey((int) $fulfilment->id, (int) $shipment->id);

        return OutboxEvent::query()->firstOrCreate(
            ['idempotency_key' => $key],
            [
                'event_type' => self::EVENT_TYPE,
                'aggregate_type' => self::AGGREGATE_TYPE,
                'aggregate_id' => $fulfilment->id,
                'payload' => HardwareFulfilmentCallbackPayload::buildDelivered(
                    $fulfilment,
                    $shipment,
                    Uuid::uuid5(Uuid::NAMESPACE_URL, $key)->toString(),
                ),
                'status' => OutboxEventStatus::Pending,
                'attempts' => 0,
                'available_at' => now(),
            ],
        );
    }

    private function acceptsDeliveredCallback(HardwareFulfilment $fulfilment, Shipment $shipment): bool
    {
        if ($fulfilment->channel !== StatutoryInvoiceChannel::RadiumBoxCom
            || (string) $fulfilment->source_type !== StatutoryInvoiceSourceType::CommerceOrder->value
            || trim((string) $fulfilment->idempotency_key) === '') {
            return false;
        }

        // AWB binding persists the first track before the fulfilment leaves SHIPMENT_CREATED.
        if (! in_array($fulfilment->state, [
            HardwareFulfilmentState::ShipmentCreated,
            HardwareFulfilmentState::AwbAssigned,
            HardwareFulfilmentState::Shipped,
            HardwareFulfilmentState::Synced,
        ], true)) {
            return false;
        }

        if ($fulfilment->shipment_id !== null && (int) $fulfilment->shipment_id !== (int) $shipment->id) {
            return false;
        }

        if (HardwareFulfilmentCallbackPayload::deliveredProviderShipmentId($fulfilment, $shipment) === '') {
            return false;
        }

        $sourceId = trim((string) $fulfilment->source_id);
        if ($sourceId === ''
            || HardwareFulfilmentEligibility::isFrozenForFulfilment($sourceId, $fulfilment->commerceOrder)
            || HardwareFulfilmentEligibility::isHoldSourceId($sourceId)
            || HardwareFulfilmentEligibility::isBlockedUntilAuthorized($sourceId)
            || HardwareFulfilmentEligibility::metadataShowsHold($fulfilment->metadata)
            || HardwareFulfilmentEligibility::metadataShowsCancelled($fulfilment->metadata)) {
            return false;
        }

        try {
            HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);
        } catch (ValidationException) {
            return false;
        }

        return true;
    }
}
