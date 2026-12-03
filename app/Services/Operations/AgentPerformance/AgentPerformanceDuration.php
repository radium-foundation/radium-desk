<?php

namespace App\Services\Operations\AgentPerformance;

final class AgentPerformanceDuration
{
    public static function format(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        $seconds = max(0, $seconds);
        $hours = intdiv($seconds, 3600);
        $minutes = intdiv($seconds % 3600, 60);
        $remain = $seconds % 60;

        if ($remain === 0) {
            return sprintf('%dh %02dm', $hours, $minutes);
        }

        return sprintf('%dh %02dm %02ds', $hours, $minutes, $remain);
    }

    /**
     * Group leaderboard duration. Seconds are dropped, not rounded.
     */
    public static function formatMinutes(?int $seconds): string
    {
        if ($seconds === null) {
            return '—';
        }

        $seconds = max(0, $seconds);

        return sprintf('%dh %dm', intdiv($seconds, 3600), intdiv($seconds % 3600, 60));
    }
}
