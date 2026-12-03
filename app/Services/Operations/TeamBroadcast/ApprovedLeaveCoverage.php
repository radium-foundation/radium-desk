<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Enums\LeaveRequestStatus;
use App\Models\LeaveRequest;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;

/**
 * Approved leave covering one IST date.
 *
 * Matches WorkCalendarService::approvedLeaveRequest: policy effective dates
 * when they are set, otherwise start_date/end_date. Pending, rejected, and
 * cancelled requests are ignored. When several approved rows cover the date,
 * the highest id is the one the calendar would use.
 */
final class ApprovedLeaveCoverage
{
    /**
     * @return array<int, LeaveRequest>
     */
    public function forDate(Carbon $day): array
    {
        $dayKey = $day->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->toDateString();

        $leaves = LeaveRequest::query()
            ->with('user')
            ->where('status', LeaveRequestStatus::Approved)
            ->where(function ($query) use ($dayKey): void {
                $query->where(function ($inner) use ($dayKey): void {
                    $inner->whereNotNull('policy_effective_start_date')
                        ->whereDate('policy_effective_start_date', '<=', $dayKey)
                        ->whereDate('policy_effective_end_date', '>=', $dayKey);
                })->orWhere(function ($inner) use ($dayKey): void {
                    $inner->whereNull('policy_effective_start_date')
                        ->whereDate('start_date', '<=', $dayKey)
                        ->whereDate('end_date', '>=', $dayKey);
                });
            })
            ->orderBy('id')
            ->get();

        $byUser = [];

        foreach ($leaves as $leave) {
            $byUser[(int) $leave->user_id] = $leave;
        }

        return $byUser;
    }
}
