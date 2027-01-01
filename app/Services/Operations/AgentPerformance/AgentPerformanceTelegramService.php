<?php

namespace App\Services\Operations\AgentPerformance;

use App\Data\Telegram\TelegramSendResult;
use App\Enums\LeaveDuration;
use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\User;
use App\Services\Dashboard\TeamActivityCallMetricsService;
use App\Services\Inbox\InboxPerformanceService;
use App\Services\Operations\SuperAdminTelegramRecipientService;
use App\Services\Operations\TeamBroadcast\ApprovedLeaveCoverage;
use App\Services\Operations\TeamBroadcast\QualifyingWorkSessionQuery;
use App\Services\Telegram\TelegramBotService;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class AgentPerformanceTelegramService
{
    public const AUDIENCE_ALL = 'all';

    public const AUDIENCE_GROUP = 'group';

    public const AUDIENCE_SUPERADMIN = 'superadmin';

    public const AUDIENCES = [
        self::AUDIENCE_ALL,
        self::AUDIENCE_GROUP,
        self::AUDIENCE_SUPERADMIN,
    ];

    /**
     * Receipt period for the Monday-only Sunday duty summary. Distinct from `daily`
     * so a retry skips this message without suppressing Monday's own leaderboard.
     */
    public const PERIOD_SUNDAY_DUTY = 'sunday_duty';

    private const LOCK_SECONDS = 120;

    public function __construct(
        private readonly AgentPerformanceWindowResolver $windows,
        private readonly AgentPerformanceAggregator $aggregator,
        private readonly AgentPerformanceGroupFormatter $groupFormatter,
        private readonly AgentPerformanceSuperAdminFormatter $superAdminFormatter,
        private readonly ApprovedLeaveCoverage $approvedLeave,
        private readonly QualifyingWorkSessionQuery $workedSessions,
        private readonly TeamActivityCallMetricsService $callMetrics,
        private readonly SuperAdminTelegramRecipientService $recipients,
        private readonly TelegramBotService $telegram,
        private readonly InboxPerformanceService $inboxPerformance,
    ) {}

    /**
     * @return array{
     *     status: string,
     *     reason: ?string,
     *     period: string,
     *     window_key: string,
     *     sunday_duty_messages: list<string>,
     *     group_messages: list<string>,
     *     superadmin_messages: list<string>,
     *     sent: int,
     *     skipped: int,
     *     failed: int
     * }
     */
    public function run(string $period, ?string $date, string $audience, bool $dryRun): array
    {
        $window = $this->windows->resolve($period, $date);
        $report = $this->aggregator->aggregate($window);
        $selected = $this->selectedAudiences($audience);
        $sendGroup = $this->sendsGroupLeaderboard($window, $selected);
        // The group copy is the only copy once that post will actually land.
        // Skip building the owner DM so a weekly, monthly, FY, or group-daily
        // run does not hydrate a second full report.
        $sendOwner = in_array(self::AUDIENCE_SUPERADMIN, $selected, true)
            && ! $this->groupReceivesThisPeriod($window, $selected);
        $includeSundayDuty = $sendGroup || $sendOwner;
        $sundayDuty = $includeSundayDuty
            ? $this->sundayDuty($window)
            : ['window_key' => null, 'messages' => [], 'formatted' => false];
        $sundayError = $sundayDuty['formatted'] ? $this->groupFormatter->chunkError : null;
        $groupContext = $sendGroup ? $this->groupContext($window, $report) : null;
        $groupMessages = $sendGroup ? $this->groupFormatter->chunks($report, $groupContext) : [];
        $superadminContext = $sendOwner && $window->period === 'daily'
            ? $this->groupContext($window, $report)
            : null;
        $superadminMessages = $sendOwner
            ? $this->superAdminFormatter->chunks($report, $superadminContext)
            : [];

        $base = [
            'period' => $window->period,
            'window_key' => $window->windowKey,
            'sunday_duty_messages' => $sundayDuty['messages'],
            'group_messages' => $groupMessages,
            'superadmin_messages' => $superadminMessages,
            'sent' => 0,
            'skipped' => 0,
            'failed' => 0,
            'reason' => null,
        ];

        if ($sundayError !== null || $this->groupFormatter->chunkError !== null) {
            return array_merge($base, [
                'status' => 'failed',
                'reason' => $sundayError ?? $this->groupFormatter->chunkError,
                'sunday_duty_messages' => [],
                'group_messages' => [],
                'failed' => 1,
            ]);
        }

        if ($dryRun) {
            return array_merge($base, ['status' => 'dry_run']);
        }

        if (! (bool) config('agent_performance_telegram.enabled', false)) {
            return array_merge($base, [
                'status' => 'disabled',
                'reason' => 'Agent performance Telegram is disabled.',
                'sunday_duty_messages' => [],
                'group_messages' => [],
                'superadmin_messages' => [],
            ]);
        }

        $liveAudiences = $this->enabledAudiences($selected, $window);

        if ($liveAudiences === []) {
            return array_merge($base, [
                'status' => 'disabled',
                'reason' => 'The requested audience flag is disabled.',
                'sunday_duty_messages' => [],
                'group_messages' => [],
                'superadmin_messages' => [],
            ]);
        }

        $plan = $this->preflight($liveAudiences);

        if ($plan['blocked']) {
            return array_merge($base, [
                'status' => 'blocked',
                'reason' => $plan['reason'],
                'sunday_duty_messages' => [],
                'group_messages' => [],
                'superadmin_messages' => [],
                'failed' => 1,
            ]);
        }

        $sent = 0;
        $skipped = 0;
        $failed = 0;

        if (in_array(self::AUDIENCE_GROUP, $liveAudiences, true)) {
            if ($sundayDuty['messages'] !== [] && $sundayDuty['window_key'] !== null) {
                $outcome = $this->deliver(
                    period: self::PERIOD_SUNDAY_DUTY,
                    windowKey: $sundayDuty['window_key'],
                    audience: self::AUDIENCE_GROUP,
                    targetId: $plan['group_chat_id'],
                    chunks: $sundayDuty['messages'],
                    beforeSend: fn (): bool => true,
                    parseMode: 'HTML',
                );
                $this->count($outcome, $sent, $skipped, $failed);
            }

            $outcome = $this->deliver(
                period: $window->period,
                windowKey: $window->windowKey,
                audience: self::AUDIENCE_GROUP,
                targetId: $plan['group_chat_id'],
                chunks: $groupMessages,
                beforeSend: fn (): bool => true,
                parseMode: 'HTML',
            );
            $this->count($outcome, $sent, $skipped, $failed);
        }

        if (in_array(self::AUDIENCE_SUPERADMIN, $liveAudiences, true)) {
            foreach ($plan['superadmins'] as $recipient) {
                if ($sundayDuty['messages'] !== [] && $sundayDuty['window_key'] !== null) {
                    $outcome = $this->deliver(
                        period: self::PERIOD_SUNDAY_DUTY,
                        windowKey: $sundayDuty['window_key'],
                        audience: self::AUDIENCE_SUPERADMIN,
                        targetId: (string) $recipient->id,
                        chunks: $sundayDuty['messages'],
                        beforeSend: function () use ($recipient): bool {
                            if (! $this->recipients->assertEligibleSuperAdminTelegramRecipient($recipient)) {
                                return false;
                            }

                            return trim((string) $recipient->fresh()?->telegram_chat_id) !== '';
                        },
                        chatIdResolver: fn (): string => trim((string) $recipient->fresh()?->telegram_chat_id),
                        parseMode: 'HTML',
                    );
                    $this->count($outcome, $sent, $skipped, $failed);
                }

                $outcome = $this->deliver(
                    period: $window->period,
                    windowKey: $window->windowKey,
                    audience: self::AUDIENCE_SUPERADMIN,
                    targetId: (string) $recipient->id,
                    chunks: $superadminMessages,
                    beforeSend: function () use ($recipient): bool {
                        if (! $this->recipients->assertEligibleSuperAdminTelegramRecipient($recipient)) {
                            return false;
                        }

                        return trim((string) $recipient->fresh()?->telegram_chat_id) !== '';
                    },
                    chatIdResolver: fn (): string => trim((string) $recipient->fresh()?->telegram_chat_id),
                    parseMode: 'HTML',
                );
                $this->count($outcome, $sent, $skipped, $failed);
            }
        }

        return array_merge($base, [
            'status' => $failed > 0 ? 'partial' : 'sent',
            'sent' => $sent,
            'skipped' => $skipped,
            'failed' => $failed,
        ]);
    }

    /**
     * Monday prepends Sunday duty when at least one person worked Sat 18:30 →
     * Sun 18:30 IST. Off-duty staff are omitted, not marked absent. A
     * sub-minute login with zero actions is omitted too. An empty Sunday
     * produces no message. The receipt uses PERIOD_SUNDAY_DUTY plus Sunday's
     * window key. Group and Owner DM use different audience and target id
     * values, so one retry cannot suppress the other.
     *
     * @return array{window_key: ?string, messages: list<string>, formatted: bool}
     */
    private function sundayDuty(AgentPerformanceWindow $daily): array
    {
        $empty = ['window_key' => null, 'messages' => [], 'formatted' => false];

        $sunday = $this->windows->sundayDutyWindow($daily);

        if ($sunday === null) {
            return $empty;
        }

        $report = $this->aggregator->aggregate($sunday);
        $workers = $this->aggregator->sundayDutyStaff($report);

        if ($workers === []) {
            return $empty;
        }

        $duty = new AgentPerformanceReport(
            window: $sunday,
            staff: $workers,
            unassignedMiss: null,
            customerInactive: null,
            totalStaffAutoLogouts: null,
        );
        $date = $sunday->snapshotAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE);

        return [
            'window_key' => $sunday->windowKey,
            'messages' => $this->groupFormatter->chunks(
                $duty,
                null,
                AgentPerformanceMessageChunker::TELEGRAM_LIMIT,
                'Sunday Duty · '.$date->format('j M Y'),
            ),
            'formatted' => true,
        ];
    }

    private function groupContext(AgentPerformanceWindow $window, AgentPerformanceReport $report): ?AgentPerformanceGroupContext
    {
        if ($window->period !== 'daily') {
            return null;
        }

        $userIds = array_map(
            fn (AgentPerformanceStaffRow $row): int => $row->userId,
            $report->staff,
        );
        $reportDay = $window->snapshotAt->copy()->timezone(AgentPerformanceWindow::TIMEZONE);
        $leave = [];

        foreach ($this->approvedLeave->forDate($reportDay) as $userId => $request) {
            if (! in_array((int) $userId, $userIds, true)) {
                continue;
            }

            $leave[(int) $userId] = $request->duration ?? LeaveDuration::FullDay;
        }

        try {
            $calls = $this->callMetrics->forUsersBetween(
                $userIds,
                $window->startsAt,
                $window->endsAt,
                $window->period === 'daily',
            );
            $unavailable = false;
        } catch (Throwable $exception) {
            Log::warning('Agent performance Telegram: call metrics unavailable.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
            $calls = [];
            $unavailable = true;
        }

        $worked = null;

        if ($window->sessionsCovered) {
            $worked = $this->workedSessions->userIdsForDate($userIds, $reportDay->toDateString());

            foreach ($report->staff as $row) {
                if (($row->onlineSeconds ?? 0) > 0 || ($row->activeSeconds ?? 0) > 0) {
                    $worked[$row->userId] = true;
                }
            }

            $worked = array_keys($worked);
        }

        $inboxSnapshot = null;

        try {
            $inboxSnapshot = $this->inboxPerformance->buildTelegramSnapshot($window->startsAt, $window->endsAt);
        } catch (Throwable $exception) {
            Log::warning('Agent performance Telegram: inbox snapshot unavailable.', [
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }

        return new AgentPerformanceGroupContext($leave, $calls, $unavailable, $worked, $inboxSnapshot);
    }

    /**
     * @param  list<string>  $requested
     * @return list<string>
     */
    private function selectedAudiences(string $audience): array
    {
        if ($audience === self::AUDIENCE_ALL) {
            return [self::AUDIENCE_GROUP, self::AUDIENCE_SUPERADMIN];
        }

        return [$audience];
    }

    /**
     * Team group posts require the matching period switch (daily, weekly,
     * monthly, or FY). Unknown periods never post to the group.
     *
     * @param  list<string>  $selected
     */
    private function sendsGroupLeaderboard(AgentPerformanceWindow $window, array $selected): bool
    {
        if (! in_array(self::AUDIENCE_GROUP, $selected, true)) {
            return false;
        }

        $periodSwitch = match ($window->period) {
            'daily' => 'agent_performance_telegram.group_daily_enabled',
            'weekly' => 'agent_performance_telegram.group_weekly_enabled',
            'monthly' => 'agent_performance_telegram.group_monthly_enabled',
            'fy' => 'agent_performance_telegram.group_fy_enabled',
            default => null,
        };

        if ($periodSwitch === null) {
            return false;
        }

        return (bool) config($periodSwitch, false);
    }

    /**
     * True when this run will post the period to the team group. A valid chat
     * id is required: a missing id must not drop the owner DM as well
     * (preflight still refuses the group send).
     *
     * @param  list<string>  $selected
     */
    private function groupReceivesThisPeriod(AgentPerformanceWindow $window, array $selected): bool
    {
        return $this->sendsGroupLeaderboard($window, $selected)
            && (bool) config('agent_performance_telegram.group_enabled', false)
            && $this->groupChatId() !== null;
    }

    /**
     * When the matching period group switch is on and the group will receive
     * that period, the owner DM is skipped. With period switches off (the
     * default for weekly, monthly, and FY), reports go to the owner DM only.
     *
     * @param  list<string>  $selected
     * @return list<string>
     */
    private function enabledAudiences(array $selected, AgentPerformanceWindow $window): array
    {
        $enabled = [];
        $groupSelected = $this->sendsGroupLeaderboard($window, $selected)
            && (bool) config('agent_performance_telegram.group_enabled', false);

        if ($groupSelected) {
            $enabled[] = self::AUDIENCE_GROUP;
        }

        if (in_array(self::AUDIENCE_SUPERADMIN, $selected, true)
            && (bool) config('agent_performance_telegram.superadmin_enabled', false)
            && ! ($groupSelected && $this->groupChatId() !== null)) {
            $enabled[] = self::AUDIENCE_SUPERADMIN;
        }

        return $enabled;
    }

    /**
     * @param  list<string>  $audiences
     * @return array{blocked: bool, reason: ?string, group_chat_id: ?string, superadmins: list<User>}
     */
    private function preflight(array $audiences): array
    {
        $groupChatId = null;
        $superadmins = [];

        if (in_array(self::AUDIENCE_GROUP, $audiences, true)) {
            $groupChatId = $this->groupChatId();

            if ($groupChatId === null) {
                return [
                    'blocked' => true,
                    'reason' => 'Group chat ID is missing or invalid. Nothing was sent.',
                    'group_chat_id' => null,
                    'superadmins' => [],
                ];
            }
        }

        if (in_array(self::AUDIENCE_SUPERADMIN, $audiences, true)) {
            $resolved = $this->recipients->eligibleSuperAdminTelegramRecipients()
                ->filter(fn (User $user): bool => $this->usableChatId($user->telegram_chat_id))
                ->values();

            if ($resolved->isEmpty()) {
                return [
                    'blocked' => true,
                    'reason' => 'No authorized Super Admin Telegram recipient. Nothing was sent.',
                    'group_chat_id' => null,
                    'superadmins' => [],
                ];
            }

            foreach ($resolved as $user) {
                if (! $user->hasRole(RolePermissionSeeder::ROLE_SUPERADMIN)) {
                    return [
                        'blocked' => true,
                        'reason' => 'Super Admin recipient resolution was unauthorized. Nothing was sent.',
                        'group_chat_id' => null,
                        'superadmins' => [],
                    ];
                }
            }

            $superadmins = $resolved->all();
        }

        return [
            'blocked' => false,
            'reason' => null,
            'group_chat_id' => $groupChatId,
            'superadmins' => $superadmins,
        ];
    }

    /**
     * @param  list<string>  $chunks
     * @param  null|callable(): bool  $beforeSend
     * @param  null|callable(): string  $chatIdResolver
     * @return 'sent'|'skipped'|'failed'
     */
    private function deliver(
        string $period,
        string $windowKey,
        string $audience,
        string $targetId,
        array $chunks,
        ?callable $beforeSend = null,
        ?callable $chatIdResolver = null,
        ?string $parseMode = null,
    ): string {
        $lock = Cache::lock($this->lockKey($period, $windowKey, $audience, $targetId), self::LOCK_SECONDS);

        if (! $lock->get()) {
            Log::warning('Agent performance Telegram: lock contention.', [
                'period' => $period,
                'window_key' => $windowKey,
                'audience' => $audience,
                'target_id' => $targetId,
            ]);

            return 'failed';
        }

        try {
            if ($this->hasReceipt($period, $windowKey, $audience, $targetId)) {
                return 'skipped';
            }

            if ($beforeSend !== null && $beforeSend() !== true) {
                Log::warning('Agent performance Telegram: target failed authorization before send.', [
                    'audience' => $audience,
                    'target_id' => $targetId,
                ]);

                return 'failed';
            }

            $chatId = $chatIdResolver !== null ? $chatIdResolver() : $targetId;

            if (! $this->usableChatId($chatId)) {
                return 'failed';
            }

            $lastMessageId = null;

            foreach ($chunks as $chunk) {
                $result = $this->telegram->sendMessage($chatId, $chunk, null, $parseMode);

                if (! $result->success || $result->skipped) {
                    $this->logSendFailure($result, $audience, $targetId);

                    return 'failed';
                }

                $lastMessageId = $result->messageId ?? $lastMessageId;
            }

            try {
                AgentPerformanceTelegramReceipt::query()->create([
                    'delivery_kind' => AgentPerformanceTelegramReceipt::KIND_AGENT_PERFORMANCE,
                    'period' => $period,
                    'window_key' => $windowKey,
                    'audience' => $audience,
                    'target_id' => $targetId,
                    'telegram_message_id' => $lastMessageId,
                    'delivered_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return 'skipped';
            }

            return 'sent';
        } finally {
            $lock->release();
        }
    }

    private function hasReceipt(string $period, string $windowKey, string $audience, string $targetId): bool
    {
        return AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_AGENT_PERFORMANCE)
            ->where('period', $period)
            ->where('window_key', $windowKey)
            ->where('audience', $audience)
            ->where('target_id', $targetId)
            ->exists();
    }

    private function groupChatId(): ?string
    {
        $chatId = config('agent_performance_telegram.group_chat_id');

        return $this->usableChatId($chatId) ? trim((string) $chatId) : null;
    }

    private function usableChatId(mixed $chatId): bool
    {
        if (is_int($chatId)) {
            $chatId = (string) $chatId;
        }

        if (! is_string($chatId)) {
            return false;
        }

        return preg_match('/^-?[1-9]\d{4,19}$/', trim($chatId)) === 1;
    }

    private function logSendFailure(TelegramSendResult $result, string $audience, string $targetId): void
    {
        Log::warning('Agent performance Telegram: send did not succeed. No receipt recorded.', [
            'audience' => $audience,
            'target_id' => $targetId,
            'skipped' => $result->skipped,
            'error' => $result->error,
        ]);
    }

    private function lockKey(string $period, string $windowKey, string $audience, string $targetId): string
    {
        return 'operations:agent-performance:'.$period.':'.$windowKey.':'.$audience.':'.$targetId;
    }

    private function count(string $outcome, int &$sent, int &$skipped, int &$failed): void
    {
        match ($outcome) {
            'sent' => $sent++,
            'skipped' => $skipped++,
            default => $failed++,
        };
    }
}
