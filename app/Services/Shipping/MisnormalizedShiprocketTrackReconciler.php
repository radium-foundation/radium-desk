<?php

namespace App\Services\Shipping;

use App\Enums\ShiprocketTrackNormalized;
use App\Models\Shipment;
use App\Services\Shipping\Data\ShiprocketTrackResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Rewrites shipments stored as delivered when the raw status or scan still says undelivered or RTO.
 */
final class MisnormalizedShiprocketTrackReconciler
{
    /**
     * @return array{
     *     dry_run: bool,
     *     matched: int,
     *     updated: int,
     *     rows: list<array{shipment_id: int, awb: ?string, from: string, to: string, provider_track_status: string}>
     * }
     */
    public function reconcile(bool $apply): array
    {
        $rows = [];
        $updated = 0;

        $this->candidates()->orderBy('id')->chunkById(100, function ($shipments) use ($apply, &$rows, &$updated): void {
            foreach ($shipments as $shipment) {
                $plan = $this->plan($shipment);
                if ($plan === null) {
                    continue;
                }

                $rows[] = [
                    'shipment_id' => (int) $shipment->id,
                    'awb' => $shipment->awb,
                    'from' => ShiprocketTrackNormalized::Delivered->value,
                    'to' => $plan['normalized']->value,
                    'provider_track_status' => $plan['provider_track_status'],
                ];

                if (! $apply) {
                    continue;
                }

                if ($this->apply($shipment)) {
                    $updated++;
                }
            }
        });

        return [
            'dry_run' => ! $apply,
            'matched' => count($rows),
            'updated' => $updated,
            'rows' => $rows,
        ];
    }

    /**
     * @return Builder<Shipment>
     */
    public function candidates(): Builder
    {
        return Shipment::query()
            ->where('provider_track_normalized', ShiprocketTrackNormalized::Delivered->value)
            ->where(function (Builder $query): void {
                $first = true;
                foreach (['provider_track_status', 'last_scan_activity'] as $column) {
                    foreach (['%undelivered%', '%rto%'] as $like) {
                        $sql = 'LOWER(COALESCE('.$column.', \'\')) LIKE ?';
                        if ($first) {
                            $query->whereRaw($sql, [$like]);
                            $first = false;
                        } else {
                            $query->orWhereRaw($sql, [$like]);
                        }
                    }
                }
            });
    }

    /**
     * @return array{provider_track_status: string, normalized: ShiprocketTrackNormalized}|null
     */
    public function plan(Shipment $shipment): ?array
    {
        if ($shipment->provider_track_normalized !== ShiprocketTrackNormalized::Delivered->value) {
            return null;
        }

        if (! ShiprocketTrackingNormalizer::indicatesMisnormalizedDeliveredRaw(
            $shipment->provider_track_status,
            $shipment->last_scan_activity,
        )) {
            return null;
        }

        $label = $this->exceptionLabel($shipment);
        $result = new ShiprocketTrackResult(
            provider: trim((string) ($shipment->provider ?: 'shiprocket')) ?: 'shiprocket',
            status: $label,
            activities: [[
                'current_status' => $label,
            ]],
            awb: $shipment->awb,
        );
        $normalized = ShiprocketTrackingNormalizer::normalize($result);
        if ($normalized['normalized'] === ShiprocketTrackNormalized::Delivered) {
            return null;
        }

        return $normalized;
    }

    private function apply(Shipment $shipment): bool
    {
        return (bool) DB::transaction(function () use ($shipment): bool {
            $locked = Shipment::query()->whereKey($shipment->id)->lockForUpdate()->first();
            $freshPlan = $locked !== null ? $this->plan($locked) : null;
            if ($locked === null || $freshPlan === null) {
                return false;
            }

            $locked->forceFill([
                'provider_track_status' => Str::limit($freshPlan['provider_track_status'], 64, ''),
                'provider_track_normalized' => $freshPlan['normalized']->value,
                'provider_delivered_at' => null,
            ])->save();

            return true;
        });
    }

    private function exceptionLabel(Shipment $shipment): string
    {
        foreach ([$shipment->last_scan_activity, $shipment->provider_track_status] as $text) {
            $text = trim((string) $text);
            if ($text !== '' && ShiprocketTrackingNormalizer::indicatesMisnormalizedDeliveredRaw($text)) {
                return $text;
            }
        }

        $scan = trim((string) $shipment->last_scan_activity);

        return $scan !== '' ? $scan : trim((string) $shipment->provider_track_status);
    }
}
