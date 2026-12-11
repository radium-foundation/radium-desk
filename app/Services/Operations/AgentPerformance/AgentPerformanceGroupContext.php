<?php

namespace App\Services\Operations\AgentPerformance;

use App\Data\TeamActivityCallMetrics;
use App\Enums\LeaveDuration;
use App\Services\Inbox\InboxPerformanceTelegramSnapshot;

/**
 * Daily-only additions for the common group leaderboard.
 *
 * Leave uses the same approved-leave date boundary as WorkCalendarService:
 * policy effective dates when present, otherwise start_date/end_date, status
 * approved only. The latest matching request wins.
 *
 * Half-day policy:
 * - Measured active time above zero stays in the ranking with "(Half-day)".
 * - Measured active time of zero is not ranked and is listed under On Leave
 *   as "Name (Half-day)" with no performance figures.
 * - Unknown active time (telemetry not covered) stays ranked with an em dash
 *   so a missing measurement is not presented as zero work.
 * - Full-day approved leave is never ranked and never given call figures.
 */
final class AgentPerformanceGroupContext
{
    /**
     * @param  array<int, LeaveDuration>  $leaveByUserId
     * @param  array<int, TeamActivityCallMetrics>  $callsByUserId
     * @param  list<int>|null  $workedUserIds  null hides the not-logged-in line
     */
    public function __construct(
        public readonly array $leaveByUserId,
        public readonly array $callsByUserId,
        public readonly bool $callsUnavailable = false,
        public readonly ?array $workedUserIds = null,
        public readonly ?InboxPerformanceTelegramSnapshot $inboxSnapshot = null,
    ) {}
}
