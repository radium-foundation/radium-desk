<?php

namespace App\Services\Cashfree;

use App\Models\CommerceOrder;
use App\Support\RadiumSignHistoricalRdsReservation;
use Illuminate\Support\Collection;

/**
 * Paid Cashfree commerce orders with no Desk order, outside the live-webhook race
 * and outside the historical RadiumSign RDS reservation.
 */
class CashfreePaidCommerceMissingOrderQuery
{
    /**
     * @param  list<string>  $channels
     * @return Collection<int, CommerceOrder>
     */
    public function candidates(array $channels, int $minAgeMinutes, int $maxAgeHours): Collection
    {
        $channels = $this->normalizeChannels($channels);
        $minAgeMinutes = max(10, $minAgeMinutes);
        $maxAgeHours = max(1, $maxAgeHours);

        if ($channels === [] || ($minAgeMinutes / 60) >= $maxAgeHours) {
            return new Collection;
        }

        $newestAllowed = now()->subMinutes($minAgeMinutes);
        $oldestAllowed = now()->subHours($maxAgeHours);

        $rows = CommerceOrder::query()
            ->where('payment_status', 'paid')
            ->whereIn('channel', $channels)
            ->whereNotNull('source_order_id')
            ->where('source_order_id', '!=', '')
            ->where(function ($query): void {
                $query->whereRaw("LOWER(COALESCE(payment_provider, '')) LIKE ?", ['%cashfree%'])
                    ->orWhereRaw("LOWER(COALESCE(payment_method, '')) LIKE ?", ['%cashfree%']);
            })
            ->whereRaw('COALESCE(paid_at, received_at) <= ?', [$newestAllowed->toDateTimeString()])
            ->whereRaw('COALESCE(paid_at, received_at) >= ?', [$oldestAllowed->toDateTimeString()])
            ->whereNotExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('orders')
                    ->whereColumn('orders.order_id', 'commerce_orders.source_order_id');
            })
            ->orderByRaw('COALESCE(paid_at, received_at) asc')
            ->orderBy('id')
            ->get();

        return $rows
            ->filter(function (CommerceOrder $order): bool {
                $sourceOrderId = strtoupper(trim((string) $order->source_order_id));

                return $sourceOrderId !== ''
                    && ! RadiumSignHistoricalRdsReservation::isReserved($sourceOrderId);
            })
            ->values();
    }

    /**
     * @param  list<string>  $channels
     * @return list<string>
     */
    public function sourceOrderIds(array $channels, int $minAgeMinutes, int $maxAgeHours): array
    {
        return $this->candidates($channels, $minAgeMinutes, $maxAgeHours)
            ->map(fn (CommerceOrder $order): string => strtoupper(trim((string) $order->source_order_id)))
            ->values()
            ->all();
    }

    /**
     * @param  list<string>  $channels
     * @return list<string>
     */
    private function normalizeChannels(array $channels): array
    {
        $normalized = [];

        foreach ($channels as $channel) {
            $value = strtolower(trim((string) $channel));

            if ($value === '') {
                continue;
            }

            $normalized[$value] = $value;
        }

        return array_values($normalized);
    }
}
