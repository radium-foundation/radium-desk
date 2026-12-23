<?php

namespace App\Support\Orders;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\Orders\RdsDeskCommerceSerialSyncService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Display-time serial fallback: orders.serial_number, else linked commerce_orders.metadata.
 */
final class OrderCommerceDisplaySerialResolver
{
    public function __construct(
        private readonly RdsDeskCommerceSerialSyncService $commerceSerialSync,
    ) {}

    public function displaySerialForOrder(Order $order, ?string $commerceSerial = null): ?string
    {
        $fromColumn = OrderSerialOwnership::normalizeSerial($order->serial_number);
        if ($fromColumn !== null) {
            return $fromColumn;
        }

        if ($commerceSerial !== null) {
            return OrderSerialOwnership::normalizeSerial($commerceSerial);
        }

        $commerce = $this->latestCommerceForSupportOrder($order);

        if ($commerce === null) {
            return null;
        }

        return $this->commerceSerialSync->resolveSerialFromCommerce($commerce);
    }

    /**
     * @param  list<int>|Collection<int, int>  $supportOrderDbIds
     * @return array<int, string> keyed by orders.id
     */
    public function commerceSerialsBySupportOrderIds(array|Collection $supportOrderDbIds): array
    {
        $ids = $supportOrderDbIds instanceof Collection
            ? $supportOrderDbIds->filter()->unique()->values()->all()
            : array_values(array_unique(array_filter($supportOrderDbIds)));

        if ($ids === []) {
            return [];
        }

        $rows = CommerceOrder::query()
            ->whereIn('support_order_id', $ids)
            ->orderByDesc('id')
            ->get(['support_order_id', 'metadata']);

        $map = [];
        foreach ($rows as $commerce) {
            $supportId = $commerce->support_order_id;
            if ($supportId === null || isset($map[$supportId])) {
                continue;
            }

            $serial = $this->commerceSerialSync->resolveSerialFromCommerce($commerce);
            if ($serial !== null) {
                $map[(int) $supportId] = $serial;
            }
        }

        return $map;
    }

    /**
     * @return list<int> orders.id values whose linked commerce metadata carries this serial
     */
    public function supportOrderIdsMatchingCommerceSerial(string $token): array
    {
        $normalized = OrderSerialOwnership::normalizeSerial($token);
        if ($normalized === null) {
            return [];
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            return CommerceOrder::query()
                ->whereNotNull('support_order_id')
                ->orderByDesc('id')
                ->get(['support_order_id', 'metadata'])
                ->filter(fn (CommerceOrder $commerce): bool => $this->commerceSerialSync->resolveSerialFromCommerce($commerce) === $normalized)
                ->pluck('support_order_id')
                ->map(fn (mixed $id): int => (int) $id)
                ->unique()
                ->values()
                ->all();
        }

        return CommerceOrder::query()
            ->whereNotNull('support_order_id')
            ->where(function ($query) use ($normalized): void {
                $query->whereRaw(
                    'UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.serial_no\')))) = ?',
                    [$normalized],
                )->orWhereRaw(
                    'UPPER(TRIM(JSON_UNQUOTE(JSON_EXTRACT(metadata, \'$.serial_number\')))) = ?',
                    [$normalized],
                );
            })
            ->pluck('support_order_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->unique()
            ->values()
            ->all();
    }

    private function latestCommerceForSupportOrder(Order $order): ?CommerceOrder
    {
        return CommerceOrder::query()
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_id', $order->order_id)
                    ->orWhere('source_order_id', $order->order_id);
            })
            ->orderByDesc('id')
            ->first(['id', 'support_order_id', 'metadata', 'source_id', 'source_order_id']);
    }
}