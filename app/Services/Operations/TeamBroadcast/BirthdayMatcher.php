<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;

/**
 * Month/day birthday match in Asia/Kolkata.
 *
 * 29 February is celebrated on 29 February in leap years and on 28 February
 * in non-leap years. A 28 February birthday still matches 28 February in both
 * kinds of year, so a non-leap 28 February can include both groups.
 */
final class BirthdayMatcher
{
    public function matches(Carbon $dateOfBirth, Carbon $day): bool
    {
        $day = $day->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $month = (int) $dateOfBirth->month;
        $dayOfMonth = (int) $dateOfBirth->day;

        if ($month === 2 && $dayOfMonth === 29 && ! $day->isLeapYear()) {
            return (int) $day->month === 2 && (int) $day->day === 28;
        }

        return (int) $day->month === $month && (int) $day->day === $dayOfMonth;
    }
}
