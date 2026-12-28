<?php

namespace App\Services\Shipping;

use App\Enums\HardwareFulfilmentState;
use App\Enums\ShiprocketTrackNormalized;
use Illuminate\Support\Facades\DB;

final class ShipmentTrackingBatchSelector
{
    /**
     * @return list<int>
     */
    public function staleShipmentIds(?int $limit = null): array
    {
        $limit ??= (int) config('hardware_shipment_tracking.batch_size', 50);
        $cooldownHours = (int) config('hardware_shipment_tracking.awb_cooldown_hours', 6);

        return DB::table('shipments')
            ->leftJoin('hardware_fulfilments', 'hardware_fulfilments.id', '=', 'shipments.hardware_fulfilment_id')
            ->whereNotNull('shipments.awb')
            ->where('shipments.awb', '!=', '')
            ->whereRaw('LOWER(COALESCE(shipments.provider, "")) != ?', ['external'])
            ->where(function ($query): void {
                $query->whereNull('shipments.provider_track_normalized')
                    ->orWhere('shipments.provider_track_normalized', '!=', ShiprocketTrackNormalized::Delivered->value);
            })
            ->where(function ($query): void {
                $query->whereNull('shipments.provider_track_normalized')
                    ->orWhere('shipments.provider_track_normalized', '!=', ShiprocketTrackNormalized::Rto->value)
                    ->orWhere(function ($query): void {
                        $query->where('shipments.provider_track_normalized', '=', ShiprocketTrackNormalized::Rto->value)
                            ->whereRaw("LOWER(COALESCE(shipments.provider_track_status, '')) NOT LIKE ?", ['%rto delivered%'])
                            ->whereRaw("LOWER(COALESCE(shipments.provider_track_status, '')) NOT LIKE ?", ['%rto acknowledged%']);
                    });
            })
            ->where(function ($query): void {
                $query->whereNull('hardware_fulfilments.state')
                    ->orWhereNotIn('hardware_fulfilments.state', [
                        HardwareFulfilmentState::CancelledHistoricalDuplicate->value,
                        HardwareFulfilmentState::CancelledPreShipment->value,
                    ]);
            })
            ->where(function ($query) use ($cooldownHours): void {
                $query->whereNull('shipments.provider_tracked_at')
                    ->orWhere('shipments.provider_tracked_at', '<=', now()->subHours($cooldownHours));
            })
            ->orderByRaw('shipments.provider_tracked_at IS NULL DESC')
            ->orderBy('shipments.provider_tracked_at')
            ->limit($limit)
            ->pluck('shipments.id')
            ->map(static fn ($id) => (int) $id)
            ->values()
            ->all();
    }
}
