<?php

namespace App\Services\Pos;

use App\Contracts\Shipping\ShiprocketGateway;
use App\Enums\InventorySaleStatus;
use App\Enums\ShipmentStatus;
use App\Models\InventorySale;
use App\Models\Shipment;
use App\Models\User;
use App\Services\HardwareFulfilment\HardwarePickupResolver;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use App\Services\Shipping\ShipmentProviderTrackPersister;
use App\Services\Shipping\ShiprocketApiAuditContext;
use App\Services\Shipping\ShiprocketApiAuditScope;
use App\Services\Shipping\ShiprocketDisabledException;
use App\Services\Shipping\ShiprocketNonRetryableException;
use App\Services\Shipping\ShiprocketRetryableException;
use App\Services\Shipping\ShiprocketTrackingNormalizer;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class PosSaleShiprocketDispatchService
{
    public function __construct(
        private readonly PosSaleShiprocketMapper $mapper,
        private readonly HardwarePickupResolver $pickups,
        private readonly ShiprocketGateway $gateway,
        private readonly ShipmentProviderTrackPersister $trackPersister,
    ) {}

  /**
     * @param  array<string, mixed>  $input
     */
    public function dispatch(InventorySale $sale, User $actor, array $input = []): Shipment
    {
        if ($sale->status !== InventorySaleStatus::Completed) {
            throw ValidationException::withMessages([
                'shipping' => 'Only completed POS sales can be shipped.',
            ]);
        }

        $existing = $sale->shiprocketShipment;
        if ($existing !== null && $existing->isBound() && filled($existing->awb)) {
            throw ValidationException::withMessages([
                'shipping' => 'This POS sale already has a Shiprocket AWB. Refresh tracking instead of creating a duplicate shipment.',
            ]);
        }

        $shipping = $this->mapper->resolveShippingAddress($sale, $input);
        $this->assertShippingAddressComplete($shipping);

        $parcel = $this->mapper->defaultParcel($input);
        $pickup = $this->pickups->requireForBranch($sale->branch);
        $sale->loadMissing('branch');

        try {
            $prepared = DB::transaction(function () use ($sale, $shipping, $parcel, $pickup, $existing): array {
                $lockedSale = InventorySale::query()->whereKey($sale->id)->lockForUpdate()->firstOrFail();

                $shipment = $existing ?? $this->openShipment($lockedSale, $shipping, $parcel, $pickup);
                if ($shipment->isBound() && filled($shipment->awb)) {
                    return ['done' => $shipment];
                }

                $shipment->attempts = (int) $shipment->attempts + 1;
                $shipment->save();

                return ['shipment' => $shipment->fresh() ?? $shipment];
            });

            if (isset($prepared['done'])) {
                return $prepared['done'];
            }

            /** @var Shipment $shipment */
            $shipment = $prepared['shipment'];
            $sale = $sale->fresh(['lines.product', 'customer', 'branch', 'statutoryInvoice']) ?? $sale;

            $createRequest = $this->mapper->mapCreateRequest($shipment, $sale, $shipping, $parcel, $pickup);

            try {
                $result = ShiprocketApiAuditScope::run(
                    ShiprocketApiAuditContext::fromCreateRequest($createRequest, $shipment),
                    fn () => $this->gateway->createOrder($createRequest),
                );
            } catch (ShiprocketDisabledException $exception) {
                throw ValidationException::withMessages(['shipping' => $exception->getMessage()]);
            } catch (ShiprocketRetryableException|ShiprocketNonRetryableException $exception) {
                $this->markFailure($shipment, $exception->getMessage());

                throw ValidationException::withMessages(['shipping' => $exception->getMessage()]);
            }

            if ($result->status !== 'created' || ! filled($result->externalOrderId) || ! filled($result->externalShipmentId)) {
                $this->markFailure($shipment, $result->error ?? 'Shiprocket rejected shipment create.');

                throw ValidationException::withMessages([
                    'shipping' => $result->error ?? 'Shiprocket rejected shipment create.',
                ]);
            }

            $shipment = $this->bindCreatedIds($shipment, $result->externalOrderId, $result->externalShipmentId);

            $courierId = trim((string) config('shipping.preferred_courier_ids.0', '12'));
            $awbResult = $this->gateway->assignAwb((string) $shipment->external_shipment_id, $courierId !== '' ? $courierId : null);
            if ($awbResult->status !== 'assigned' || ! filled($awbResult->awb)) {
                $this->markAmbiguous($shipment, $awbResult->error ?? 'AWB assignment failed after create.');

                throw ValidationException::withMessages([
                    'shipping' => $awbResult->error ?? 'AWB assignment failed after create.',
                ]);
            }

            $label = $this->gateway->generateLabel((string) $shipment->external_shipment_id);

            return DB::transaction(function () use ($shipment, $awbResult, $label, $actor, $pickup): Shipment {
                $shipment->forceFill([
                    'awb' => $awbResult->awb,
                    'courier_id' => $awbResult->courierId,
                    'courier_name' => $awbResult->courierName,
                    'awb_assigned_at' => now(),
                    'status' => ShipmentStatus::AwbAssigned,
                    'label_url' => $label->url,
                    'label_fetched_at' => $label->url !== null ? now() : null,
                    'tracking_url' => null,
                    'pickup_location' => $pickup,
                    'dispatched_at' => now(),
                    'dispatched_by_user_id' => $actor->id,
                    'provider_track_status' => 'AWB Assigned',
                ])->save();

                return $shipment->fresh() ?? $shipment;
            });
        } catch (ValidationException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw ValidationException::withMessages([
                'shipping' => 'Shiprocket dispatch failed: '.$exception->getMessage(),
            ]);
        }
    }

    public function refreshTracking(InventorySale $sale): Shipment
    {
        $shipment = $sale->shiprocketShipment;
        if ($shipment === null || ! filled($shipment->awb)) {
            throw ValidationException::withMessages([
                'shipping' => 'No Shiprocket AWB exists for this POS sale.',
            ]);
        }

        $track = $this->trackShipment($shipment);
        $normalized = ShiprocketTrackingNormalizer::normalize($track);

        return $this->trackPersister->persist($shipment, $track, $normalized);
    }

    private function trackShipment(Shipment $shipment): ShiprocketTrackResult
    {
        if (filled($shipment->external_shipment_id)) {
            return $this->gateway->trackByShipment(
                (string) $shipment->external_shipment_id,
                filled($shipment->external_order_id) ? (string) $shipment->external_order_id : null,
            );
        }

        return $this->gateway->trackByAwb((string) $shipment->awb);
    }

    /**
     * @param  array{name: string, phone: string, email: string, line1: string, line2: string, city: string, state: string, pincode: string, country: string}  $shipping
     * @param  array{weight: float, length: float, breadth: float, height: float}  $parcel
     */
    private function openShipment(InventorySale $sale, array $shipping, array $parcel, string $pickup): Shipment
    {
        $shipmentNo = sprintf('POS-SR-%s', $sale->sale_no);

        $sale->loadMissing('serials.serial');
        $serialNumbers = $sale->serials
            ->map(static fn ($row) => $row->serial?->serial_number)
            ->filter()
            ->values()
            ->all();

        return Shipment::query()->create([
            'shipment_no' => $shipmentNo,
            'inventory_sale_id' => $sale->id,
            'provider' => $this->gateway->provider(),
            'status' => ShipmentStatus::PendingCreate,
            'invoice_number' => $sale->statutoryInvoice?->invoice_number ?? $sale->invoice_number,
            'serial_numbers' => $serialNumbers,
            'pickup_location' => $pickup,
            'idempotency_key' => 'pos:shiprocket:create:'.$sale->id,
            'correlation_id' => (string) Str::uuid(),
            'create_snapshot' => [
                'sale_no' => $sale->sale_no,
                'shipping' => $shipping,
                'parcel' => $parcel,
                'pickup_location' => $pickup,
            ],
        ]);
    }

    private function bindCreatedIds(Shipment $shipment, string $externalOrderId, string $externalShipmentId): Shipment
    {
        $shipment->forceFill([
            'external_order_id' => $externalOrderId,
            'external_shipment_id' => $externalShipmentId,
            'provider_accepted_at' => now(),
            'status' => ShipmentStatus::Created,
        ])->save();

        return $shipment->fresh() ?? $shipment;
    }

    /**
     * @param  array{name: string, phone: string, email: string, line1: string, line2: string, city: string, state: string, pincode: string, country: string}  $shipping
     */
    private function assertShippingAddressComplete(array $shipping): void
    {
        $errors = [];
        if ($shipping['line1'] === '') {
            $errors['shipping_address'] = 'Shipping address is required.';
        }
        if ($shipping['city'] === '') {
            $errors['shipping_city'] = 'Shipping city is required.';
        }
        if ($shipping['state'] === '') {
            $errors['shipping_state'] = 'Shipping state is required.';
        }
        if (strlen($shipping['pincode']) < 6) {
            $errors['shipping_pincode'] = 'A valid 6-digit shipping PIN is required.';
        }
        if ($shipping['phone'] === '') {
            $errors['shipping_phone'] = 'Shipping phone is required.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function markFailure(Shipment $shipment, string $message): void
    {
        $shipment->forceFill([
            'status' => ShipmentStatus::Failed,
            'last_error' => $message,
        ])->save();
    }

    private function markAmbiguous(Shipment $shipment, string $message): void
    {
        $shipment->forceFill([
            'status' => ShipmentStatus::Ambiguous,
            'last_error' => $message,
        ])->save();
    }
}