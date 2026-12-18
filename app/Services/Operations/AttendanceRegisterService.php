<?php

namespace App\Services\Operations;

use App\Contracts\Workforce\WorkforceEventPublisher;
use App\Data\Operations\AttendanceDayResult;
use App\Data\Workforce\WorkforceEvent;
use App\Enums\AttendanceDayStatus;
use App\Enums\WorkforceEventType;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkforceAutoLeaveIncident;
use App\Models\WorkSession;
use App\Services\Workforce\PayrollMonthLockService;
use App\Services\Workforce\ShortAttendance\ShortAttendanceReviewService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class AttendanceRegisterService
{
    public function __construct(
        private readonly AttendanceDayCalculator $calculator,
        private readonly OperationsRoleService $roleService,
        private readonly WorkforceEventPublisher $workforceEventPublisher,
        private readonly PayrollMonthLockService $payrollMonthLockService,
    ) {}

    public function refreshDay(
        User $user,
        ?Carbon $workDate = null,
        ?Carbon $referenceAt = null,
        bool $allowPreShiftSkip = true,
    ): ?WorkforceAttendanceDay {
        $workDate ??= ($referenceAt ?? now())->copy()->startOfDay();
        $referenceAt ??= now();

        // Soft-skip: locked payroll months are read-only (no recalc / persist).
        if ($this->payrollMonthLockService->isMonthLocked($workDate)) {
            return $this->findDay($user, $workDate);
        }

        // Finalized + closed stays immutable (July backfill). Open session resumes live ticks.
        $existing = $this->findDay($user, $workDate);
        if ($this->shouldKeepFinalizedRegister($existing, $user, $workDate)) {
            return $existing;
        }

        $result = $this->calculator->compute(
            user: $user,
            workDate: $workDate,
            referenceAt: $referenceAt,
            allowPreShiftSkip: $allowPreShiftSkip,
        );

        if ($result === null) {
            return null;
        }

        $day = $this->persist($result);
        $this->publishAttendanceRecorded($day);
        $this->syncShortAttendanceReview($day);

        return $day;
    }

    public function refreshDateRange(
        User $user,
        Carbon $startDate,
        Carbon $endDate,
        ?Carbon $referenceAt = null,
    ): int {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();
        $refreshed = 0;
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            if ($this->refreshDay(
                user: $user,
                workDate: $cursor->copy(),
                referenceAt: $referenceAt ?? $this->defaultReferenceAtForDay($cursor),
                allowPreShiftSkip: false,
            ) !== null) {
                $refreshed++;
            }

            $cursor->addDay();
        }

        return $refreshed;
    }

    public function findDay(User $user, Carbon $workDate): ?WorkforceAttendanceDay
    {
        return WorkforceAttendanceDay::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate->toDateString())
            ->first();
    }

    public function resolveDay(
        User $user,
        Carbon $workDate,
        ?Carbon $referenceAt = null,
        bool $allowPreShiftSkip = false,
    ): ?WorkforceAttendanceDay {
        $existing = $this->findDay($user, $workDate);

        if ($this->payrollMonthLockService->isMonthLocked($workDate)) {
            return $existing;
        }

        if ($this->shouldKeepFinalizedRegister($existing, $user, $workDate)) {
            return $existing;
        }

        return $this->refreshDay(
            user: $user,
            workDate: $workDate,
            referenceAt: $referenceAt,
            allowPreShiftSkip: $allowPreShiftSkip,
        );
    }

    /**
     * @return Collection<int, WorkforceAttendanceDay>
     */
    public function resolveDaysForRange(
        User $user,
        Carbon $startDate,
        Carbon $endDate,
        ?Carbon $referenceAt = null,
        bool $allowPreShiftSkip = false,
    ): Collection {
        $start = $startDate->copy()->startOfDay();
        $end = $endDate->copy()->startOfDay();
        $referenceAt ??= now();

        $existing = WorkforceAttendanceDay::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $start->toDateString())
            ->whereDate('work_date', '<=', $end->toDateString())
            ->get()
            ->keyBy(fn (WorkforceAttendanceDay $day): string => $day->work_date->toDateString());

        $resolved = collect();
        $cursor = $start->copy();

        while ($cursor->lte($end)) {
            $dateString = $cursor->toDateString();
            $day = $existing->get($dateString);

            if (! $this->shouldKeepFinalizedRegister($day, $user, $cursor)) {
                $dayReference = $cursor->isSameDay($referenceAt)
                    ? $referenceAt
                    : $cursor->copy()->endOfDay();

                $day = $this->refreshDay(
                    user: $user,
                    workDate: $cursor->copy(),
                    referenceAt: $dayReference,
                    allowPreShiftSkip: $allowPreShiftSkip && $cursor->isSameDay($referenceAt),
                );
            }

            if ($day !== null) {
                $resolved->push($day);
            }

            $cursor->addDay();
        }

        return $resolved->values();
    }

    /**
     * @return Collection<int, WorkforceAttendanceDay>
     */
    public function resolveTrackedDaysOnDate(
        Carbon $workDate,
        ?Carbon $referenceAt = null,
        ?iterable $users = null,
        bool $allowPreShiftSkip = false,
    ): Collection {
        $referenceAt ??= now();
        $days = collect();

        foreach ($this->resolveUsers($users) as $user) {
            $day = $this->resolveDay(
                user: $user,
                workDate: $workDate,
                referenceAt: $referenceAt,
                allowPreShiftSkip: $allowPreShiftSkip,
            );

            if ($day !== null) {
                $days->push($day);
            }
        }

        if ($days->isEmpty()) {
            return $days;
        }

        return WorkforceAttendanceDay::query()
            ->with('user')
            ->whereIn('id', $days->pluck('id'))
            ->get();
    }

    public function reconcileRange(
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        ?iterable $users = null,
    ): int {
        $end = ($endDate ?? now())->copy()->startOfDay();
        $start = ($startDate ?? $end->copy()->subDays(89))->copy()->startOfDay();
        $reconciled = 0;

        foreach ($this->resolveUsers($users) as $user) {
            $reconciled += $this->refreshDateRange(
                user: $user,
                startDate: $start,
                endDate: $end,
            );
        }

        return $reconciled;
    }

    public function refreshTrackedMembersForDate(Carbon $workDate): int
    {
        $date = $workDate->copy()->startOfDay();

        return $this->reconcileRange(
            startDate: $date,
            endDate: $date,
        );
    }

    private function persist(AttendanceDayResult $result): WorkforceAttendanceDay
    {
        $attributes = $result->persistenceAttributes();
        $workDate = $result->workDate->toDateString();

        $existing = WorkforceAttendanceDay::query()
            ->where('user_id', $result->userId)
            ->whereDate('work_date', $workDate)
            ->first();

        if ($existing !== null) {
            $existing->fill($attributes)->save();

            return $this->applyAutoLeavePolicy($existing->fresh() ?? $existing);
        }

        return $this->applyAutoLeavePolicy(WorkforceAttendanceDay::query()->create([
            'user_id' => $result->userId,
            'work_date' => $workDate,
            ...$attributes,
        ]));
    }

    /**
     * Active missed-login days stay Auto Leave until resolved.
     * Reversed incidents remain on the ladder; auto-resolve keeps the day Late,
     * while HR "Mark Present" still upgrades the day to On Time.
     */
    private function applyAutoLeavePolicy(WorkforceAttendanceDay $day): WorkforceAttendanceDay
    {
        $incident = WorkforceAutoLeaveIncident::query()
            ->where('user_id', $day->user_id)
            ->whereDate('work_date', $day->work_date->toDateString())
            ->first();

        if ($incident === null) {
            return $day;
        }

        if ($incident->isReversed()) {
            if ($incident->isReversedByApprovedLeave()) {
                return $day;
            }

            if ($this->isAutoResolvedIncident($incident)) {
                $minutesLate = max(1, (int) $day->minutes_late);

                $day->forceFill([
                    'status' => AttendanceDayStatus::Late,
                    'status_reason' => (string) ($incident->reversal_reason ?? 'auto_resolved'),
                    'is_on_leave' => false,
                    'on_time_login' => false,
                    'minutes_late' => $minutesLate,
                ])->save();

                return $day->fresh() ?? $day;
            }

            $day->forceFill([
                'status' => AttendanceDayStatus::OnTime,
                'status_reason' => WorkforceAutoLeaveIncident::OVERRIDE_STATUS_REASON,
                'is_on_leave' => false,
                'on_time_login' => true,
                'minutes_late' => 0,
            ])->save();

            return $day->fresh() ?? $day;
        }

        $day->forceFill([
            'status' => AttendanceDayStatus::OnLeave,
            'status_reason' => WorkforceAutoLeaveIncident::STATUS_REASON,
            'is_on_leave' => true,
        ])->save();

        return $day->fresh() ?? $day;
    }

    private function isAutoResolvedIncident(WorkforceAutoLeaveIncident $incident): bool
    {
        return str_starts_with((string) $incident->reversal_reason, 'auto_resolved');
    }

    private function publishAttendanceRecorded(WorkforceAttendanceDay $day): void
    {
        $this->workforceEventPublisher->publish(WorkforceEvent::make(
            type: WorkforceEventType::AttendanceRecorded,
            userId: (int) $day->user_id,
            workDate: $day->work_date->copy()->startOfDay(),
            payload: [
                'attendance_day_id' => $day->id,
                'status' => $day->status->value,
                'status_reason' => $day->status_reason,
                'worked_minutes' => intdiv(max(0, (int) $day->active_duration_seconds), 60),
                'calendar_status' => $day->calendar_status?->value,
                'is_working_day' => (bool) $day->is_working_day,
                'is_on_leave' => (bool) $day->is_on_leave,
                'is_company_holiday' => (bool) $day->is_company_holiday,
            ],
        ));
    }

    /**
     * Phase 2: keep HR review queue in sync with Phase 1 Short Attendance rows.
     * Does not alter register status.
     */
    private function syncShortAttendanceReview(WorkforceAttendanceDay $day): void
    {
        app(ShortAttendanceReviewService::class)
            ->ensurePendingForDay($day);
    }

    /**
     * Tick open sessions only through "now" for the current calendar day.
     * Historical days still flush to endOfDay so closed-day metrics finalize.
     */
    private function defaultReferenceAtForDay(Carbon $workDate): Carbon
    {
        $endOfDay = $workDate->copy()->endOfDay();

        if ($workDate->isSameDay(now())) {
            return now()->min($endOfDay);
        }

        return $endOfDay;
    }

    /**
     * Finalized rows stay immutable only when closed AND in sync with sessions
     * (July backfill / historical). Unlock when an open session exists, or when
     * attributable session data is newer than the register snapshot.
     */
    private function shouldKeepFinalizedRegister(
        ?WorkforceAttendanceDay $existing,
        User $user,
        Carbon $workDate,
    ): bool {
        if ($existing === null || $existing->finalized_at === null) {
            return false;
        }

        if ($this->hasOpenAttributableWorkSession($user, $workDate)) {
            return false;
        }

        if ($this->hasNewerAttributableSessionActivity($existing, $user, $workDate)) {
            return false;
        }

        return true;
    }

    /**
     * Open attributable session for this work date, or a pre-day carry-over still open
     * (aligned with AttendanceDayCalculator::sessionsFor / openSession selection).
     */
    public function hasOpenAttributableWorkSession(User $user, Carbon $workDate): bool
    {
        $dayStart = $workDate->copy()->startOfDay();

        if ($this->openAttributableSessionsQuery($user)
            ->whereDate('work_date', $dayStart->toDateString())
            ->exists()) {
            return true;
        }

        return $this->openAttributableSessionsQuery($user)
            ->where('login_at', '<', $dayStart)
            ->exists();
    }

    /**
     * True when attributable same-day session activity is newer than the finalized
     * register snapshot (post-finalize reopen/logout that left finalized_at set).
     */
    private function hasNewerAttributableSessionActivity(
        WorkforceAttendanceDay $existing,
        User $user,
        Carbon $workDate,
    ): bool {
        $snapshotAt = $existing->finalized_at ?? $existing->computed_at;

        if ($snapshotAt === null) {
            return false;
        }

        $newerActivity = $this->attributableSessionsForWorkDateQuery($user, $workDate)
            ->where(function ($query) use ($snapshotAt, $existing): void {
                $query->where('login_at', '>', $snapshotAt)
                    ->orWhere('logout_at', '>', $snapshotAt)
                    ->orWhere('last_activity_at', '>', $snapshotAt)
                    ->orWhere('last_tick_at', '>', $snapshotAt);

                if ($existing->last_logout_at !== null) {
                    $query->orWhere('logout_at', '>', $existing->last_logout_at);
                }
            })
            ->exists();

        if ($newerActivity) {
            return true;
        }

        $sessionCount = $this->attributableSessionsForWorkDateQuery($user, $workDate)->count();

        return $sessionCount > (int) $existing->session_count;
    }

    /**
     * @return Builder<WorkSession>
     */
    private function openAttributableSessionsQuery(User $user): Builder
    {
        return WorkSession::query()
            ->where('user_id', $user->id)
            ->whereNull('logout_at')
            ->where(function ($query): void {
                $query->where('is_attributable', true)->orWhereNull('is_attributable');
            });
    }

    /**
     * @return Builder<WorkSession>
     */
    private function attributableSessionsForWorkDateQuery(
        User $user,
        Carbon $workDate,
    ): Builder {
        return WorkSession::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $workDate->toDateString())
            ->where(function ($query): void {
                $query->where('is_attributable', true)->orWhereNull('is_attributable');
            });
    }

    /**
     * @return iterable<int, User>
     */
    private function resolveUsers(?iterable $users): iterable
    {
        if ($users !== null) {
            return $users;
        }

        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $this->roleService->attendanceTrackedRoleSlugs()))
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get()
            ->filter(fn (User $user): bool => $this->roleService->isAttendanceTracked($user));
    }
}
