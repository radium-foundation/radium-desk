<?php

namespace App\Services\HardwareFulfilment;

use App\Models\CommerceOrder;
use App\Models\HardwareFulfilment;

final class HardwareFulfilmentCancellationGuard
{
    public static function assertFulfilmentNotBlocked(CommerceOrder $order): void
    {
        $fresh = $order->fresh() ?? $order;
        $fulfilment = HardwareFulfilment::query()
            ->where('commerce_order_id', $fresh->id)
            ->first();

        if ($fulfilment !== null) {
            $fulfilment->setRelation('commerceOrder', $fresh);
            HardwareFulfilmentRefundGuard::assertForwardActionAllowed($fulfilment);

            return;
        }

        HardwareFulfilmentRefundGuard::assertCommerceOrderOpenForFulfilment($fresh);
    }

    public static function isBlocked(CommerceOrder $order): bool
    {
        $fresh = $order->fresh() ?? $order;

        return $fresh->hardware_fulfilment_blocked_at !== null;
    }
}
