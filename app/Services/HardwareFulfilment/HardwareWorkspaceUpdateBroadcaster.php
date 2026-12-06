<?php

namespace App\Services\HardwareFulfilment;

use App\Broadcasting\ResilientRealtimeBroadcaster;
use App\Events\Dashboard\HardwareWorkspaceUpdated;
use App\Models\HardwareFulfilment;
use App\Models\User;
use App\Services\Operations\OperationsRoleService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Notifies hardware operators that one fulfilment changed.
 *
 * Recipients are active users with a session in the last five minutes who use
 * admin queues and can view the hardware dashboard. Each event goes to
 * PrivateChannel dashboard.{userId}. The payload is fulfilment id, source id,
 * reason, and timestamp. It never includes rendered HTML.
 *
 * When REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED is false, or the
 * broadcaster throws, the fulfilment write still stands. Clients on polling
 * keep the existing page-load refresh.
 */
final class HardwareWorkspaceUpdateBroadcaster
{
    private const ONLINE_SESSION_MINUTES = 5;

    public function __construct(
        private readonly ResilientRealtimeBroadcaster $realtime,
        private readonly OperationsRoleService $operationsRoles,
    ) {}

    public function afterStateChange(HardwareFulfilment $fulfilment, string $reason): void
    {
        app(HardwareDashboardCountsCache::class)->forgetNeedsActionIdentifiers();

        if (! (bool) config('dashboard.hardware_workspace_broadcast_enabled', true)) {
            return;
        }

        $updatedAt = now()->toIso8601String();
        $sourceId = (string) $fulfilment->source_id;
        $fulfilmentId = (int) $fulfilment->id;
        $reason = trim($reason) !== '' ? trim($reason) : 'updated';

        foreach ($this->recipients() as $recipient) {
            $this->realtime->dispatch(new HardwareWorkspaceUpdated(
                recipient: $recipient,
                fulfilmentId: $fulfilmentId,
                sourceId: $sourceId,
                reason: $reason,
                updatedAt: $updatedAt,
            ));
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        $threshold = now()->subMinutes(self::ONLINE_SESSION_MINUTES)->getTimestamp();
        $onlineIds = DB::table('sessions')
            ->where('last_activity', '>=', $threshold)
            ->whereNotNull('user_id')
            ->pluck('user_id');

        if ($onlineIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->where('is_active', true)
            ->whereIn('id', $onlineIds)
            ->get()
            ->filter(fn (User $user): bool => $this->operationsRoles->usesAdminQueues($user)
                && $user->can('dashboard.hardware.view'))
            ->values();
    }
}
