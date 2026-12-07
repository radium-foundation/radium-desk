<?php

namespace App\Services\Operations\AgentPerformance;

use App\Enums\ServiceCaseAutoCloseRule;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\WorkSessionEndReason;
use App\Models\ServiceCaseClosureAttribution;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkSession;
use App\Models\WorkSessionTimeoutEvent;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\WorkCalendarService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

final class AgentPerformanceAggregator
{
    public function __construct(
        private readonly OperationsRoleService $roles,
        private readonly AgentPerformanceSessionClip $clip,
        private readonly WorkCalendarService $calendar,
    ) {}

    public function aggregate(AgentPerformanceWindow $window): AgentPerformanceReport
    {
        $staff = $this->staff();
        $metrics = [];

        foreach ($staff as $user) {
            $metrics[$user->id] = [
                'active' => $window->sessionsCovered ? 0 : null,
                'idle' => $window->sessionsCovered ? 0 : null,
                'online' => $window->sessionsCovered ? 0 : null,
                'manual' => $window->attributionsCovered ? 0 : null,
                'miss' => $window->attributionsCovered ? 0 : null,
                'overdue' => $window->attributionsCovered ? 0 : null,
                'idle_miss' => $window->attributionsCovered ? 0 : null,
                'logouts' => $window->sessionsCovered ? 0 : null,
            ];
        }

        if ($window->sessionsCovered && $staff !== []) {
            $this->addSessions($window, $metrics);
            $this->addTimeouts($window, $metrics);
        }

        $scheduledShiftSeconds = $window->showsActiveShiftPercent()
            ? $this->scheduledShiftSecondsByUser($window, $staff)
            : [];

        $unassigned = null;
        $customerInactive = null;

        if ($window->attributionsCovered) {
            [$unassigned, $customerInactive] = $this->addAttributions($window, $metrics);
        }

        $rows = [];

        foreach ($staff as $user) {
            $row = $metrics[$user->id];
            $rows[] = new AgentPerformanceStaffRow(
                userId: $user->id,
                name: $this->displayName($user),
                activeSeconds: $row['active'],
                idleSeconds: $row['idle'],
                onlineSeconds: $row['online'],
                manualClosed: $row['manual'],
                agentMissTotal: $row['miss'],
                overdueMiss: $row['overdue'],
                idleMiss: $row['idle_miss'],
                autoLogouts: $row['logouts'],
                scheduledShiftSeconds: $scheduledShiftSeconds[$user->id] ?? null,
            );
        }

        usort($rows, function (AgentPerformanceStaffRow $left, AgentPerformanceStaffRow $right): int {
            if ($left->activeSeconds === null || $right->activeSeconds === null) {
                return [$left->name, $left->userId] <=> [$right->name, $right->userId];
            }

            return [
                $right->activeSeconds,
                $right->manualClosed ?? 0,
                $left->agentMissTotal ?? 0,
                $left->autoLogouts ?? 0,
                $left->name,
                $left->userId,
            ] <=> [
                $left->activeSeconds,
                $left->manualClosed ?? 0,
                $right->agentMissTotal ?? 0,
                $right->autoLogouts ?? 0,
                $right->name,
                $right->userId,
            ];
        });

        $totalLogouts = null;

        if ($window->sessionsCovered) {
            $totalLogouts = 0;

            foreach ($rows as $row) {
                $totalLogouts += (int) $row->autoLogouts;
            }
        }

        return new AgentPerformanceReport(
            window: $window,
            staff: $rows,
            unassignedMiss: $unassigned,
            customerInactive: $customerInactive,
            totalStaffAutoLogouts: $totalLogouts,
        );
    }

    /**
     * Staff who belong on the Sunday Duty board. Sub-minute active time with
     * zero actions is excluded; a case action still counts with 0:00 active.
     *
     * @return list<AgentPerformanceStaffRow>
     */
    public function sundayDutyStaff(AgentPerformanceReport $report): array
    {
        return array_values(array_filter(
            $report->staff,
            fn (AgentPerformanceStaffRow $row): bool => $row->qualifiesForSundayDuty(),
        ));
    }

