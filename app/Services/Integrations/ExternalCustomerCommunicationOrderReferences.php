<?php

namespace App\Services\Integrations;

use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use Illuminate\Support\Facades\Schema;

/**
 * order_reference values that belong to the Desk order being viewed.
 * Matches orders.order_id, commerce order identifiers (including
 * channel_order_id when that column exists), and hardware_fulfilments.source_id.
 */
final class ExternalCustomerCommunicationOrderReferences
{
    /**
     * @return list<string>
     */
    public function forOrder(Order $order): array
    {
        $keys = [trim((string) $order->order_id)];

        $commerce = CommerceOrder::query()
            ->where('support_order_id', $order->id)
            ->get(['id', 'order_no', 'source_id', 'source_order_id']);

        foreach ($commerce as $row) {
            $keys[] = (string) $row->order_no;
            $keys[] = (string) $row->source_id;
            $keys[] = (string) ($row->source_order_id ?? '');
        }

        if (Schema::hasColumn('commerce_orders', 'channel_order_id')) {
            $channelOrderIds = CommerceOrder::query()
                ->where('support_order_id', $order->id)
                ->pluck('channel_order_id');

            foreach ($channelOrderIds as $channelOrderId) {
                $keys[] = (string) $channelOrderId;
            }
        }

        $commerceIds = $commerce->pluck('id');

        $fulfilmentSourceIds = HardwareFulfilment::query()
            ->where(function ($query) use ($order, $commerceIds): void {
                $query->where('support_order_id', $order->id);

                if ($commerceIds->isNotEmpty()) {
                    $query->orWhereIn('commerce_order_id', $commerceIds->all());
                }
            })
            ->pluck('source_id');

        foreach ($fulfilmentSourceIds as $sourceId) {
            $keys[] = (string) $sourceId;
        }

        $normalized = [];

        foreach ($keys as $key) {
            $key = trim($key);

            if ($key !== '') {
                $normalized[$key] = $key;
            }
        }

        return array_values($normalized);
    }
}
