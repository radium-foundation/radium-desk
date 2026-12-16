<?php

namespace App\Services\Workforce;

use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

final class AutoLeaveRepeatAbsence
{
    public const THRESHOLD = 2;

    public static function label(int $count): ?string
    {
        if ($count < self::THRESHOLD) {
            return null;
        }

        return 'Repeat Unplanned Absence ('.$count.'x)';
    }

    /**
     * Unreversed Auto Leave incidents in the IST month of $day, keyed by user id.
     *
     * @param  list<int>  $userIds
     * @return array<int, int>
     */
    public static function unreversedCountsForMonth(Carbon $day, array $userIds = []): array
    {
        $month = $day->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        $query = DB::table('workforce_auto_leave_incidents')
            ->selectRaw('user_id, COUNT(*) as incident_count')
            ->whereNull('reversed_at')
            ->whereDate('work_date', '>=', $month->copy()->startOfMonth()->toDateString())
            ->whereDate('work_date', '<=', $month->copy()->endOfMonth()->toDateString())
            ->groupBy('user_id');

        if ($userIds !== []) {
            $query->whereIn('user_id', $userIds);
        }

        $counts = [];

        foreach ($query->get() as $row) {
            $counts[(int) $row->user_id] = (int) $row->incident_count;
        }

        return $counts;
    }

    public static function unreversedCount(int $userId, Carbon $day): int
    {
        return self::unreversedCountsForMonth($day, [$userId])[$userId] ?? 0;
    }

    /**
     * @param  list<int>  $userIds
     * @return array<int, true>
     */
    public static function unreversedUserIdsOnDate(Carbon $day, array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $date = $day->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->toDateString();
        $marked = [];

        foreach (WorkforceAutoLeaveIncident::query()
            ->whereIn('user_id', $userIds)
            ->whereDate('work_date', $date)
            ->whereNull('reversed_at')
            ->pluck('user_id') as $userId) {
            $marked[(int) $userId] = true;
        }

        return $marked;
    }
}
