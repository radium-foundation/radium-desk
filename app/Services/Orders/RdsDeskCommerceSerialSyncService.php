<?php

namespace App\Services\Orders;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Services\OrderIdentityLifecycleService;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentSyncStore;
use App\Support\BusinessOrderId;
use App\Support\Orders\OrderSerialOwnership;
use Illuminate\Support\Facades\Log;

/**
 * Projects serial numbers from channel-ingested commerce metadata onto Desk RDS* orders.
 *
 * RDS* identifiers are not eligible for rdservice.in spoke enrichment, but paid RDS
 * commerce payloads store serial_no on commerce_orders.metadata during channel ingest.
 */
final class RdsDeskCommerceSerialSyncService
{
    public function __construct(
        private readonly OrderIdentityLifecycleService $identityLifecycle,
        private readonly RadiumBoxOrderEnrichmentSyncStore $enrichmentSyncStore,
    ) {}

    public function syncFromCommerceOrder(CommerceOrder $commerce, string $source = 'commerce_serial_projection'): bool
    {
        $supportOrder = $this->resolveSupportOrder($commerce);
        if ($supportOrder === null) {
            return false;
        }

        $serial = $this->resolveSerialFromCommerce($commerce);
        if ($serial === null) {
            return false;
        }

        return $this->applySerialIfMissing($supportOrder, $serial, $source);
    }

    public function syncForSupportOrder(Order $order, string $source = 'commerce_serial_projection'): bool
    {
        if (! $this->isRdsServiceOrder($order)) {
            return false;
        }

        if (OrderSerialOwnership::normalizeSerial($order->serial_number) !== null) {
            return false;
        }

        $commerce = CommerceOrder::query()
            ->where(function ($query) use ($order): void {
                $query->where('support_order_id', $order->id)
                    ->orWhere('source_id', $order->order_id)
                    ->orWhere('source_order_id', $order->order_id);
            })
            ->orderByDesc('id')
            ->first();

        if ($commerce === null) {
            return false;
        }

        $serial = $this->resolveSerialFromCommerce($commerce);
        if ($serial === null) {
            return false;
        }

        return $this->applySerialIfMissing($order, $serial, $source);
    }

    public function resolveSerialFromCommerce(CommerceOrder $commerce): ?string
    {
        $metadata = is_array($commerce->metadata) ? $commerce->metadata : [];

        foreach (['serial_no', 'serial_number'] as $key) {
            $normalized = OrderSerialOwnership::normalizeSerial($metadata[$key] ?? null);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        return null;
    }

    private function applySerialIfMissing(Order $order, string $serialNumber, string $source): bool
    {
        if (! $this->isRdsServiceOrder($order)) {
            return false;
        }

        if (OrderSerialOwnership::normalizeSerial($order->serial_number) !== null) {
            return false;
        }

        $existingOwner = OrderSerialOwnership::findOwner($serialNumber, $order->id);
        if ($existingOwner !== null) {
            Log::warning('RDS commerce serial projection skipped; serial owned by another order.', [
                'target_order_id' => $order->order_id,
                'target_order_db_id' => $order->id,
                'owner_order_id' => $existingOwner->order_id,
                'serial_number' => $serialNumber,
            ]);

            $this->enrichmentSyncStore->mergeMetadata($order->id, [
                'serial_assignment_conflict' => [
                    'serial' => $serialNumber,
                    'owner_order_id' => $existingOwner->order_id,
                    'owner_order_db_id' => $existingOwner->id,
                    'recorded_at' => now()->toIso8601String(),
                    'source' => $source,
                ],
            ]);

            return false;
        }

        $order->update(['serial_number' => $serialNumber]);

        $this->identityLifecycle->afterIdentityFieldsChanged(
            order: $order,
            actor: $this->identityLifecycle->resolveActorForOrder($order),
            source: $source,
            changedFields: ['serial_number'],
        );

        return true;
    }

    private function resolveSupportOrder(CommerceOrder $commerce): ?Order
    {
        if ($commerce->support_order_id !== null) {
            $linked = Order::query()->find($commerce->support_order_id);
            if ($linked !== null) {
                return $linked;
            }
        }

        $sourceId = trim((string) ($commerce->source_id ?: $commerce->source_order_id));

        if ($sourceId === '') {
            return null;
        }

        return Order::query()->where('order_id', $sourceId)->first();
    }

    private function isRdsServiceOrder(Order $order): bool
    {
        $parsed = BusinessOrderId::parse((string) $order->order_id);

        return $parsed !== null && $parsed['prefix'] === 'RDS';
    }
}