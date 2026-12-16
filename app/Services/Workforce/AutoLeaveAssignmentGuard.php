<?php

namespace App\Services\Workforce;

use App\Models\User;
use App\Models\WorkforceAutoLeaveIncident;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use Illuminate\Support\Carbon;

/**
 * Skips agents who already have an active Auto Leave for the IST work day.
 * Mirrors the approved-leave assignment skip without changing pay treatment.
 */
final class AutoLeaveAssignmentGuard
{
    public function blocks(User $user, ?Carbon $at = null): bool
    {
        return WorkforceAutoLeaveIncident::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $this->workDate($at))
            ->whereNull('reversed_at')
            ->exists();
    }

    public function workDate(?Carbon $at = null): string
    {
        return ($at ?? now())->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->toDateString();
    }
}
