<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\StaffDisplayNames;
use App\Services\Operations\OperationsRoleService;
use App\Services\Operations\WorkCalendarService;
use App\Services\Telegram\TelegramBotService;
use App\Services\Workforce\AutoLeaveRepeatAbsence;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Group alert and Auto Leave mark for Agents and Admins with an assigned
 * shift who have no desktop login after today's cutoff. Super Admin is
 * exempt. The incident ladder is 20, then 15, then 10, then 5 minutes past
 * shift start. Three late desktop logins in the month tighten later days to
 * 10 minutes. Mobile sessions do not count. Approved leave, weekly off,
 * holiday, and other off-duty days are skipped. A later desktop login does
 * not clear the mark; HR overrides that from the attendance screen.
 */
final class ShiftNoLoginTelegramService
{
    private const LOCK_SECONDS = 120;

    public function __construct(
        private readonly OperationsRoleService $roles,
        private readonly WorkCalendarService $calendar,
        private readonly QualifyingWorkSessionQuery $sessions,
        private readonly ApprovedLeaveCoverage $leave,
        private readonly StaffDisplayNames $names,
        private readonly TelegramBotService $telegram,
        private readonly ShiftNoLoginAutoLeaveRecorder $autoLeave,
    ) {}

    /**
     * @return array{status: string, reason: ?string, messages: list<string>, sent: int}
     */
    public function run(?string $date, ?string $now, bool $dryRun): array
    {
        $clock = $this->clock($now);
        $workDate = $date !== null && $date !== ''
            ? Carbon::parse($date.' 00:00:00', AgentPerformanceWindow::TIMEZONE)
            : $clock->copy()->startOfDay();
        $dateKey = $workDate->toDateString();
        $eligible = $this->eligible($workDate, $clock);
        $message = $this->message($workDate, $eligible);
        $base = [
            'reason' => null,
            'messages' => $message === null ? [] : [$message],
            'sent' => 0,
        ];

        if ($dryRun) {
            return array_merge($base, [
                'status' => 'dry_run',
                'reason' => $eligible === [] ? 'Nobody is due for a no-login alert.' : null,
            ]);
        }

        if (! (bool) config('team_telegram_broadcasts.no_login_enabled', false)) {
            return array_merge($base, [
                'status' => 'disabled',
                'reason' => 'Shift no-login Telegram is disabled.',
                'messages' => [],
            ]);
        }

        $chatId = $this->groupChatId();

        if ($chatId === null) {
            return array_merge($base, [
                'status' => 'failed',
                'reason' => 'Group chat ID is missing or invalid. Nothing was sent.',
                'messages' => [],
            ]);
        }

        $lock = Cache::lock('operations:team-broadcast:shift-no-login:'.$dateKey, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return array_merge($base, [
                'status' => 'failed',
                'reason' => 'Another no-login alert run is already in progress.',
                'messages' => [],
            ]);
        }

        try {
            $eligible = $this->mergeUnalerted($this->eligible($workDate, $clock), $dateKey, $chatId);
            $pending = [];

            foreach ($eligible as $person) {
                if ($this->hasReceipt($dateKey, $person['shift'], $person['id'], $chatId)) {
                    continue;
                }

                $pending[] = $person;
            }

            if ($pending === []) {
                return array_merge($base, [
                    'status' => 'skipped',
                    'reason' => 'No new no-login alerts are due.',
                    'messages' => [],
                ]);
            }

            foreach ($pending as $person) {
                $this->autoLeave->ensureMarked(
                    $person['id'],
                    $dateKey,
                    $person['shift'],
                    $person['grace'],
                    $person['prior'],
                );
            }

            if (! (bool) config('team_telegram_broadcasts.no_login_group_enabled', false)) {
                return array_merge($base, [
                    'status' => 'skipped',
                    'reason' => 'Shift no-login group Telegram is disabled.',
                    'messages' => [],
                ]);
            }

            $message = $this->message($workDate, $pending);
            $result = $this->telegram->sendMessage($chatId, (string) $message);

            if (! $result->success || $result->skipped) {
                Log::warning('Shift no-login Telegram was not delivered.', [
                    'skipped' => $result->skipped,
                    'error' => $result->error,
                ]);

                return array_merge($base, [
                    'status' => 'failed',
                    'reason' => $result->error ?? 'Telegram delivery failed. No receipts were written.',
                    'messages' => [],
                ]);
            }

            foreach ($pending as $person) {
                try {
                    AgentPerformanceTelegramReceipt::query()->create([
                        'delivery_kind' => AgentPerformanceTelegramReceipt::KIND_TEAM_SHIFT_NO_LOGIN,
                        'period' => 'daily',
                        'window_key' => $dateKey.'|'.$person['shift'],
                        'audience' => $this->audience($person['id']),
                        'target_id' => $chatId,
                        'telegram_message_id' => $result->messageId,
                        'delivered_at' => now(),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    continue;
                }
            }

            return array_merge($base, [
                'status' => 'sent',
                'messages' => [$message],
                'sent' => 1,
            ]);
        } finally {
            $lock->release();
        }
    }

    /**
     * @param  list<array{id: int, name: string, shift: string, grace: int, prior: int}>  $eligible
     * @return list<array{id: int, name: string, shift: string, grace: int, prior: int}>
     */
    private function mergeUnalerted(array $eligible, string $dateKey, string $chatId): array
    {
        $known = [];

        foreach ($eligible as $person) {
            $known[$person['id']] = true;
        }

        foreach ($this->autoLeave->activePeople($dateKey) as $person) {
            if (isset($known[$person['id']])) {
                continue;
            }

            if ($this->hasReceipt($dateKey, $person['shift'], $person['id'], $chatId)) {
                continue;
            }

            $eligible[] = $person;
        }

        return $eligible;
    }

    /**
     * @return list<array{id: int, name: string, shift: string, grace: int, prior: int}>
     */
    private function eligible(Carbon $workDate, Carbon $now): array
    {
        if ($this->calendar->isCompanyHoliday($workDate)) {
            return [];
        }

        $excluded = $this->excludedEmails();
        $staff = User::query()
            ->where('is_active', true)
            ->whereHas('roles', fn ($query) => $query->whereIn('name', $this->roles->attendanceTrackedRoleSlugs()))
            ->whereDoesntHave('roles', fn ($query) => $query->where('name', RolePermissionSeeder::ROLE_SUPERADMIN))
            ->orderBy('id')
            ->get();
        $leave = $this->leave->forDate($workDate);
        $dateKey = $workDate->toDateString();
        $staffIds = $staff->map(fn (User $user): int => (int) $user->id)->all();
        $reversed = $this->autoLeave->reversedUserIds($dateKey, $staffIds);
        $awaitingGrace = [];

        foreach ($staff as $user) {
            if (isset($leave[$user->id]) || isset($reversed[$user->id]) || $this->isExcluded($user, $excluded)) {
                continue;
            }

            if (! $this->roles->isAttendanceTracked($user) || $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
                continue;
            }

            $schedules = TeamMemberWorkSchedule::query()
                ->where('user_id', $user->id)
                ->effectiveOn($workDate)
                ->get();

            if ($schedules->count() !== 1) {
                continue;
            }

            /** @var TeamMemberWorkSchedule $schedule */
            $schedule = $schedules->first();

            if (! $this->calendar->isWorkingDay($schedule, $workDate)) {
                continue;
            }

            $start = $this->calendar->expectedWorkStartAt($schedule, $workDate);
            $awaitingGrace[] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'shift' => $start->format('H:i'),
                'start' => $start,
            ];
        }

        $awaitingIds = array_map(static fn (array $person): int => $person['id'], $awaitingGrace);
        $prior = $this->autoLeave->priorIncidentCounts($awaitingIds, $workDate);
        $lateDays = $this->autoLeave->priorLateLoginDayCounts($awaitingIds, $workDate);
        $candidates = [];

        foreach ($awaitingGrace as $person) {
            $previous = $prior[$person['id']] ?? 0;
            $grace = $this->autoLeave->effectiveGraceMinutes($previous, $lateDays[$person['id']] ?? 0);

            if ($now->lt($person['start']->copy()->addMinutes($grace))) {
                continue;
            }

            $candidates[] = [
                'id' => $person['id'],
                'name' => $person['name'],
                'shift' => $person['shift'],
                'grace' => $grace,
                'prior' => $previous,
            ];
        }

        if ($candidates === []) {
            return [];
        }

        $worked = $this->sessions->userIdsForDate(
            array_map(static fn (array $person): int => $person['id'], $candidates),
            $workDate->toDateString(),
        );
        $due = [];

        foreach ($candidates as $person) {
            if (isset($worked[$person['id']])) {
                continue;
            }

            $due[] = $person;
        }

        return $due;
    }

    /**
     * @param  list<array{id: int, name: string, shift: string, grace: int, prior: int}>  $people
     */
    private function message(Carbon $workDate, array $people): ?string
    {
        if ($people === []) {
            return null;
        }

        $labels = $this->names->labels(array_map(
            static fn (array $person): array => ['id' => $person['id'], 'name' => $person['name']],
            $people,
        ));
        $ids = array_map(static fn (array $person): int => $person['id'], $people);
        $monthCounts = AutoLeaveRepeatAbsence::unreversedCountsForMonth($workDate, $ids);
        $alreadyToday = AutoLeaveRepeatAbsence::unreversedUserIdsOnDate($workDate, $ids);
        $lines = array_map(
            function (array $person) use ($labels, $monthCounts, $alreadyToday): string {
                $count = $monthCounts[$person['id']] ?? 0;

                if (! isset($alreadyToday[$person['id']])) {
                    $count++;
                }

                return $this->personLine($person, $labels[$person['id']] ?? $person['name'], $count);
            },
            $people,
        );
        sort($lines);

        return 'Auto Leave · '.$workDate->format('j M Y')."\n\n".implode("\n", $lines);
    }

    /**
     * @param  array{id: int, name: string, shift: string, grace: int, prior: int}  $person
     */
    private function personLine(array $person, string $label, int $monthCount = 0): string
    {
        $detail = $this->autoLeave->usesLateLoginLimit($person['prior'], $person['grace'])
            ? 'late-login limit, '.$person['grace'].' min'
            : $person['grace'].' min';

        $line = '• '.$label.' — Marked Auto Leave due to non-login ('.$detail.')';
        $repeat = AutoLeaveRepeatAbsence::label($monthCount);

        if ($repeat !== null) {
            $line .= ' · '.$repeat;
        }

        return $line;
    }

    /**
     * @param  array<string, true>  $excluded
     */
    private function isExcluded(User $user, array $excluded): bool
    {
        $email = strtolower(trim((string) $user->email));

        return $email !== '' && isset($excluded[$email]);
    }

    /**
     * @return array<string, true>
     */
    private function excludedEmails(): array
    {
        $raw = (string) config('team_telegram_broadcasts.no_login_excluded_emails', '');
        $excluded = [];

        foreach (explode(',', $raw) as $email) {
            $email = strtolower(trim($email));

            if ($email !== '') {
                $excluded[$email] = true;
            }
        }

        return $excluded;
    }

    private function hasReceipt(string $date, string $shift, int $userId, string $chatId): bool
    {
        return AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_TEAM_SHIFT_NO_LOGIN)
            ->where('period', 'daily')
            ->where('window_key', $date.'|'.$shift)
            ->where('audience', $this->audience($userId))
            ->where('target_id', $chatId)
            ->exists();
    }

    private function audience(int $userId): string
    {
        return 'staff:'.$userId;
    }

    private function clock(?string $now): Carbon
    {
        if ($now === null || trim($now) === '') {
            return now()->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        }

        return Carbon::parse($now, AgentPerformanceWindow::TIMEZONE);
    }

    private function groupChatId(): ?string
    {
        $chatId = config('agent_performance_telegram.group_chat_id');

        if (is_int($chatId)) {
            $chatId = (string) $chatId;
        }

        if (! is_string($chatId)) {
            return null;
        }

        $chatId = trim($chatId);

        return preg_match('/^-?[1-9]\d{4,19}$/', $chatId) === 1 ? $chatId : null;
    }
}