    /**
     * Scheduled working-shift seconds in the window. Weekly offs, company
     * holidays, and approved leave days (including half-days) contribute
     * nothing. A day with no schedule contributes nothing.
     *
     * @param  list<User>  $staff
     * @return array<int, int>
     */
    private function scheduledShiftSecondsByUser(AgentPerformanceWindow $window, array $staff): array
    {
        $seconds = [];
        $this->calendar->beginReadBatch();

        try {
            foreach ($staff as $user) {
                $seconds[$user->id] = $this->scheduledShiftSeconds($user, $window);
            }
        } finally {
            $this->calendar->endReadBatch();
        }

        return $seconds;
    }

    private function scheduledShiftSeconds(User $user, AgentPerformanceWindow $window): int
    {
        if (! TeamMemberWorkSchedule::query()->where('user_id', $user->id)->exists()) {
            return 0;
        }

        $day = $window->startsAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $last = $window->endsAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE)->startOfDay();
        $seconds = 0;

        while ($day->lte($last)) {
            $seconds += $this->scheduledShiftSecondsOn($user, $day);
            $day->addDay();
        }

        return $seconds;
    }

    private function scheduledShiftSecondsOn(User $user, Carbon $day): int
    {
        if ($this->calendar->isCompanyHoliday($day)) {
            return 0;
        }

        $schedule = $this->calendar->scheduleFor($user, $day);

        if ($schedule === null || ! $this->calendar->isWorkingDay($schedule, $day)) {
            return 0;
        }

        if ($this->calendar->hasApprovedLeave($user, $day)) {
            return 0;
        }

        return $this->calendar->expectedWorkingMinutes($schedule) * 60;
    }

    /**
     * @return list<User>
     */
    private function staff(): array
    {
        return User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $this->roles->attendanceTrackedRoleSlugs()))
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', RolePermissionSeeder::ROLE_SUPERADMIN))
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * @param  array<int, array<string, int|null>>  $metrics
     */
    private function addSessions(AgentPerformanceWindow $window, array &$metrics): void
    {
        $sessions = WorkSession::query()
            ->where('is_attributable', true)
            ->whereIn('user_id', array_keys($metrics))
            ->where('login_at', $window->endComparison(), $window->endsAt)
            ->where(function ($query) use ($window): void {
                $query->whereNull('logout_at')
                    ->orWhere('logout_at', '>=', $window->sessionsQueryStart());
            })
            ->get();

        foreach ($sessions as $session) {
            if (! array_key_exists($session->user_id, $metrics) || $session->login_at === null) {
                continue;
            }

            $clipped = $this->clip->clip(
                loginAt: $session->login_at,
                logoutAt: $session->logout_at,
                windowStart: $window->sessionsQueryStart(),
                windowEnd: $window->endsAt,
                snapshotAt: $window->snapshotAt,
                storedActiveSeconds: (int) $session->active_duration_seconds,
                storedIdleSeconds: (int) $session->idle_duration_seconds,
            );

            if ($clipped === null) {
                continue;
            }

            $metrics[$session->user_id]['active'] += $clipped['active'];
            $metrics[$session->user_id]['idle'] += $clipped['idle'];
            $metrics[$session->user_id]['online'] += $clipped['online'];
        }
    }

    /**
     * @param  array<int, array<string, int|null>>  $metrics
     */
    private function addTimeouts(AgentPerformanceWindow $window, array &$metrics): void
    {
        $start = $window->sessionsQueryStart();
        $end = $window->endsAt;
        $userIds = array_keys($metrics);
        $reasons = [
            WorkSessionEndReason::AwayTimeout->value,
            WorkSessionEndReason::HumanInactivityStaff->value,
        ];
        $counted = [];
        $seenFallback = [];

        $sessions = WorkSession::query()
            ->where('is_attributable', true)
            ->whereIn('user_id', $userIds)
            ->whereIn('ended_reason', $reasons)
            ->where('logout_at', '>=', $start)
            ->where('logout_at', $window->endComparison(), $end)
            ->get(['id', 'user_id', 'ended_reason', 'logout_at']);

        foreach ($sessions as $session) {
            $userId = (int) $session->user_id;
            $counted['session:'.$session->id] = $userId;

            if ($session->logout_at !== null) {
                $seenFallback[$this->timeoutFingerprint(
                    $userId,
                    $this->reasonValue($session->ended_reason),
                    $session->logout_at,
                )] = true;
            }
        }

        $events = WorkSessionTimeoutEvent::query()
            ->whereIn('user_id', $userIds)
            ->whereIn('reason', $reasons)
            ->where('occurred_at', '>=', $start)
            ->where('occurred_at', $window->endComparison(), $end)
            ->get(['id', 'user_id', 'reason', 'occurred_at', 'work_session_id']);

        $shadowedOrphans = $this->shadowedHumanInactivityOrphanIds($events);

        foreach ($events as $event) {
            $userId = (int) $event->user_id;
            $fingerprint = $this->timeoutFingerprint(
                $userId,
                $this->reasonValue($event->reason),
                $event->occurred_at,
            );

            if ($event->work_session_id !== null) {
                $key = 'session:'.$event->work_session_id;

                if (! isset($counted[$key])) {
                    $counted[$key] = $userId;
                }

                $seenFallback[$fingerprint] = true;

                continue;
            }

            if (isset($seenFallback[$fingerprint]) || isset($shadowedOrphans[(int) $event->id])) {
                continue;
            }

            $counted['event:'.$event->id] = $userId;
            $seenFallback[$fingerprint] = true;
        }

        foreach ($counted as $userId) {
            if (array_key_exists($userId, $metrics)) {
                $metrics[$userId]['logouts']++;
            }
        }
    }

    /**
     * Orphan human-inactivity rows written when the browser returned after the
     * desk session was already closed, and before the next login. They repeat
     * the session timeout and are not a second auto-logout. Standalone events
     * with no preceding away or staff-inactivity session still count.
     *
     * The preceding session may sit outside this window. Suppressing the echo
     * keeps the logout on the window that contains the real session end.
     *
     * @param  Collection<int, WorkSessionTimeoutEvent>  $events
     * @return array<int, true>
     */
    private function shadowedHumanInactivityOrphanIds($events): array
    {
        $orphans = $events->filter(function (WorkSessionTimeoutEvent $event): bool {
            return $event->work_session_id === null
                && $this->reasonValue($event->reason) === WorkSessionEndReason::HumanInactivityStaff->value
                && $event->occurred_at !== null;
        });

        if ($orphans->isEmpty()) {
            return [];
        }

        $latestOrphan = $orphans->sortByDesc(
            fn (WorkSessionTimeoutEvent $event): int => $event->occurred_at->getTimestamp(),
        )->first();

        if (! $latestOrphan instanceof WorkSessionTimeoutEvent) {
            return [];
        }

        $sessionsByUser = WorkSession::query()
            ->whereIn('user_id', $orphans->pluck('user_id')->unique()->values()->all())
            ->where(function ($query) use ($latestOrphan): void {
                $query->where('login_at', '<=', $latestOrphan->occurred_at)
                    ->orWhere('logout_at', '<=', $latestOrphan->occurred_at);
            })
            ->get(['id', 'user_id', 'login_at', 'logout_at', 'ended_reason', 'is_attributable'])
            ->groupBy('user_id');

        $shadowed = [];

        foreach ($orphans as $event) {
            $userSessions = $sessionsByUser->get($event->user_id);

            if ($userSessions === null || $event->occurred_at === null) {
                continue;
            }

            $preceding = null;

            foreach ($userSessions as $session) {
                if (! $session instanceof WorkSession || $session->logout_at === null) {
                    continue;
                }

                if ($session->logout_at->gt($event->occurred_at)) {
                    continue;
                }

                if ($preceding === null
                    || $session->logout_at->gt($preceding->logout_at)
                    || ($session->logout_at->equalTo($preceding->logout_at) && $session->id > $preceding->id)) {
                    $preceding = $session;
                }
            }

            if (! $preceding instanceof WorkSession || ! $preceding->is_attributable || $preceding->logout_at === null) {
                continue;
            }

            $precedingReason = $this->reasonValue($preceding->ended_reason);

            if (! in_array($precedingReason, [
                WorkSessionEndReason::AwayTimeout->value,
                WorkSessionEndReason::HumanInactivityStaff->value,
            ], true)) {
                continue;
            }

            $nextLogin = null;

            foreach ($userSessions as $session) {
                if (! $session instanceof WorkSession
                    || $session->id === $preceding->id
                    || $session->login_at === null
                    || $session->login_at->lt($preceding->logout_at)) {
                    continue;
                }

                if ($nextLogin === null
                    || $session->login_at->lt($nextLogin->login_at)
                    || ($session->login_at->equalTo($nextLogin->login_at) && $session->id < $nextLogin->id)) {
                    $nextLogin = $session;
                }
            }

            if ($nextLogin instanceof WorkSession
                && $nextLogin->login_at !== null
                && $nextLogin->login_at->lte($event->occurred_at)) {
                continue;
            }

            $shadowed[(int) $event->id] = true;
        }

        return $shadowed;
    }

    private function reasonValue(mixed $reason): string
    {
        return $reason instanceof WorkSessionEndReason ? $reason->value : (string) $reason;
    }

    private function timeoutFingerprint(int $userId, string $reason, mixed $at): string
    {
        $instant = $at instanceof \DateTimeInterface ? $at->getTimestamp() : (string) $at;

        return $userId.'|'.$reason.'|'.$instant;
    }

    /**
     * @param  array<int, array<string, int|null>>  $metrics
     * @return array{0: int, 1: int}
     */
    private function addAttributions(AgentPerformanceWindow $window, array &$metrics): array
    {
        $rows = ServiceCaseClosureAttribution::query()
            ->where('closed_at', '>=', $window->attributionsQueryStart())
            ->where('closed_at', $window->endComparison(), $window->endsAt)
            ->whereIn('source', [
                ServiceCaseClosureSource::Manual->value,
                ServiceCaseClosureSource::AutoClosedAgentMiss->value,
                ServiceCaseClosureSource::AutoClosedCustomerInactive->value,
            ])
            ->get(['source', 'rule_code', 'actor_user_id', 'missed_by_user_id']);

        $unassigned = 0;
        $customerInactive = 0;

        foreach ($rows as $row) {
            $source = $row->source instanceof ServiceCaseClosureSource ? $row->source->value : (string) $row->source;
            $rule = $row->rule_code instanceof ServiceCaseAutoCloseRule ? $row->rule_code->value : $row->rule_code;

            if ($source === ServiceCaseClosureSource::AutoClosedCustomerInactive->value) {
                $customerInactive++;

                continue;
            }

            if ($source === ServiceCaseClosureSource::Manual->value) {
                $actorId = $row->actor_user_id;

                if ($actorId !== null && array_key_exists((int) $actorId, $metrics)) {
                    $metrics[(int) $actorId]['manual']++;
                }

                continue;
            }

            if ($row->missed_by_user_id === null) {
                $unassigned++;

                continue;
            }

            $missedBy = (int) $row->missed_by_user_id;

            if (! array_key_exists($missedBy, $metrics)) {
                continue;
            }

            $metrics[$missedBy]['miss']++;

            if ($rule === ServiceCaseAutoCloseRule::OverdueAppointment3d->value) {
                $metrics[$missedBy]['overdue']++;
            } elseif ($rule === ServiceCaseAutoCloseRule::Idle7d->value) {
                $metrics[$missedBy]['idle_miss']++;
            }
        }

        return [$unassigned, $customerInactive];
    }

    private function displayName(User $user): string
    {
        $name = trim((string) $user->name);

        if ($name !== '') {
            return $name;
        }

        return trim(trim((string) $user->first_name).' '.trim((string) $user->last_name));
    }
}
