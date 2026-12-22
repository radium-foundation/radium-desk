<?php

namespace App\Services\Notifications;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class AcplSyncFailureAlertGate
{
    private const COUNTER_KEY = 'acpl_sync_failure_timestamps';

    private const COOLDOWN_KEY = 'acpl_sync_failure_alert_cooldown';

    public function shouldDispatchSyncFailedAlert(?Carbon $at = null): bool
    {
        $at ??= now();

        $threshold = (int) config('desk_notification_routing.acpl_sync_failed.failure_threshold', 3);
        $windowMinutes = (int) config('desk_notification_routing.acpl_sync_failed.window_minutes', 15);
        $cooldownMinutes = (int) config('desk_notification_routing.acpl_sync_failed.cooldown_minutes', 60);

        if (Cache::has(self::COOLDOWN_KEY)) {
            return false;
        }

        $cutoff = $at->copy()->subMinutes($windowMinutes)->getTimestamp();
        $timestamps = Cache::get(self::COUNTER_KEY, []);
        if (! is_array($timestamps)) {
            $timestamps = [];
        }

        $timestamps = array_values(array_filter(
            $timestamps,
            static fn (mixed $value): bool => is_int($value) && $value >= $cutoff,
        ));
        $timestamps[] = $at->getTimestamp();

        Cache::put(
            self::COUNTER_KEY,
            $timestamps,
            $at->copy()->addMinutes($windowMinutes),
        );

        if (count($timestamps) < $threshold) {
            return false;
        }

        Cache::put(self::COOLDOWN_KEY, true, $at->copy()->addMinutes($cooldownMinutes));
        Cache::forget(self::COUNTER_KEY);

        return true;
    }
}