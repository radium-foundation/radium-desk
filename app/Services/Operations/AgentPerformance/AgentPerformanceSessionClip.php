<?php

namespace App\Services\Operations\AgentPerformance;

use Illuminate\Support\Carbon;

final class AgentPerformanceSessionClip
{
    /**
     * @return array{active: int, idle: int, online: int}|null
     */
    public function clip(
        Carbon $loginAt,
        ?Carbon $logoutAt,
        Carbon $windowStart,
        Carbon $windowEnd,
        Carbon $snapshotAt,
        int $storedActiveSeconds,
        int $storedIdleSeconds,
    ): ?array {
        $naturalEnd = $logoutAt ?? $snapshotAt->copy();

        if ($naturalEnd->lt($loginAt) || $loginAt->gt($windowEnd) || $naturalEnd->lt($windowStart)) {
            return null;
        }

        $clipStart = $loginAt->greaterThan($windowStart) ? $loginAt->copy() : $windowStart->copy();
        $clipEnd = $naturalEnd->lessThan($windowEnd) ? $naturalEnd->copy() : $windowEnd->copy();

        if ($clipEnd->gt($snapshotAt)) {
            $clipEnd = $snapshotAt->copy();
        }

        if ($clipEnd->lt($clipStart)) {
            return null;
        }

        $online = max(0, (int) $clipStart->diffInSeconds($clipEnd));
        $full = max(1, (int) $loginAt->diffInSeconds($naturalEnd));
        $fullyInside = $loginAt->greaterThanOrEqualTo($windowStart)
            && $naturalEnd->lessThanOrEqualTo($windowEnd)
            && $naturalEnd->lessThanOrEqualTo($snapshotAt);

        if ($fullyInside || $online === $full) {
            $active = min(max(0, $storedActiveSeconds), $online);
            $idle = min(max(0, $storedIdleSeconds), max(0, $online - $active));

            return ['active' => $active, 'idle' => $idle, 'online' => $online];
        }

        $active = intdiv(max(0, $storedActiveSeconds) * $online, $full);
        $idle = intdiv(max(0, $storedIdleSeconds) * $online, $full);

        if ($active > $online) {
            $active = $online;
        }

        if ($active + $idle > $online) {
            $idle = $online - $active;
        }

        return ['active' => $active, 'idle' => $idle, 'online' => $online];
    }
}
