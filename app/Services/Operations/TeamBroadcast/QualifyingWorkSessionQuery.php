<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Models\WorkSession;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;

/**
 * Read-only evidence that an employee started work on an IST date.
 *
 * A session qualifies when its work_date is that date, it is still open, or
 * its logout falls on that date in Asia/Kolkata. Non-attributable sessions
 * are ignored. This query does not tick or save sessions.
 */
final class QualifyingWorkSessionQuery
{
    /**
     * @param  list<int>  $userIds
     * @return array<int, true>
     */
    public function userIdsForDate(array $userIds, string $date): array
    {
        if ($userIds === []) {
            return [];
        }

        $day = Carbon::parse($date.' 00:00:00', AgentPerformanceWindow::TIMEZONE);
        $previous = $day->copy()->subDay();

        $sessions = WorkSession::query()
            ->whereIn('user_id', $userIds)
            ->where(function ($query): void {
                $query->where('is_attributable', true)
                    ->orWhereNull('is_attributable');
            })
            ->where(function ($query) use ($date, $previous): void {
                $query->whereDate('work_date', $date)
                    ->orWhereNull('logout_at')
                    ->orWhere('logout_at', '>=', $previous);
            })
            ->get(['user_id', 'work_date', 'logout_at', 'is_attributable']);

        $matched = [];

        foreach ($sessions as $session) {
            if ($session->is_attributable === false) {
                continue;
            }

            if ($this->qualifies($session, $date)) {
                $matched[(int) $session->user_id] = true;
            }
        }

        return $matched;
    }

    private function qualifies(WorkSession $session, string $date): bool
    {
        if ($session->work_date !== null && $session->work_date->toDateString() === $date) {
            return true;
        }

        if ($session->logout_at === null) {
            return true;
        }

        return $session->logout_at->copy()
            ->timezone(AgentPerformanceWindow::TIMEZONE)
            ->toDateString() === $date;
    }
}
