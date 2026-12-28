<?php

namespace App\Services\Hardware;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwareFulfilmentServiceCaseSyncService;
use App\Services\HardwareFulfilment\HardwareFulfilmentWorkflowService;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseEligibility;
use App\Services\HardwareFulfilment\HardwareReturnSerialReleaseService;
use App\Services\HardwareFulfilment\HardwareSupportOrderIdentitySyncService;
use App\Services\Shipping\ShiprocketApiAuditContext;
use App\Services\Shipping\ShiprocketApiAuditScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HardwarePrePickupCancellationService
{
    public const EVENT_REASON = 'hardware_pre_pickup_cancellation';

    public const AUDIT_EVENT = 'hw.fulfilment.pre_pickup_cancelled';

    /** @var list<ShiprocketTrackNormalized> */
    private const BLOCKED_TRACK_NORMALIZED = [
        ShiprocketTrackNormalized::PickedUp,
        ShiprocketTrackNormalized::InTransit,
        ShiprocketTrackNormalized::OutForDelivery,
        ShiprocketTrackNormalized::Delivered,
        ShiprocketTrackNormalized::Rto,
        ShiprocketTrackNormalized::Ndr,
    ];

    /** @var list<HardwareFulfilmentState> */
    private const ALLOWED_FULFILMENT_STATES = [
        HardwareFulfilmentState::SerialsAllocated,
        HardwareFulfilmentState::InvoiceIssued,
        HardwareFulfilmentState::ShipmentCreated,
        HardwareFulfilmentState::AwbAssigned,
    ];

    public function __construct(
        private readonly HardwareReturnSerialReleaseEligibility $serials,
        private readonly HardwareReturnSerialReleaseService $serialRelease,
        private readonly HardwareFulfilmentWorkflowService $workflow,
        private readonly ShiprocketGateway $gateway,
        private readonly HardwareFulfilmentServiceCaseSyncService $serviceCaseSync,
        private readonly HardwareSupportOrderIdentitySyncService $supportOrderIdentitySync,
    ) {}

    public function isEligible(HardwareFulfilment $fulfilment): bool
    {
        return $this->ineligibilityMessage($fulfilment) === null;
    }

    public function ineligibilityMessage(HardwareFulfilment $fulfilment): ?string
    {
        $fulfilment->loadMissing(['shipment', 'serials']);

        if (! in_array($fulfilment->state, self::ALLOWED_FULFILMENT_STATES, true)) {
            return 'Cancel Before Pickup is only available before the parcel is shipped.';
        }

        if ($this->serials->allocatedSerials($fulfilment)->isEmpty()) {
            return 'No allocated serials are available to return to stock.';
        }

        $shipment = $this->resolveShipment($fulfilment);
        if ($shipment !== null) {
            if ($shipment->provider_delivered_at !== null || $shipment->dispatched_at !== null) {
                return 'This shipment has already left the warehouse or been delivered.';
            }

            $normalized = ShiprocketTrackNormalized::tryFrom(
                strtolower(trim((string) $shipment->provider_track_normalized)),
            );
            if ($normalized !== null && in_array($normalized, self::BLOCKED_TRACK_NORMALIZED, true)) {
                return 'Courier tracking shows the parcel is no longer waiting for pickup.';
            }
        }

        return null;
    }

    /**
     * @return array{message: string, invoice_url: ?string, order_url: ?string}
     */
    public function cancel(User $actor, HardwareFulfilment $fulfilment, string $reason): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'reason' => 'A cancellation reason is required.',
            ]);
        }

        if (mb_strlen($reason) > 500) {
            throw ValidationException::withMessages([
                'reason' => 'Reason may not be longer than 500 characters.',
            ]);
        }

        $blocker = $this->ineligibilityMessage($fulfilment);
        if ($blocker !== null) {
            throw ValidationException::withMessages([
                'fulfilment' => $blocker,
            ]);
        }

        return DB::transaction(function () use ($actor, $fulfilment, $reason): array {
            $locked = HardwareFulfilment::query()
                ->whereKey($fulfilment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $blocker = $this->ineligibilityMessage($locked);
            if ($blocker !== null) {
                throw ValidationException::withMessages([
                    'fulfilment' => $blocker,
                ]);
            }

            $shipment = $this->resolveShipment($locked);
            $shiprocketCancelled = false;

            if ($shipment !== null && $this->shouldCancelOnShiprocket($shipment)) {
                $externalOrderId = trim((string) $shipment->external_order_id);
                if ($externalOrderId === '') {
                    throw ValidationException::withMessages([
                        'fulfilment' => 'Shiprocket order id is missing; cannot cancel this shipment safely.',
                    ]);
                }

                $context = ShiprocketApiAuditContext::fromShipment($shipment);
                $result = ShiprocketApiAuditScope::run(
                    $context,
                    fn () => $this->gateway->cancelOrders([$externalOrderId]),
                );

                $error = trim((string) ($result->error ?? ''));
                if ($error !== '') {
                    throw ValidationException::withMessages([
                        'fulfilment' => $error,
                    ]);
                }

                if (strtolower(trim($result->status)) !== 'cancelled') {
                    throw ValidationException::withMessages([
                        'fulfilment' => 'Shiprocket did not confirm cancellation. Parcel was not restocked.',
                    ]);
                }

                $shiprocketCancelled = true;
                $this->markShipmentCancelled($shipment);
            }

            $returnedSerialNumbers = $this->serials->allocatedSerials($locked)
                ->map(static fn ($row): string => trim((string) ($row->serial_number ?? '')))
                ->filter(static fn (string $value): bool => $value !== '')
                ->values()
                ->all();

            $this->serialRelease->releaseForPrePickupCancellation($actor, $locked, $reason);

            $closed = $this->workflow->transition(
                $locked->fresh() ?? $locked,
                HardwareFulfilmentState::CancelledPreShipment,
                actorType: 'user',
                actorId: $actor->id,
                payload: [
                    'reason' => self::EVENT_REASON,
                    'operator_reason' => $reason,
                    'shiprocket_order_cancelled' => $shiprocketCancelled,
                ],
            );

            $this->recordServiceCaseNote($actor, $closed, $reason, $shiprocketCancelled, $returnedSerialNumbers);

            return [
                'message' => 'Shipment cancelled and serial(s) returned to branch stock. Review GST invoice and refund steps below if needed.',
                'invoice_url' => $closed->statutory_invoice_id
                  ? route('finance.invoices.show', $closed->statutory_invoice_id)
                  : null,
                'order_url' => filled($closed->source_id)
                  ? route('dashboard', ['q' => (string) $closed->source_id])
                  : ($closed->support_order_id
                      ? route('dashboard', ['q' => (string) $closed->support_order_id])
                      : null),
            ];
        });
    }

    private function shouldCancelOnShiprocket(Shipment $shipment): bool
    {
        if ($shipment->isExternal()) {
            return false;
        }

        if ($this->shipmentAlreadyCancelled($shipment)) {
            return false;
        }

        return trim((string) $shipment->external_order_id) !== '';
    }

    private function shipmentAlreadyCancelled(Shipment $shipment): bool
    {
        $haystack = strtolower(trim(implode(' ', array_filter([
            (string) $shipment->provider_track_status,
            (string) $shipment->last_scan_activity,
            (string) $shipment->provider_track_normalized,
        ], static fn (string $part): bool => trim($part) !== ''))));

        return str_contains($haystack, 'cancel');
    }

    private function markShipmentCancelled(Shipment $shipment): void
    {
        $shipment->forceFill([
            'provider_track_status' => 'Cancelled',
            'last_scan_activity' => 'Cancelled before pickup (Desk)',
            'provider_track_normalized' => null,
            'provider_tracked_at' => now(),
        ])->save();
    }

    private function resolveShipment(HardwareFulfilment $fulfilment): ?Shipment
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

    /**
     * @param  list<string>  $serialNumbers
     */
    private function recordServiceCaseNote(
        User $actor,
        HardwareFulfilment $fulfilment,
        string $reason,
        bool $shiprocketCancelled,
        array $serialNumbers,
    ): void {
        $supportOrder = $this->serviceCaseSync->resolveSupportOrder($fulfilment);
        if (! $supportOrder instanceof Order) {
            return;
        }

        foreach ($this->supportOrderIdentitySync->openIncidentsForOrder($supportOrder) as $incident) {
            $this->supportOrderIdentitySync->recordPrePickupCancellationRemark(
                incident: $incident,
                actor: $actor,
                serialNumbers: $serialNumbers,
                reason: $reason,
                shiprocketCancelled: $shiprocketCancelled,
            );
        }
    }
}
