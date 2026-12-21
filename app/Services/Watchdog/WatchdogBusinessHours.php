<?php

namespace App\Services\Watchdog;

use Illuminate\Support\Carbon;

final class WatchdogBusinessHours
{
    public static function timezone(): string
    {
        return (string) config('watchdog.timezone', 'Asia/Kolkata');
    }

    public static function isOpen(Carbon $now, string $endHm): bool
    {
        $local = $now->copy()->timezone(self::timezone());
        $days = array_map('intval', (array) config('watchdog.business_days', [1, 2, 3, 4, 5, 6]));

        if (! in_array($local->dayOfWeekIso, $days, true)) {
            return false;
        }

        $start = (string) config('watchdog.business_hours_start', '10:00');
        $hm = $local->format('H:i');

        return $hm >= $start && $hm <= $endHm;
    }
}
