<?php

namespace App\Services\Shipping;

use App\Enums\ShiprocketTrackNormalized;
use App\Models\Shipment;
use App\Services\HardwareFulfilment\DeliveredHardwareIncidentAutoCloseService;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use Illuminate\Support\Facades\Log;

final class ShipmentProviderTrackPersister
{
    /**
     * @param  array{provider_track_status: string, normalized: ShiprocketTrackNormalized}  $normalized
     */
    public function persist(Shipment $shipment, ShiprocketTrackResult $track, array $normalized): Shipment
    {
        $previousNormalized = filled($shipment->provider_track_normalized)
            ? (string) $shipment->provider_track_normalized
            : null;

        $fields = $track->parsedFields;
        $updates = [
            'provider_track_status' => $normalized['provider_track_status'],
            'provider_track_normalized' => $normalized['normalized']->value,
            'provider_tracked_at' => now(),
        ];

        if ($fields !== null) {
            if ($fields->lastScanActivity !== null) {
                $updates['last_scan_activity'] = $fields->lastScanActivity;
            }
            if ($fields->lastScanLocation !== null) {
                $updates['last_scan_location'] = $fields->lastScanLocation;
            }
            if ($fields->lastScanAt !== null) {
                $updates['last_scan_at'] = $fields->lastScanAt;
            }
            if ($fields->providerEddAt !== null) {
                $updates['provider_edd_at'] = $fields->providerEddAt;
            }
            if ($normalized['normalized'] === ShiprocketTrackNormalized::Delivered) {
                if ($fields->providerDeliveredAt !== null) {
                    $updates['provider_delivered_at'] = $fields->providerDeliveredAt;
                } elseif ($fields->lastScanAt !== null) {
                    $updates['provider_delivered_at'] = $fields->lastScanAt;
                }
            }
            if ($fields->trackingUrl !== null && blank($shipment->tracking_url)) {
                $updates['tracking_url'] = $fields->trackingUrl;
            }
        }

        $shipment->forceFill($updates)->save();

        $saved = $shipment->fresh() ?? $shipment;

        if ($normalized['normalized'] === ShiprocketTrackNormalized::Delivered) {
            try {
                app(DeliveredHardwareIncidentAutoCloseService::class)->closeEligibleForShipment($saved);
            } catch (\Throwable $exception) {
                Log::warning('delivered hardware incident auto-close failed', [
                    'shipment_id' => $saved->id,
                    'message' => $exception->getMessage(),
                ]);
            }
        }

        $this->maybeDispatchShiprocketTrackingException($saved, $normalized['normalized'], $previousNormalized);

        return $saved;
    }

    private function maybeDispatchShiprocketTrackingException(
        Shipment $shipment,
        ShiprocketTrackNormalized $normalized,
        ?string $previousNormalized,
    ): void {
        if (! in_array($normalized, [ShiprocketTrackNormalized::Ndr, ShiprocketTrackNormalized::Rto], true)) {
            return;
        }

        if ($previousNormalized === $normalized->value) {
            return;
        }

        $state = $normalized === ShiprocketTrackNormalized::Ndr ? 'ndr' : 'rto';
        $detail = trim((string) ($shipment->last_scan_activity ?? $shipment->provider_track_status ?? $normalized->workspaceStatusLabel()));
        if ($detail === '') {
            $detail = $normalized->workspaceStatusLabel();
        }

        try {
            app(\App\Services\Notifications\OperationalAlertHooks::class)->shiprocketException(
                $shipment,
                $state,
                $detail,
            );
        } catch (\Throwable $exception) {
            Log::warning('shiprocket_tracking_exception_alert_failed', [
                'shipment_id' => $shipment->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
