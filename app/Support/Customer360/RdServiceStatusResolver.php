<?php

namespace App\Support\Customer360;

use App\Models\Incident;
use App\Models\Order;
use App\Services\AlreadyWhitelistedUnlockService;

class RdServiceStatusResolver
{
    /**
     * @return array{status: string, variant: string}
     */
    public function resolve(Incident $incident, Order $order): array
    {
        if (! $incident->isActive()) {
            return [
                'status' => 'Completed',
                'variant' => 'neutral',
            ];
        }

        if ($incident->hasActiveSupportAppointment()) {
            return [
                'status' => 'Scheduled',
                'variant' => 'info',
            ];
        }

        if ($this->isWaitingForCustomer($incident)) {
            return [
                'status' => 'Waiting Customer',
                'variant' => 'warning',
            ];
        }

        $awaitingFreshRd = app(AlreadyWhitelistedUnlockService::class)
            ->isUnlockedForFreshRd($incident);

        return [
            'status' => ($order->isTransactionLocked() && ! $awaitingFreshRd) ? 'Active' : 'Pending',
            'variant' => ($order->isTransactionLocked() && ! $awaitingFreshRd) ? 'success' : 'warning',
        ];
    }

    private function isWaitingForCustomer(Incident $incident): bool
    {
        $incident->loadMissing('activeWaitingState');

        return $incident->activeWaitingState !== null;
    }
}
