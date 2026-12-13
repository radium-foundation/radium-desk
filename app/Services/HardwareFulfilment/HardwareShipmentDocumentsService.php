<?php

namespace App\Services\HardwareFulfilment;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use App\Models\HardwareFulfilment;
use App\Models\HardwareFulfilmentEvent;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Services\HardwareFulfilment\Data\HardwarePickupRequestOutcome;
use App\Services\Shipping\Data\ShiprocketDocumentResult;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\NullShiprocketGateway;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use App\Services\Shipping\ShiprocketAlreadyQueuedPickup;
use App\Services\Shipping\ShiprocketApiAuditContext;
use App\Services\Shipping\ShiprocketApiAuditScope;
use App\Services\Shipping\ShiprocketDisabledException;
use App\Services\Shipping\ShiprocketManifestAlreadyGenerated;
use App\Services\Shipping\ShiprocketNonRetryableException;
use App\Services\Shipping\ShiprocketPickupInvalidStatus;
use App\Services\Shipping\ShiprocketRetryableException;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

class HardwareShipmentDocumentsService
{
    public function __construct(
        private readonly HardwareShipmentEligibility $eligibility,
        private readonly ShiprocketGateway $gateway,
        private readonly HardwareCarrierProviderDocumentArchiver $providerDocumentArchiver,
    ) {}

    public function generateLabel(HardwareFulfilment $fulfilment, ?User $actor = null): Shipment
    {
        HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);

