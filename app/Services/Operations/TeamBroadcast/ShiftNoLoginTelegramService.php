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
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Group alert for attendance-tracked staff still not logged in 30 minutes
 * after their own configured shift start. It reads sessions and leave, and
 * does not write attendance, leave, or payroll rows.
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
            $eligible = $this->eligible($workDate, $clock);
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
     * @return list<array{id: int, name: string, shift: string}>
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
            ->orderBy('id')
            ->get();
        $leave = $this->leave->forDate($workDate);
        $candidates = [];

        foreach ($staff as $user) {
            if (isset($leave[$user->id]) || $this->isExcluded($user, $excluded)) {
                continue;
            }

            if (! $this->roles->isAttendanceTracked($user)) {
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

            if ($now->lt($start->copy()->addMinutes(30))) {
                continue;
            }

            $candidates[] = [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'shift' => $start->format('H:i'),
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
     * @param  list<array{id: int, name: string, shift: string}>  $people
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
        $lines = array_map(
            static fn (array $person): string => '• '.($labels[$person['id']] ?? $person['name']).' - Not Logged in (may be on sick leave)',
            $people,
        );
        sort($lines);

        return 'Not logged in · '.$workDate->format('j M Y')."\n\n".implode("\n", $lines);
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
