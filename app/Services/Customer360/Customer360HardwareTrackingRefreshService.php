<?php

namespace App\Services\Customer360;

use App\Enums\ShiprocketTrackNormalized;
use App\Jobs\Shipping\RefreshShipmentProviderTrackJob;
use App\Models\Incident;
use App\Models\Shipment;
use App\Models\ShipmentEvent;
use App\Models\User;
use App\Support\HardwareFulfilment\HardwareFulfilmentAccess;
use App\Support\HardwareFulfilment\HardwareFulfilmentNavigation;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;

final class Customer360HardwareTrackingRefreshService
{
    public const STATUS_ACCEPTED = 'accepted';

    public const STATUS_COOLDOWN = 'cooldown';

    public const STATUS_UNAVAILABLE = 'unavailable';

    public const STATUS_FORBIDDEN = 'forbidden';

    /**
     * @return array{status: string, message: string, retry_after_seconds?: int}
     */
    public function requestRefresh(Incident $incident, User $user): array
    {
        if (! HardwareFulfilmentAccess::allowsCustomer360AdminFulfilmentControls($user)) {
            return [
                'status' => self::STATUS_FORBIDDEN,
                'message' => 'You are not authorized to refresh hardware tracking.',
            ];
        }

        $incident->loadMissing('order');
        $order = $incident->order;
        if ($order === null) {
            return [
                'status' => self::STATUS_UNAVAILABLE,
                'message' => 'Service case is not linked to an order.',
            ];
        }

        $fulfilment = HardwareFulfilmentNavigation::resolveForOrder($order);
        if ($fulfilment === null) {
            return [
                'status' => self::STATUS_UNAVAILABLE,
                'message' => 'No hardware fulfilment is linked to this order.',
            ];
        }

        $shipment = Shipment::query()
            ->where('hardware_fulfilment_id', $fulfilment->id)
            ->whereNotNull('awb')
            ->where('awb', '!=', '')
            ->orderByDesc('id')
            ->first();

        if ($shipment === null || $shipment->isExternal()) {
            return [
                'status' => self::STATUS_UNAVAILABLE,
                'message' => 'No trackable Shiprocket shipment is available for this order.',
            ];
        }

        if (trim((string) $shipment->provider_track_normalized) === ShiprocketTrackNormalized::Delivered->value) {
            return [
                'status' => self::STATUS_UNAVAILABLE,
                'message' => 'Shipment is already marked delivered by courier track.',
            ];
        }

        $cooldown = $this->onDemandCooldownRemaining($shipment);
        if ($cooldown > 0) {
            return [
                'status' => self::STATUS_COOLDOWN,
                'message' => 'Tracking was refreshed recently. Try again later.',
                'retry_after_seconds' => $cooldown,
            ];
        }

        $dispatchLock = Cache::lock('shipment-tracking:on-demand:'.$shipment->id, 30);
        if (! $dispatchLock->get()) {
            return [
                'status' => self::STATUS_COOLDOWN,
                'message' => 'A tracking refresh is already in progress.',
                'retry_after_seconds' => 60,
            ];
        }

        try {
            RefreshShipmentProviderTrackJob::dispatch($shipment->id, respectBatchCooldown: false);

            ShipmentEvent::query()->create([
                'shipment_id' => $shipment->id,
                'source' => 'desk',
                'activity' => 'agent_track_refresh',
                'awb' => $shipment->awb,
                'external_order_id' => $shipment->external_order_id,
                'external_shipment_id' => $shipment->external_shipment_id,
                'payload' => [
                    'incident_id' => $incident->id,
                    'requested_by_user_id' => $user->id,
                    'hardware_fulfilment_id' => $fulfilment->id,
                ],
            ]);

            Cache::put(
                $this->onDemandCooldownKey($shipment->id),
                now()->getTimestamp(),
                now()->addMinutes($this->onDemandCooldownMinutes()),
            );

            return [
                'status' => self::STATUS_ACCEPTED,
                'message' => 'Tracking refresh queued.',
            ];
        } finally {
            try {
                $dispatchLock->release();
            } catch (\Throwable) {
                // Best-effort.
            }
        }
    }

    private function onDemandCooldownRemaining(Shipment $shipment): int
    {
        $trackedAt = $shipment->provider_tracked_at;
        $minutes = $this->onDemandCooldownMinutes();
        $cooldownUntil = null;

        if ($trackedAt !== null) {
            $cooldownUntil = $trackedAt->copy()->addMinutes($minutes);
        }

        $cacheStamp = Cache::get($this->onDemandCooldownKey($shipment->id));
        if (is_numeric($cacheStamp)) {
            $cacheUntil = Carbon::createFromTimestamp((int) $cacheStamp)->addMinutes($minutes);
            if ($cooldownUntil === null || $cacheUntil->greaterThan($cooldownUntil)) {
                $cooldownUntil = $cacheUntil;
            }
        }

        if ($cooldownUntil === null) {
            return 0;
        }

        $seconds = now()->diffInSeconds($cooldownUntil, false);

        return max(0, (int) $seconds);
    }

    private function onDemandCooldownMinutes(): int
    {
        return max(1, (int) config('hardware_shipment_tracking.on_demand_cooldown_minutes', 15));
    }

    private function onDemandCooldownKey(int $shipmentId): string
    {
        return 'shipment-tracking:on-demand-cooldown:'.$shipmentId;
    }
}