        return $this->mutateDocument($fulfilment, $actor, 'label', function (HardwareFulfilment $locked, Shipment $shipment) use ($actor): Shipment {
            if (filled($shipment->label_url)) {
                return $shipment;
            }

            $this->assertAwbReady($locked, $shipment);
            $shipment = $this->refreshProviderTrackBestEffort($shipment);
            $this->assertProviderCallable();

            $result = $this->callDocument(
                $shipment,
                fn (): ShiprocketDocumentResult => $this->gateway->generateLabel((string) $shipment->external_shipment_id),
                'label',
            );

            ShipmentDocumentPersistence::persistLabel($shipment, $result);

            $this->recordShipmentEvent($shipment, 'label_generated', [
                'label_url' => $result->url,
            ]);
            $this->recordFulfilmentEvent($locked, $actor, 'hardware_label_generated', [
                'shipment_id' => $shipment->id,
                'provider' => $result->provider,
                'correlation_id' => $shipment->correlation_id,
                'result' => $result->status,
                'external_shipment_id' => $shipment->external_shipment_id,
            ]);

            return $shipment->fresh() ?? $shipment;
        });
    }

    public function requestPickup(HardwareFulfilment $fulfilment, ?User $actor = null): HardwarePickupRequestOutcome
    {
        HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);
        $alreadyLocal = false;
        $reconciled = false;
        $reconciledProviderAdvanced = false;

        $shipment = $this->mutateDocument($fulfilment, $actor, 'pickup', function (HardwareFulfilment $locked, Shipment $shipment) use ($actor, &$alreadyLocal, &$reconciled, &$reconciledProviderAdvanced): Shipment {
            if ($shipment->pickup_requested_at !== null) {
                $alreadyLocal = true;

                return $shipment;
            }

            $this->assertAwbReady($locked, $shipment);
            $this->assertProviderPickupNotInError($shipment);
            $this->assertProviderCallable();

            $advanced = $this->applyProviderTrackPickupReconciliation($locked, $shipment, $actor);
            if ($advanced !== null) {
                $reconciledProviderAdvanced = true;

                return $advanced;
            }

            try {
                $result = ShiprocketApiAuditScope::run(
                    ShiprocketApiAuditContext::fromShipment($shipment),
                    fn () => $this->gateway->requestPickup((string) $shipment->external_shipment_id),
                );
            } catch (ShiprocketRetryableException $exception) {
                throw ValidationException::withMessages([
                    'shipping' => $exception->getMessage().' Reconcile before requesting pickup again.',
                ]);
            }

            if ($result->retryable) {
                throw ValidationException::withMessages([
                    'shipping' => ($result->error ?? 'Shiprocket pickup is retryable.').' Reconcile before requesting pickup again.',
                ]);
            }

            $reconciled = ShiprocketAlreadyQueuedPickup::matchesRejectedResult($result);

            if (! $result->isAccepted() && ! $reconciled) {
                if (ShiprocketPickupInvalidStatus::matchesRejectedResult($result)) {
                    $advanced = $this->applyProviderTrackPickupReconciliation($locked, $shipment, $actor);
                    if ($advanced !== null) {
                        $reconciledProviderAdvanced = true;

                        return $advanced;
                    }
                }

                $this->notifyShiprocketPickupFailure(
                    $shipment,
                    $result->error ?? 'Shiprocket rejected pickup generation.',
                    $actor,
                );

                throw ValidationException::withMessages([
                    'shipping' => $result->error ?? 'Shiprocket rejected pickup generation.',
                ]);
            }

            return $this->markPickupRequested(
                $locked,
                $shipment,
                $actor,
                $reconciled ? 'pickup_reconciled_already_queued' : 'pickup_requested',
                $reconciled ? 'hardware_pickup_reconciled_already_queued' : 'hardware_pickup_requested',
                [
                    'provider' => $result->provider,
                    'result' => $result->status,
                    'already_queued' => $reconciled,
                    'error' => $result->error,
                ],
            );
        });

        return new HardwarePickupRequestOutcome(
            shipment: $shipment,
            alreadyLocal: $alreadyLocal,
            reconciled: $reconciled,
            reconciledProviderAdvanced: $reconciledProviderAdvanced,
        );
    }

    /**
     * Reconcile local pickup state from verified provider tracking without
     * calling /courier/generate/pickup. Idempotent when pickup is already local.
     */
    public function reconcilePickupFromProviderTrack(HardwareFulfilment $fulfilment, ?User $actor = null): HardwarePickupRequestOutcome
    {
        $alreadyLocal = false;
        $reconciledProviderAdvanced = false;

        $shipment = $this->mutateDocument($fulfilment, $actor, 'pickup', function (HardwareFulfilment $locked, Shipment $shipment) use ($actor, &$alreadyLocal, &$reconciledProviderAdvanced): Shipment {
            if ($shipment->pickup_requested_at !== null) {
                $alreadyLocal = true;

                return $shipment;
            }

            $this->assertAwbReady($locked, $shipment);
            $this->assertProviderPickupNotInError($shipment);
            $this->assertProviderCallable();

            $advanced = $this->applyProviderTrackPickupReconciliation($locked, $shipment, $actor);
            if ($advanced === null) {
                throw ValidationException::withMessages([
                    'shipping' => 'Provider tracking does not show an advanced pickup state to reconcile.',
                ]);
            }

            $reconciledProviderAdvanced = true;

            return $advanced;
        });

        return new HardwarePickupRequestOutcome(
            shipment: $shipment,
            alreadyLocal: $alreadyLocal,
            reconciled: false,
            reconciledProviderAdvanced: $reconciledProviderAdvanced,
        );
    }

    public function generateManifest(HardwareFulfilment $fulfilment, ?User $actor = null): Shipment
    {
        HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);

        return $this->mutateDocument($fulfilment, $actor, 'manifest', function (HardwareFulfilment $locked, Shipment $shipment) use ($actor): Shipment {
            if (filled($shipment->manifest_url) || filled($shipment->manifest_id)) {
                return $shipment;
            }

            $this->assertAwbReady($locked, $shipment);
            if ($shipment->pickup_requested_at === null) {
                if (ShiprocketTrackingNormalizer::pickupAdvancedOnShipment(
                    filled($shipment->provider_track_normalized) ? (string) $shipment->provider_track_normalized : null,
                    $shipment->pickup_requested_at,
                )) {
                    $reconciled = $this->reconcilePickupOnLockedShipment($locked, $shipment, $this->providerTrackForShipment($shipment), $actor);
                    $shipment = $reconciled ?? $shipment;
                    $shipment->refresh();
                }

                if ($shipment->pickup_requested_at === null) {
                    throw ValidationException::withMessages([
                        'shipping' => 'Manifest generation requires a requested pickup.',
                    ]);
                }
            }

            $this->assertProviderCallable();

            $result = $this->callDocument(
                $shipment,
                fn (): ShiprocketDocumentResult => $this->gateway->generateManifest((string) $shipment->external_shipment_id),
                'manifest',
            );

            ShipmentDocumentPersistence::persistManifest($shipment, $result);
            $shipment = $shipment->fresh() ?? $shipment;

            if ($result->url !== null) {
                $shipment = $this->providerDocumentArchiver->archiveManifestPdf(
                    $shipment,
                    $result->url,
                    $result->documentId,
                );
            }

            $this->recordShipmentEvent($shipment, 'manifest_generated', [
                'manifest_url' => $result->url,
                'manifest_id' => $result->documentId,
            ]);
            $this->recordFulfilmentEvent($locked, $actor, 'hardware_manifest_generated', [
                'shipment_id' => $shipment->id,
                'provider' => $result->provider,
                'correlation_id' => $shipment->correlation_id,
                'result' => $result->status,
                'external_shipment_id' => $shipment->external_shipment_id,
                'manifest_id' => $result->documentId,
            ]);

            return $shipment->fresh() ?? $shipment;
        });
    }

    public function markReadyForPickup(HardwareFulfilment $fulfilment, ?User $actor = null): HardwareFulfilment
    {
        HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);
        $this->assertNotFrozen($fulfilment);

        $updated = DB::transaction(function () use ($fulfilment, $actor): HardwareFulfilment {
            $locked = HardwareFulfilment::query()
                ->whereKey($fulfilment->id)
                ->lockForUpdate()
                ->with(['shipment', 'packageEvidences'])
                ->firstOrFail();

            $this->assertNotFrozen($locked);

            if ($locked->ready_for_pickup_at !== null) {
                return $locked;
            }

            $ready = $this->eligibility->inspect($locked);
            if (! $ready->canMarkReadyForPickup) {
                throw ValidationException::withMessages([
                    'shipping' => 'Ready for pickup requires a requested pickup and an assigned AWB.',
                ]);
            }

            $locked->forceFill([
                'ready_for_pickup_at' => now(),
            ])->save();

            $this->recordFulfilmentEvent($locked, $actor, 'hardware_ready_for_pickup', [
                'shipment_id' => $locked->shipment_id,
                'awb' => $locked->awb,
                'result' => 'ready',
            ]);

            return $locked->fresh() ?? $locked;
        });

        if ($fulfilment->ready_for_pickup_at === null && $updated->ready_for_pickup_at !== null) {
            app(HardwareWorkspaceUpdateBroadcaster::class)->afterStateChange($updated, 'ready_for_pickup');
        }

        return $updated;
    }

    /**
     * @param  callable(HardwareFulfilment, Shipment): Shipment  $callback
     */
    private function mutateDocument(
        HardwareFulfilment $fulfilment,
        ?User $actor,
        string $action,
        callable $callback,
    ): Shipment {
        $this->assertNotFrozen($fulfilment);

        try {
            return DB::transaction(function () use ($fulfilment, $callback): Shipment {
                $locked = HardwareFulfilment::query()
                    ->whereKey($fulfilment->id)
                    ->lockForUpdate()
                    ->firstOrFail();

                $this->assertNotFrozen($locked);

                $shipment = $locked->shipment_id !== null
                    ? Shipment::query()->lockForUpdate()->find($locked->shipment_id)
                    : Shipment::query()->where('hardware_fulfilment_id', $locked->id)->lockForUpdate()->first();

                if ($shipment === null || ! $shipment->isBound()) {
                    throw ValidationException::withMessages([
                        'shipping' => 'This action requires a created provider shipment.',
                    ]);
                }

                return $callback($locked, $shipment);
            });
        } catch (ShiprocketRetryableException $exception) {
            throw ValidationException::withMessages([
                'shipping' => $exception->getMessage().' Reconcile before retrying '.$action.'.',
            ]);
        } catch (ShiprocketNonRetryableException $exception) {
            throw ValidationException::withMessages([
                'shipping' => $exception->getMessage(),
            ]);
        } catch (ShiprocketDisabledException $exception) {
            throw ValidationException::withMessages([
                'shipping' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  callable(): ShiprocketDocumentResult  $call
     */
    private function callDocument(Shipment $shipment, callable $call, string $action): ShiprocketDocumentResult
    {
        try {
            $result = ShiprocketApiAuditScope::run(
                ShiprocketApiAuditContext::fromShipment($shipment),
                $call,
            );
        } catch (ShiprocketRetryableException $exception) {
            throw ValidationException::withMessages([
                'shipping' => $exception->getMessage().' Reconcile before retrying '.$action.'.',
            ]);
        }

        if ($result->retryable) {
            throw ValidationException::withMessages([
                'shipping' => ($result->error ?? 'Shiprocket '.$action.' is retryable.').' Reconcile before retrying '.$action.'.',
            ]);
        }

        if ($result->status !== 'generated' || ($result->url === null && $result->documentId === null)) {
            if ($action === 'manifest' && ShiprocketManifestAlreadyGenerated::matchesRejectedResult($result)) {
                throw ValidationException::withMessages([
                    'shipping' => ShiprocketManifestAlreadyGenerated::OPERATOR_MESSAGE,
                ]);
            }

            if ($action === 'label') {
                $this->notifyShiprocketDocumentFailure(
                    $shipment,
                    'label_failed',
                    $result->error ?? 'Shiprocket rejected '.$action.' generation.',
                );
            }

            throw ValidationException::withMessages([
                'shipping' => $result->error ?? 'Shiprocket rejected '.$action.' generation.',
            ]);
        }

        return $result;
    }

    private function notifyShiprocketPickupFailure(Shipment $shipment, string $detail, ?User $actor): void
    {
        try {
            app(\App\Services\Notifications\OperationalAlertHooks::class)->shiprocketException(
                $shipment,
                'pickup_failed',
                $detail,
                $actor,
            );
        } catch (Throwable) {
            // Best-effort alert only.
        }
    }

    private function notifyShiprocketDocumentFailure(Shipment $shipment, string $state, string $detail): void
    {
        try {
            app(\App\Services\Notifications\OperationalAlertHooks::class)->shiprocketException(
                $shipment,
                $state,
                $detail,
            );
        } catch (Throwable) {
            // Best-effort alert only.
        }
    }

    private function assertAwbReady(HardwareFulfilment $fulfilment, Shipment $shipment): void
    {
        if ($fulfilment->state !== HardwareFulfilmentState::AwbAssigned) {
            throw ValidationException::withMessages([
                'state' => 'This action requires an assigned AWB.',
            ]);
        }

        if (! filled($shipment->awb)) {
            throw ValidationException::withMessages([
                'shipping' => 'This action requires a persisted provider AWB.',
            ]);
        }
    }

    private function assertProviderPickupNotInError(Shipment $shipment): void
    {
        if (ShiprocketTrackingNormalizer::isPickupErrorLabel($shipment->provider_track_status)) {
            throw ValidationException::withMessages([
                'shipping' => 'Shiprocket reports Pickup Error on provider track. Resolve with Shiprocket before requesting Desk pickup.',
            ]);
        }
    }

    /**
     * Reconcile local pickup timestamp from a verified provider track payload.
     * Idempotent when pickup is already local. Does not call pickup generation.
     */
    public function reconcilePickupOnLockedShipment(
        HardwareFulfilment $locked,
        Shipment $shipment,
        ShiprocketTrackResult $track,
        ?User $actor,
    ): ?Shipment {
        $shipment->refresh();

        if ($shipment->pickup_requested_at !== null) {
            return $shipment;
        }

        if (! ShiprocketTrackingNormalizer::pickupAlreadyAdvanced($track)) {
            return null;
        }

        $normalized = ShiprocketTrackingNormalizer::normalize($track);
        $this->persistProviderTrack($shipment, $track, $normalized);

        return $this->markPickupRequested(
            $locked,
            $shipment,
            $actor,
            'pickup_reconciled_provider_advanced',
            'hardware_pickup_reconciled_provider_advanced',
            [
                'provider' => $track->provider,
                'result' => $track->status,
                'provider_track_status' => $normalized['provider_track_status'],
                'provider_track_normalized' => $normalized['normalized']->value,
            ],
        );
    }

    private function applyProviderTrackPickupReconciliation(
        HardwareFulfilment $locked,
        Shipment $shipment,
        ?User $actor,
    ): ?Shipment {
        return $this->reconcilePickupOnLockedShipment(
            $locked,
            $shipment,
            $this->providerTrackForShipment($shipment),
            $actor,
        );
    }

    private function providerTrackForShipment(Shipment $shipment): ShiprocketTrackResult
    {
        $awb = trim((string) $shipment->awb);
        $context = ShiprocketApiAuditContext::fromShipment($shipment);

        if ($awb !== '') {
            return ShiprocketApiAuditScope::run(
                $context,
                fn () => $this->gateway->trackByAwb($awb),
            );
        }

        $orderId = trim((string) $shipment->external_order_id);
        if ($orderId === '') {
            throw ValidationException::withMessages([
                'shipping' => 'Provider order id is required for shipment tracking.',
            ]);
        }

        return ShiprocketApiAuditScope::run(
            $context,
            fn () => $this->gateway->trackByShipment((string) $shipment->external_shipment_id, $orderId),
        );
    }

    /**
     * @param  array{provider_track_status: string, normalized: ShiprocketTrackNormalized}  $normalized
     */
    private function persistProviderTrack(Shipment $shipment, ShiprocketTrackResult $track, array $normalized): void
    {
        app(ShipmentProviderTrackPersister::class)->persist($shipment, $track, $normalized);
    }

    /**
     * Best-effort read-only provider track for AWB-bound rows created before track
     * persistence shipped (P-19-22). Never fails label generation.
     */
    private function refreshProviderTrackBestEffort(Shipment $shipment): Shipment
    {
        if (! filled($shipment->awb) || $this->gateway instanceof NullShiprocketGateway) {
            return $shipment;
        }

        try {
            $track = $this->providerTrackForShipment($shipment);
            $normalized = ShiprocketTrackingNormalizer::normalize($track);
            $this->persistProviderTrack($shipment, $track, $normalized);
        } catch (Throwable) {
            // Best-effort enrichment only.
        }

        return $shipment->fresh() ?? $shipment;
    }

    /**
     * @param  array<string, mixed>  $eventPayload
     */
    private function markPickupRequested(
        HardwareFulfilment $locked,
        Shipment $shipment,
        ?User $actor,
        string $activity,
        string $reason,
        array $eventPayload,
    ): Shipment {
        $shipment->forceFill([
            'pickup_requested_at' => now(),
            'last_error' => null,
        ])->save();

        $this->recordShipmentEvent($shipment, $activity, $eventPayload);
        $this->recordFulfilmentEvent($locked, $actor, $reason, array_merge([
            'shipment_id' => $shipment->id,
            'correlation_id' => $shipment->correlation_id,
            'external_shipment_id' => $shipment->external_shipment_id,
        ], $eventPayload));

        return $shipment->fresh() ?? $shipment;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordShipmentEvent(Shipment $shipment, string $activity, array $payload): void
    {
        ShipmentEvent::query()->create([
            'shipment_id' => $shipment->id,
            'source' => 'provider',
            'activity' => $activity,
            'awb' => $shipment->awb,
            'external_order_id' => $shipment->external_order_id,
            'external_shipment_id' => $shipment->external_shipment_id,
            'payload' => $payload,
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function recordFulfilmentEvent(
        HardwareFulfilment $fulfilment,
        ?User $actor,
        string $reason,
        array $payload,
    ): void {
        HardwareFulfilmentEvent::query()->create([
            'hardware_fulfilment_id' => $fulfilment->id,
            'from_state' => $fulfilment->state,
            'to_state' => $fulfilment->state,
            'actor_type' => $actor !== null ? 'user' : 'system',
            'actor_id' => $actor?->id,
            'payload' => array_merge(['reason' => $reason], $payload),
            'created_at' => now(),
        ]);
    }

    private function assertProviderCallable(): void
    {
        $this->eligibility->assertProviderConfigured();

        if ($this->gateway instanceof NullShiprocketGateway || $this->gateway->provider() === 'none') {
            throw ValidationException::withMessages([
                'shipping' => NullShiprocketGateway::MESSAGE,
            ]);
        }
    }

    private function assertNotFrozen(HardwareFulfilment $fulfilment): void
    {
        if (HardwareFulfilmentEligibility::isFrozenForFulfilment((string) $fulfilment->source_id, $fulfilment->commerceOrder)) {
            throw ValidationException::withMessages([
                'fulfilment' => 'Frozen pending hardware orders cannot be shipped.',
            ]);
        }
    }
}
