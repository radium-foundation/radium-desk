<?php

namespace App\Services\Operations;

use App\Data\Operations\LateLoginGateDecision;
use App\Enums\LateLoginBlockStatus;
use App\Enums\LateLoginBlockTrigger;
use App\Enums\LateLoginGateInAppKind;
use App\Models\LateLoginUnblock;
use App\Models\LeaveRequest;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WorkforceAttendanceDay;
use App\Models\WorkSession;
use App\Notifications\LateLoginGateNotification;
use App\Services\AuditLogService;
use App\Services\Telegram\TelegramBotService;
use App\Services\Workforce\AutoLeaveAutoResolver;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class LateLoginGateService
{
    public const TIMEZONE = 'Asia/Kolkata';

    public const WARNING_SESSION_KEY = 'late_login_warning';

    public const AUDIT_UNBLOCKED = 'attendance.late_login.unblocked';

    public function __construct(
        private readonly WorkCalendarService $calendar,
        private readonly TelegramBotService $telegram,
        private readonly AuditLogService $auditLog,
        private readonly AutoLeaveAutoResolver $autoLeaveAutoResolver,
    ) {}

    public function canUnblock(?User $user): bool
    {
        if ($user === null) {
            return false;
        }

        return $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)
            || $user->hasRole(RolePermissionSeeder::ROLE_OPERATIONS_ADMIN)
            || $user->can(RolePermissionSeeder::PERMISSION_LATE_LOGIN_UNBLOCK);
    }

    public function evaluate(User $user, ?Carbon $at = null): LateLoginGateDecision
    {
        $at = $this->clock($at);

        if (! $this->enabled() || ! $this->isSubjectToGate($user)) {
            return LateLoginGateDecision::allow();
        }

        if ($this->isExcusedDay($user, $at)) {
            return LateLoginGateDecision::allow();
        }

        if ($this->hasAttributableSessionToday($user, $at) || $this->hasSameDayUnblock($user, $at)) {
            return LateLoginGateDecision::allow();
        }

        $comparison = $this->calendar->compareLoginToSchedule($user, $at);
        $minutesLate = (int) ($comparison['minutes_late'] ?? 0);

        if ($minutesLate <= 0) {
            return LateLoginGateDecision::allow();
        }

        $monthlyCount = $this->monthlyLateCountIncludingToday($user, $at);
        $trigger = $this->triggerFor($minutesLate, $monthlyCount);

        if ($trigger !== null) {
            $this->recordBlock($user, $at, $minutesLate, $monthlyCount, $trigger);

            return LateLoginGateDecision::blocked($this->loginMessage($minutesLate));
        }

        if ($this->isFourthLateWarning($minutesLate, $monthlyCount)) {
            $message = $this->warningMessage($monthlyCount);
            $this->notifyWarningOnce($user, $at, $minutesLate, $monthlyCount, $message);

            return LateLoginGateDecision::warning($message);
        }

        return LateLoginGateDecision::allow();
    }

    /**
     * @return Collection<int, array{
     *     id: int,
     *     name: string,
     *     shift_start: string,
     *     minutes_late: int,
     *     monthly_late_count: int,
     *     trigger_label: string,
     *     unblock_url: string
     * }>
     */
    public function todayBlocked(?Carbon $at = null): Collection
    {
        $day = $this->clock($at);

        return LateLoginUnblock::query()
            ->with('user')
            ->whereDate('work_date', $day->toDateString())
            ->where('status', LateLoginBlockStatus::Blocked)
            ->orderBy('blocked_at')
            ->get()
            ->map(function (LateLoginUnblock $row) use ($day): array {
                return [
                    'id' => (int) $row->id,
                    'name' => $row->user?->name ?: 'Staff member',
                    'shift_start' => $this->shiftStartLabel($row->user, $day),
                    'minutes_late' => (int) $row->minutes_late,
                    'monthly_late_count' => (int) $row->monthly_late_count,
                    'trigger_label' => $row->trigger_type?->label() ?? '',
                    'unblock_url' => route('workforce-management.late-login-blocks.unblock', $row),
                ];
            });
    }

    public function unblock(LateLoginUnblock $record, User $actor, ?string $note): LateLoginUnblock
    {
        $note = $this->blankToNull($note);
        $old = [
            'status' => $record->status?->value,
            'unblocked_by_user_id' => $record->unblocked_by_user_id,
            'unblocked_at' => $record->unblocked_at?->toIso8601String(),
            'unblock_note' => $record->unblock_note,
        ];

        $record->forceFill([
            'status' => LateLoginBlockStatus::Unblocked,
            'unblocked_by_user_id' => $actor->id,
            'unblocked_at' => now(),
            'unblock_note' => $note,
        ])->save();

        $this->auditLog->log(
            userId: (int) $actor->id,
            event: self::AUDIT_UNBLOCKED,
            auditable: $record,
            oldValues: $old,
            newValues: [
                'status' => LateLoginBlockStatus::Unblocked->value,
                'unblocked_by_user_id' => $actor->id,
                'unblocked_at' => $record->unblocked_at?->toIso8601String(),
                'unblock_note' => $note,
                'user_id' => $record->user_id,
                'work_date' => $record->work_date?->toDateString(),
                'minutes_late' => $record->minutes_late,
                'monthly_late_count' => $record->monthly_late_count,
                'trigger_type' => $record->trigger_type?->value,
            ],
        );

        $employee = $record->user;

        if ($employee !== null && $record->work_date !== null) {
            $dateKey = $record->work_date->toDateString();
            $blockMinutesLate = (int) $record->minutes_late;

            if ($blockMinutesLate > 0) {
                $attendanceDay = WorkforceAttendanceDay::query()
                    ->where('user_id', $employee->id)
                    ->whereDate('work_date', $dateKey)
                    ->first();

                if ($attendanceDay !== null && (int) $attendanceDay->minutes_late <= 0) {
                    $attendanceDay->forceFill(['minutes_late' => $blockMinutesLate])->save();
                }
            }

            $workDay = $record->work_date->copy()->timezone(self::TIMEZONE)->startOfDay();
            $this->autoLeaveAutoResolver->resolveIfActive(
                $employee,
                $workDay,
                'auto_resolved_on_unblock',
                $actor,
                now()->timezone(self::TIMEZONE),
            );
        }

        return $record;
    }

    private function recordBlock(
        User $user,
        Carbon $at,
        int $minutesLate,
        int $monthlyCount,
        LateLoginBlockTrigger $trigger,
    ): void {
        $record = LateLoginUnblock::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $at->toDateString())
            ->first() ?? new LateLoginUnblock([
                'user_id' => $user->id,
                'work_date' => $at->toDateString(),
            ]);

        if ($record->status === LateLoginBlockStatus::Unblocked) {
            return;
        }

        $alreadyNotified = $record->notified_at !== null;
        $now = now();

        $record->fill([
            'status' => LateLoginBlockStatus::Blocked,
            'trigger_type' => $trigger,
            'minutes_late' => min(65535, $minutesLate),
            'monthly_late_count' => min(255, $monthlyCount),
            'last_attempt_at' => $now,
        ]);

        if (! $record->exists || $record->blocked_at === null) {
            $record->blocked_at = $now;
        }

        $record->save();

        if ($alreadyNotified) {
            return;
        }

        try {
            $this->dispatchBlockAlert($user, $record, $at, $minutesLate, $monthlyCount, $trigger);
        } catch (\Throwable $exception) {
            Log::warning('late_login.block_alert_failed', [
                'user_id' => $user->id,
                'work_date' => $at->toDateString(),
                'error' => $exception->getMessage(),
            ]);
        }

        $record->forceFill(['notified_at' => now()])->save();
    }

    private function dispatchBlockAlert(
        User $user,
        LateLoginUnblock $record,
        Carbon $at,
        int $minutesLate,
        int $monthlyCount,
        LateLoginBlockTrigger $trigger,
    ): void {
        $url = route('workforce-management.late-login-blocks.index');
        $shiftStart = $this->shiftStartLabel($user, $at);
        $name = $user->name ?: 'Staff member';
        $message = implode("\n", [
            'Late login blocked',
            '',
            $name.' cannot sign in.',
            'Shift start: '.$shiftStart.' IST',
            'Now: '.$at->format('H:i').' IST',
            'Minutes late: '.$minutesLate,
            'Late logins this month: '.$monthlyCount,
            'Reason: '.$trigger->label(),
            '',
            'Open Late-Login Blocks: '.$url,
        ]);

        $this->notifyUserInApp(
            $user,
            'Late login blocked',
            'You are '.$minutesLate.' min late ('.$trigger->label().'). Late logins this month: '.$monthlyCount.'.',
            $url,
            LateLoginGateInAppKind::LoginLockSubject,
        );

        $this->notifyRecipients(
            recipients: $this->blockRecipients(),
            title: 'Late login blocked',
            message: $name.' is '.$minutesLate.' min late ('.$trigger->label().'). Late logins this month: '.$monthlyCount.'.',
            url: $url,
            telegramText: $message,
            inAppKind: LateLoginGateInAppKind::LoginLockEscalation,
        );
    }

    private function notifyUserInApp(
        User $user,
        string $title,
        string $message,
        string $url,
        LateLoginGateInAppKind $kind,
    ): void {
        try {
            $user->notify(new LateLoginGateNotification($title, $message, $url, $kind));
        } catch (\Throwable $exception) {
            Log::warning('late_login.subject_in_app_failed', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function notifyWarningOnce(
        User $user,
        Carbon $at,
        int $minutesLate,
        int $monthlyCount,
        string $banner,
    ): void {
        $key = 'late-login-warning:'.$user->id.':'.$at->toDateString();

        try {
            $first = Cache::add($key, true, $at->copy()->endOfDay());
        } catch (\Throwable $exception) {
            Log::warning('late_login.warning_cache_failed', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
            $first = true;
        }

        if (! $first) {
            return;
        }

        try {
            $url = route('workforce-management.late-login-blocks.index');
            $name = $user->name ?: 'Staff member';
            $shiftStart = $this->shiftStartLabel($user, $at);
            $staffTitle = 'Late login warning';
            $staffMessage = 'You signed in '.$minutesLate.' min after '.$shiftStart.' IST. '.$banner;
            $this->notifyUserInApp(
                $user,
                $staffTitle,
                $staffMessage,
                $url,
                LateLoginGateInAppKind::LateLoginWarning,
            );

            $this->notifyTelegramOnly(
                recipients: $this->shipraRecipients(),
                telegramText: implode("\n", [
                    'Late login notice',
                    '',
                    $name.' signed in '.$minutesLate.' minutes after shift start ('.$shiftStart.' IST).',
                    'Late logins this month: '.$monthlyCount.'.',
                    $banner,
                ]),
            );
        } catch (\Throwable $exception) {
            Log::warning('late_login.warning_alert_failed', [
                'user_id' => $user->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function notifyRecipients(
        Collection $recipients,
        string $title,
        string $message,
        string $url,
        string $telegramText,
        LateLoginGateInAppKind $inAppKind = LateLoginGateInAppKind::LoginLockEscalation,
    ): void {
        foreach ($recipients as $recipient) {
            try {
                $recipient->notify(new LateLoginGateNotification($title, $message, $url, $inAppKind));
            } catch (\Throwable $exception) {
                Log::warning('late_login.in_app_failed', [
                    'recipient_id' => $recipient->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            $this->sendTelegramTo($recipient, $telegramText);
        }
    }

    /**
     * @param  Collection<int, User>  $recipients
     */
    private function notifyTelegramOnly(Collection $recipients, string $telegramText): void
    {
        foreach ($recipients as $recipient) {
            $this->sendTelegramTo($recipient, $telegramText);
        }
    }

    private function sendTelegramTo(User $recipient, string $telegramText): void
    {
        $chatId = trim((string) $recipient->telegram_chat_id);
        if ($chatId === '' || ! $recipient->telegram_notifications_enabled) {
            return;
        }

        try {
            $this->telegram->sendMessage($chatId, $telegramText);
        } catch (\Throwable $exception) {
            Log::warning('late_login.telegram_failed', [
                'recipient_id' => $recipient->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return Collection<int, User>
     */
    private function blockRecipients(): Collection
    {
        return $this->shipraRecipients()
            ->merge(
                User::query()
                    ->role(RolePermissionSeeder::ROLE_SUPERADMIN)
                    ->where('is_active', true)
                    ->get()
            )
            ->unique('id')
            ->values();
    }

    /**
     * @return Collection<int, User>
     */
    private function shipraRecipients(): Collection
    {
        $email = strtolower(trim((string) config('workforce.leave_approver.email', '')));

        if ($email === '') {
            return collect();
        }

        $shipra = User::query()
            ->whereRaw('LOWER(email) = ?', [$email])
            ->where('is_active', true)
            ->first();

        return $shipra === null ? collect() : collect([$shipra]);
    }

    private function isSubjectToGate(User $user): bool
    {
        if ($this->canUnblock($user)) {
            return false;
        }

        return $user->hasAnyRole([
            RolePermissionSeeder::ROLE_AGENT,
            RolePermissionSeeder::ROLE_ADMIN,
        ]);
    }

    /**
     * Holidays, weekly offs, missing schedules, and approved leave (including
     * half-day and late-arrival exceptions) never block.
     */
    private function isExcusedDay(User $user, Carbon $at): bool
    {
        if ($this->calendar->isCompanyHoliday($at)) {
            return true;
        }

        $schedule = $this->calendar->scheduleFor($user, $at);

        if ($schedule === null || ! $this->calendar->isWorkingDay($schedule, $at)) {
            return true;
        }

        return $this->hasLeaveOrLateArrivalException($user, $at);
    }

    private function hasLeaveOrLateArrivalException(User $user, Carbon $at): bool
    {
        $leave = $this->calendar->approvedLeaveRequest($user, $at);

        if (! $leave instanceof LeaveRequest) {
            return false;
        }

        if ($leave->isHalfDay() || $leave->is_half_day_exception) {
            return true;
        }

        $metadata = is_array($leave->policy_metadata) ? $leave->policy_metadata : [];
        $exceptionType = strtolower(trim((string) ($metadata['exception_type'] ?? '')));

        if (in_array($exceptionType, ['late_arrival', 'late-arrival', 'late_login'], true)) {
            return true;
        }

        return $leave->status !== null;
    }

    private function hasAttributableSessionToday(User $user, Carbon $at): bool
    {
        return WorkSession::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $at->toDateString())
            ->where('is_attributable', true)
            ->exists();
    }

    private function hasSameDayUnblock(User $user, Carbon $at): bool
    {
        return LateLoginUnblock::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', $at->toDateString())
            ->where('status', LateLoginBlockStatus::Unblocked)
            ->exists();
    }

    private function monthlyLateCountIncludingToday(User $user, Carbon $at): int
    {
        $prior = WorkforceAttendanceDay::query()
            ->where('user_id', $user->id)
            ->whereDate('work_date', '>=', $at->copy()->startOfMonth()->toDateString())
            ->whereDate('work_date', '<', $at->toDateString())
            ->where('is_working_day', true)
            ->where('is_company_holiday', false)
            ->where('is_on_leave', false)
            ->where('minutes_late', '>', 0)
            ->count();

        return $prior + 1;
    }

    private function triggerFor(int $minutesLate, int $monthlyCount): ?LateLoginBlockTrigger
    {
        if ($minutesLate >= $this->severeMinutes()) {
            return LateLoginBlockTrigger::Severe30;
        }

        if ($monthlyCount >= $this->monthlyThreshold() && $minutesLate > $this->repeatMinutes()) {
            return LateLoginBlockTrigger::RepeatFifthOver15;
        }

        return null;
    }

    private function isFourthLateWarning(int $minutesLate, int $monthlyCount): bool
    {
        return $monthlyCount === $this->monthlyThreshold() - 1
            && $minutesLate > 0
            && $minutesLate < $this->severeMinutes();
    }

    private function loginMessage(int $minutesLate): string
    {
        return 'Your login is paused due to late arrival ('.$minutesLate.' min after shift start). Please contact Shipra to unlock today\'s shift.';
    }

    private function warningMessage(int $monthlyCount): string
    {
        return $this->ordinal($monthlyCount).' late login this month — your next late login over '
            .$this->repeatMinutes().' minutes will require Shipra\'s unblock';
    }

    private function shiftStartLabel(?User $user, Carbon $at): string
    {
        if ($user === null) {
            return '—';
        }

        $schedule = $this->calendar->scheduleFor($user, $at);

        if (! $schedule instanceof TeamMemberWorkSchedule) {
            return '—';
        }

        return $this->calendar->expectedWorkStartAt($schedule, $at)->format('H:i');
    }

    private function ordinal(int $number): string
    {
        $suffix = 'th';

        if (! in_array($number % 100, [11, 12, 13], true)) {
            $suffix = match ($number % 10) {
                1 => 'st',
                2 => 'nd',
                3 => 'rd',
                default => 'th',
            };
        }

        return $number.$suffix;
    }

    private function enabled(): bool
    {
        return filter_var(config('presence.late_login_block_enabled', true), FILTER_VALIDATE_BOOLEAN);
    }

    private function monthlyThreshold(): int
    {
        return max(1, (int) config('presence.late_login_block_monthly_count', 5));
    }

    private function repeatMinutes(): int
    {
        return max(0, (int) config('presence.late_login_block_repeat_minutes', 15));
    }

    private function severeMinutes(): int
    {
        return max(1, (int) config('presence.late_login_block_severe_minutes', 30));
    }

    private function clock(?Carbon $at): Carbon
    {
        return ($at ?? now())->copy()->timezone(self::TIMEZONE);
    }

    private function blankToNull(?string $note): ?string
    {
        $note = trim((string) $note);

        return $note === '' ? null : $note;
    }
}
