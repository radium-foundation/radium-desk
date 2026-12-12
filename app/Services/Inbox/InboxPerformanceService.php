<?php

namespace App\Services\Inbox;

use App\Models\EmailInboxThreadState;
use App\Models\IncomingEmailMessage;
use App\Models\OutgoingEmailMessage;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindow;
use App\Services\Operations\AgentPerformance\AgentPerformanceWindowResolver;
use App\Services\Operations\AgentPerformance\StaffDisplayNames;
use App\Services\Operations\BusinessHoursSlaCalculator;
use App\Services\Operations\WorkCalendarService;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InboxPerformanceService
{
    public const WHATSAPP_SLA_MINUTES = 10;

    public const EMAIL_SLA_MINUTES = 30;

    public function __construct(
        private readonly BusinessHoursSlaCalculator $slaCalculator,
        private readonly WorkCalendarService $workCalendarService,
        private readonly WhatsAppCloudInboxService $whatsAppInboxService,
        private readonly EmailInboxService $emailInboxService,
        private readonly InboxAcknowledgmentDetector $ackDetector,
        private readonly AgentPerformanceWindowResolver $agentPerformanceWindows,
        private readonly StaffDisplayNames $staffDisplayNames = new StaffDisplayNames,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function buildReport(string $range = 'today', string $channel = 'all'): array
    {
        [$start, $end, $windowLabel, $halfOpen] = $this->resolveRange($range);
        $report = $this->buildReportForPeriod($start, $end, $channel, $windowLabel, $halfOpen);
        $report['range'] = $range;

        return $report;
    }

    public function buildTelegramSnapshot(Carbon $startsAt, Carbon $endsAt): InboxPerformanceTelegramSnapshot
    {
        $report = $this->buildReportForPeriod($startsAt, $endsAt, 'all', '', true);
        $kpis = $report['kpis'];
        $headline = sprintf(
            '💬 Inbox: WA %s · Mail %s · SLA %s · Cleared %d',
            $kpis['team_median_frt_whatsapp'] ?? '—',
            $kpis['team_median_frt_email'] ?? '—',
            isset($kpis['team_sla_met_pct']) ? number_format((float) $kpis['team_sla_met_pct'], 0).'%' : '—',
            (int) ($kpis['total_cleared'] ?? 0),
        );

        $people = array_map(
            static fn (array $row): array => ['id' => (int) $row['agent_id'], 'name' => (string) $row['agent_name']],
            $report['agents'],
        );
        $labels = $this->staffDisplayNames->labels($people);

        $agentLines = [];
        foreach ($report['agents'] as $row) {
            $activity = (int) ($row['replied'] ?? 0) + (int) ($row['archived'] ?? 0) + (int) ($row['messages_sent'] ?? 0);
            if ($activity <= 0) {
                continue;
            }

            $segments = [];
            $waReplied = (int) ($row['whatsapp']['replied'] ?? 0);
            if ($waReplied > 0) {
                $segments[] = sprintf(
                    'WA %d (%s)',
                    $waReplied,
                    $row['whatsapp']['median_frt_label'] ?? '—',
                );
            }
            $mailReplied = (int) ($row['email']['replied'] ?? 0);
            if ($mailReplied > 0) {
                $segments[] = sprintf(
                    'Mail %d (%s)',
                    $mailReplied,
                    $row['email']['median_frt_label'] ?? '—',
                );
            }

            $line = '• '.$labels[(int) $row['agent_id']].': '.($segments === [] ? '—' : implode(' · ', $segments));

            if (isset($row['sla_met_pct'])) {
                $line .= ' · SLA '.number_format((float) $row['sla_met_pct'], 0).'%';
            }

            if ((int) ($row['off_hours_count'] ?? 0) > 0) {
                $line .= ' · 🌙 '.(int) $row['off_hours_count'];
            }

            if ((int) ($row['reopened_count'] ?? 0) > 0) {
                $line .= ' · ↩ '.(int) $row['reopened_count'].' ('.($row['median_reopen_label'] ?? '—').')';
            }

            if ((int) ($row['live_red_dots'] ?? 0) > 0) {
                $line .= ' · 🔴 '.(int) $row['live_red_dots'];
            }

            $agentLines[] = $line;
        }

        $assignedRed = (int) ($kpis['live_red_dots'] ?? 0);
        $unassignedRed = (int) ($kpis['live_unassigned_red'] ?? 0);
        $pendingLine = ($assignedRed > 0 || $unassignedRed > 0)
            ? sprintf('⚠️ Pending: %d red · UA %d', $assignedRed, $unassignedRed)
            : null;

        return new InboxPerformanceTelegramSnapshot($headline, $agentLines, $pendingLine);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildReportForPeriod(
        Carbon $start,
        Carbon $end,
        string $channel,
        string $windowLabel,
        bool $halfOpen,
    ): array {
        $agents = $this->activeSupportAgents();
        $agentRows = $agents
            ->map(fn (User $agent): array => $this->agentRow($agent, $start, $end, $channel, $halfOpen))
            ->values()
            ->all();

        return [
            'window_label' => $windowLabel,
            'channel' => $channel,
            'period_start' => $start,
            'period_end' => $end,
            'period_half_open' => $halfOpen,
            'kpis' => $this->teamKpis($agentRows, $channel, $start, $end, $halfOpen),
            'agents' => $agentRows,
        ];
    }

    /**
     * @return Collection<int, User>
     */
    private function activeSupportAgents(): Collection
    {
        return User::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user): bool => $this->whatsAppInboxService->isInboxSupportOwner($user))
            ->values();
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: string, 3: bool}
     */
    private function resolveRange(string $range): array
    {
        $tz = AgentPerformanceWindow::TIMEZONE;
        $now = now($tz);

        if ($range === 'today') {
            $startsAt = $this->mostRecentBusinessDayStart($now);

            return [
                $startsAt,
                $now->copy(),
                $this->formatWindowLabel($startsAt, $now),
                false,
            ];
        }

        if ($range === 'yesterday') {
            $todayStart = $this->mostRecentBusinessDayStart($now);
            $startsAt = $todayStart->copy()->subDay();

            return [
                $startsAt,
                $todayStart->copy(),
                $this->formatWindowLabel($startsAt, $todayStart),
                true,
            ];
        }

        return match ($range) {
            '7d' => [
                $now->copy()->subDays(6)->startOfDay(),
                $now->copy()->endOfDay(),
                $this->formatWindowLabel(
                    $now->copy()->subDays(6)->startOfDay(),
                    $now->copy()->endOfDay(),
                ),
                false,
            ],
            '30d' => [
                $now->copy()->subDays(29)->startOfDay(),
                $now->copy()->endOfDay(),
                $this->formatWindowLabel(
                    $now->copy()->subDays(29)->startOfDay(),
                    $now->copy()->endOfDay(),
                ),
                false,
            ],
            default => [
                $now->copy()->startOfDay(),
                $now->copy()->endOfDay(),
                $this->formatWindowLabel($now->copy()->startOfDay(), $now->copy()->endOfDay()),
                false,
            ],
        };
    }

    private function mostRecentBusinessDayStart(Carbon $now): Carbon
    {
        $candidate = $now->copy()->startOfDay()->setTime(18, 30, 0);

        if ($now->lt($candidate)) {
            return $candidate->subDay();
        }

        return $candidate;
    }

    private function formatWindowLabel(Carbon $start, Carbon $end): string
    {
        $tz = AgentPerformanceWindow::TIMEZONE;
        $from = $start->copy()->timezone($tz);
        $to = $end->copy()->timezone($tz);

        return sprintf(
            '%s → %s IST',
            $from->format('j M H:i'),
            $to->format('j M H:i'),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function agentRow(User $agent, Carbon $start, Carbon $end, string $channel, bool $halfOpen): array
    {
        $wa = $channel === 'email' ? $this->emptyChannelMetrics() : $this->whatsappAgentMetrics($agent, $start, $end, $halfOpen);
        $email = $channel === 'whatsapp' ? $this->emptyChannelMetrics() : $this->emailAgentMetrics($agent, $start, $end, $halfOpen);

        $replied = $wa['replied_threads'] + $email['replied_threads'];
        $messagesSent = $wa['messages_sent'] + $email['messages_sent'];
        $archived = $wa['archived'] + $email['archived'];
        $cleared = $replied + $archived;
        $archivedPct = $cleared > 0 ? round(($archived / $cleared) * 100, 1) : 0.0;

        $frtMinutes = array_merge($wa['frt_minutes'], $email['frt_minutes']);
        $slaEpisodes = $wa['sla_episodes'] + $email['sla_episodes'];
        $slaMet = $wa['sla_met'] + $email['sla_met'];
        $reopenedCount = $wa['reopened_count'] + $email['reopened_count'];
        $reopenMinutes = array_merge($wa['reopen_minutes'], $email['reopen_minutes']);
        $offHoursCount = $wa['off_hours_count'] + $email['off_hours_count'];

        $live = $this->liveOpenAndRedDots($agent, $channel);

        $waMedian = $this->median($wa['frt_minutes']);
        $emailMedian = $this->median($email['frt_minutes']);
        $medianReopen = $this->median($reopenMinutes);

        return [
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'replied' => $replied,
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'archived_pct' => $archivedPct,
            'reopened_count' => $reopenedCount,
            'median_reopen_minutes' => $medianReopen,
            'median_reopen_label' => $this->formatMinutes($medianReopen),
            'reopen_alert' => $reopenedCount > 0 && $medianReopen !== null && $medianReopen < 120,
            'cleared' => $cleared,
            'archive_abuse' => $archivedPct > 25 && $cleared >= 5,
            'off_hours_count' => $offHoursCount,
            'median_frt_minutes' => $this->median($frtMinutes),
            'median_frt_label' => $this->formatMinutes($this->median($frtMinutes)),
            'sla_met_pct' => $slaEpisodes > 0 ? round(($slaMet / $slaEpisodes) * 100, 1) : null,
            'whatsapp' => [
                'replied' => $wa['replied_threads'],
                'median_frt_minutes' => $waMedian,
                'median_frt_label' => $this->formatMinutes($waMedian),
            ],
            'email' => [
                'replied' => $email['replied_threads'],
                'median_frt_minutes' => $emailMedian,
                'median_frt_label' => $this->formatMinutes($emailMedian),
            ],
            'live_open' => $live['open'],
            'live_red_dots' => $live['red'],
            'live_unassigned_red' => $live['unassigned_red'],
            'whatsapp_inbox_url' => route('whatsapp-cloud.inbox', [
                'needs_reply' => 1,
                'owner' => (string) $agent->id,
            ]),
            'email_inbox_url' => route('email-inbox.index', [
                'needs_reply' => 1,
                'owner' => (string) $agent->id,
            ]),
        ];
    }

    /**
     * @return array{
     *     replied_threads: int,
     *     messages_sent: int,
     *     archived: int,
     *     frt_minutes: list<int>,
     *     sla_episodes: int,
     *     sla_met: int,
     *     reopened_count: int,
     *     reopen_minutes: list<int>,
     *     off_hours_count: int
     * }
     */
    private function whatsappAgentMetrics(User $agent, Carbon $start, Carbon $end, bool $halfOpen): array
    {
        $outboundQuery = WhatsAppCloudMessage::query()
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('sent_by_user_id', $agent->id);
        $this->applyPeriod($outboundQuery, 'created_at', $start, $end, $halfOpen);
        $outbound = $outboundQuery->get(['wa_id', 'created_at']);

        $repliedWaIds = $outbound->pluck('wa_id')->unique();
        $messagesSent = $outbound->count();

        $archivedQuery = WhatsAppCloudContact::query()
            ->where('needs_reply_dismissed_by_user_id', $agent->id);
        $this->applyPeriod($archivedQuery, 'needs_reply_dismissed_at', $start, $end, $halfOpen);
        $archivedRows = $archivedQuery->get(['wa_id', 'needs_reply_dismissed_at']);

        $archived = $archivedRows->count();

        $frtMinutes = [];
        $slaEpisodes = 0;
        $slaMet = 0;
        $reopenedCount = 0;
        $reopenMinutes = [];
        $offHoursTouches = [];

        foreach ($outbound as $reply) {
            $episode = $this->whatsappEpisodeStart((string) $reply->wa_id, $reply->created_at);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $reply->created_at);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::WHATSAPP_SLA_MINUTES) {
                $slaMet++;
            }
            if ($this->isOffHoursHandling($agent, $reply->created_at)) {
                $offHoursTouches[(string) $reply->wa_id] = true;
            }
        }

        foreach ($archivedRows as $row) {
            if ($repliedWaIds->contains($row->wa_id)) {
                continue;
            }
            $clearedAt = $row->needs_reply_dismissed_at;
            if ($clearedAt === null) {
                continue;
            }
            $reopenedAt = $this->whatsappArchiveReopenAt((string) $row->wa_id, $clearedAt);
            if ($reopenedAt !== null) {
                $reopenedCount++;
                $reopenMinutes[] = max(0, (int) $clearedAt->diffInMinutes($reopenedAt));
            }
            $episode = $this->whatsappEpisodeStart((string) $row->wa_id, $clearedAt);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $clearedAt);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::WHATSAPP_SLA_MINUTES && $reopenedAt === null) {
                $slaMet++;
            }
            if ($this->isOffHoursHandling($agent, $clearedAt)) {
                $offHoursTouches[(string) $row->wa_id] = true;
            }
        }

        return [
            'replied_threads' => $repliedWaIds->count(),
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'frt_minutes' => $frtMinutes,
            'sla_episodes' => $slaEpisodes,
            'sla_met' => $slaMet,
            'reopened_count' => $reopenedCount,
            'reopen_minutes' => $reopenMinutes,
            'off_hours_count' => count($offHoursTouches),
        ];
    }

    /**
     * @return array{
     *     replied_threads: int,
     *     messages_sent: int,
     *     archived: int,
     *     frt_minutes: list<int>,
     *     sla_episodes: int,
     *     sla_met: int,
     *     reopened_count: int,
     *     reopen_minutes: list<int>,
     *     off_hours_count: int
     * }
     */
    private function emailAgentMetrics(User $agent, Carbon $start, Carbon $end, bool $halfOpen): array
    {
        $outboundQuery = OutgoingEmailMessage::query()
            ->where('sent_by_user_id', $agent->id)
            ->whereNotNull('sent_at');
        $this->applyPeriod($outboundQuery, 'sent_at', $start, $end, $halfOpen);
        $outbound = $outboundQuery->get(['thread_id', 'sent_at']);

        $repliedThreads = $outbound->pluck('thread_id')->filter()->unique();
        $messagesSent = $outbound->count();

        $archivedQuery = EmailInboxThreadState::query()
            ->where('needs_reply_dismissed_by_user_id', $agent->id);
        $this->applyPeriod($archivedQuery, 'needs_reply_dismissed_at', $start, $end, $halfOpen);
        $archivedRows = $archivedQuery->get(['thread_id', 'needs_reply_dismissed_at']);

        $archived = $archivedRows->count();

        $frtMinutes = [];
        $slaEpisodes = 0;
        $slaMet = 0;
        $reopenedCount = 0;
        $reopenMinutes = [];
        $offHoursTouches = [];

        foreach ($outbound as $reply) {
            $threadId = (string) $reply->thread_id;
            if ($threadId === '') {
                continue;
            }
            $episode = $this->emailEpisodeStart($threadId, $reply->sent_at);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $reply->sent_at);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::EMAIL_SLA_MINUTES) {
                $slaMet++;
            }
            if ($this->isOffHoursHandling($agent, $reply->sent_at)) {
                $offHoursTouches[$threadId] = true;
            }
        }

        foreach ($archivedRows as $row) {
            if ($repliedThreads->contains($row->thread_id)) {
                continue;
            }
            $clearedAt = $row->needs_reply_dismissed_at;
            if ($clearedAt === null) {
                continue;
            }
            $threadId = (string) $row->thread_id;
            $reopenedAt = $this->emailArchiveReopenAt($threadId, $clearedAt);
            if ($reopenedAt !== null) {
                $reopenedCount++;
                $reopenMinutes[] = max(0, (int) $clearedAt->diffInMinutes($reopenedAt));
            }
            $episode = $this->emailEpisodeStart($threadId, $clearedAt);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $clearedAt);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::EMAIL_SLA_MINUTES && $reopenedAt === null) {
                $slaMet++;
            }
            if ($this->isOffHoursHandling($agent, $clearedAt)) {
                $offHoursTouches[$threadId] = true;
            }
        }

        return [
            'replied_threads' => $repliedThreads->count(),
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'frt_minutes' => $frtMinutes,
            'sla_episodes' => $slaEpisodes,
            'sla_met' => $slaMet,
            'reopened_count' => $reopenedCount,
            'reopen_minutes' => $reopenMinutes,
            'off_hours_count' => count($offHoursTouches),
        ];
    }

    /**
     * @return array{
     *     replied_threads: int,
     *     messages_sent: int,
     *     archived: int,
     *     frt_minutes: list<int>,
     *     sla_episodes: int,
     *     sla_met: int,
     *     reopened_count: int,
     *     reopen_minutes: list<int>,
     *     off_hours_count: int
     * }
     */
    private function emptyChannelMetrics(): array
    {
        return [
            'replied_threads' => 0,
            'messages_sent' => 0,
            'archived' => 0,
            'frt_minutes' => [],
            'sla_episodes' => 0,
            'sla_met' => 0,
            'reopened_count' => 0,
            'reopen_minutes' => [],
            'off_hours_count' => 0,
        ];
    }

    private function whatsappArchiveReopenAt(string $waId, Carbon $dismissedAt): ?Carbon
    {
        $deadline = $dismissedAt->copy()->addHours(24);
        $inbounds = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->actionableInbound()
            ->where('created_at', '>', $dismissedAt)
            ->where('created_at', '<=', $deadline)
            ->orderBy('created_at')
            ->get(['body', 'created_at', 'direction', 'wa_id', 'message_type']);

        foreach ($inbounds as $message) {
            if ($message->isNonActionableInbound()) {
                continue;
            }

            if ($this->ackDetector->isWhatsAppClosingAck($message)) {
                continue;
            }

            return $message->created_at;
        }

        return null;
    }

    private function emailArchiveReopenAt(string $threadId, Carbon $dismissedAt): ?Carbon
    {
        $deadline = $dismissedAt->copy()->addHours(24);
        $inbounds = IncomingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->where('received_at', '>', $dismissedAt)
            ->where('received_at', '<=', $deadline)
            ->orderBy('received_at')
            ->get(['preview', 'received_at', 'thread_id']);

        foreach ($inbounds as $message) {
            $body = (string) ($message->preview ?? '');
            if ($this->ackDetector->isClosingAckBody($body)) {
                continue;
            }

            return $message->received_at !== null ? Carbon::parse($message->received_at) : null;
        }

        return null;
    }

    private function whatsappEpisodeStart(string $waId, Carbon $clearedAt): ?Carbon
    {
        $lastOutboundBefore = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('created_at', '<', $clearedAt)
            ->max('created_at');

        $inboundQuery = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->actionableInbound()
            ->where('created_at', '<=', $clearedAt);

        if ($lastOutboundBefore !== null) {
            $inboundQuery->where('created_at', '>', $lastOutboundBefore);
        }

        $startedAt = $inboundQuery->min('created_at');

        return $startedAt !== null ? Carbon::parse($startedAt) : null;
    }

    private function emailEpisodeStart(string $threadId, Carbon $clearedAt): ?Carbon
    {
        $lastOutboundBefore = OutgoingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->whereNotNull('sent_at')
            ->where('sent_at', '<', $clearedAt)
            ->max('sent_at');

        $inboundQuery = IncomingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->where('received_at', '<=', $clearedAt);

        if ($lastOutboundBefore !== null) {
            $inboundQuery->where('received_at', '>', $lastOutboundBefore);
        }

        $startedAt = $inboundQuery->min('received_at');

        return $startedAt !== null ? Carbon::parse($startedAt) : null;
    }

    private function workingMinutesForAgent(User $agent, Carbon $from, Carbon $to): int
    {
        $schedule = $this->workCalendarService->scheduleFor($agent) ?? $this->defaultSchedule();

        if ($this->isFullyOffHoursEpisode($agent, $schedule, $from, $to)) {
            return 0;
        }

        return $this->slaCalculator->elapsedBusinessMinutes($from, $to, $agent, $schedule);
    }

    private function isFullyOffHoursEpisode(User $agent, TeamMemberWorkSchedule $schedule, Carbon $from, Carbon $to): bool
    {
        return ! $this->isAgentWorkingInstant($agent, $schedule, $from)
            && ! $this->isAgentWorkingInstant($agent, $schedule, $to);
    }

    private function isOffHoursHandling(User $agent, Carbon $at): bool
    {
        $schedule = $this->workCalendarService->scheduleFor($agent, $at) ?? $this->defaultSchedule();

        return ! $this->isAgentWorkingInstant($agent, $schedule, $at);
    }

    private function isAgentWorkingInstant(User $agent, TeamMemberWorkSchedule $schedule, Carbon $at): bool
    {
        if ($this->workCalendarService->isCompanyHoliday($at)) {
            return false;
        }

        if ($this->workCalendarService->hasApprovedLeave($agent, $at)) {
            return false;
        }

        if (! $this->workCalendarService->isWorkingDay($schedule, $at)) {
            return false;
        }

        return $this->workCalendarService->isWithinWorkingHours($schedule, $at);
    }

    private function defaultSchedule(): TeamMemberWorkSchedule
    {
        return $this->slaCalculator->defaultSchedule();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder<\Illuminate\Database\Eloquent\Model>  $query
     */
    private function applyPeriod($query, string $column, Carbon $start, Carbon $end, bool $halfOpen): void
    {
        $query->where($column, '>=', $start);

        if ($halfOpen) {
            $query->where($column, '<', $end);
        } else {
            $query->where($column, '<=', $end);
        }
    }

    /**
     * @param  list<int>  $values
     */
    private function median(array $values): ?int
    {
        if ($values === []) {
            return null;
        }

        sort($values);
        $mid = (int) floor((count($values) - 1) / 2);

        if (count($values) % 2 === 1) {
            return (int) $values[$mid];
        }

        return (int) round(($values[$mid] + $values[$mid + 1]) / 2);
    }

    private function formatMinutes(?int $minutes): string
    {
        if ($minutes === null) {
            return '—';
        }

        if ($minutes < 60) {
            return $minutes.'m';
        }

        $hours = intdiv($minutes, 60);
        $remainder = $minutes % 60;

        return $remainder > 0 ? sprintf('%dh %dm', $hours, $remainder) : sprintf('%dh', $hours);
    }

    /**
     * @param  list<array<string, mixed>>  $agentRows
     * @return array<string, mixed>
     */
    private function teamKpis(array $agentRows, string $channel, Carbon $start, Carbon $end, bool $halfOpen): array
    {
        $waFrt = [];
        $emailFrt = [];
        $slaEpisodes = 0;
        $slaMet = 0;
        $cleared = 0;
        $liveRed = 0;
        $liveOpen = 0;
        $liveUaRed = 0;

        foreach ($agentRows as $row) {
            $cleared += (int) ($row['replied'] ?? 0) + (int) ($row['archived'] ?? 0);
            $liveRed += (int) ($row['live_red_dots'] ?? 0);
            $liveOpen += (int) ($row['live_open'] ?? 0);
        }

        if ($channel !== 'email') {
            $waLive = $this->liveCountsForOwnerFilter('unassigned');
            $liveUaRed = $waLive['red'];
        }

        $agents = $this->activeSupportAgents();
        foreach ($agents as $agent) {
            if ($channel !== 'email') {
                $wa = $this->whatsappAgentMetrics($agent, $start, $end, $halfOpen);
                $waFrt = array_merge($waFrt, $wa['frt_minutes']);
                $slaEpisodes += $wa['sla_episodes'];
                $slaMet += $wa['sla_met'];
            }
            if ($channel !== 'whatsapp') {
                $em = $this->emailAgentMetrics($agent, $start, $end, $halfOpen);
                $emailFrt = array_merge($emailFrt, $em['frt_minutes']);
                $slaEpisodes += $em['sla_episodes'];
                $slaMet += $em['sla_met'];
            }
        }

        return [
            'team_median_frt_whatsapp' => $this->formatMinutes($this->median($waFrt)),
            'team_median_frt_email' => $this->formatMinutes($this->median($emailFrt)),
            'team_sla_met_pct' => $slaEpisodes > 0 ? round(($slaMet / $slaEpisodes) * 100, 1) : null,
            'total_cleared' => $cleared,
            'live_red_dots' => $liveRed,
            'live_open' => $liveOpen,
            'live_unassigned_red' => $liveUaRed,
        ];
    }

    /**
     * @return array{open: int, red: int, unassigned_red: int}
     */
    private function liveOpenAndRedDots(User $agent, string $channel): array
    {
        $open = 0;
        $red = 0;

        if ($channel !== 'email') {
            $wa = $this->liveCountsForOwnerFilter((string) $agent->id);
            $open += $wa['open'];
            $red += $wa['red'];
        }

        if ($channel !== 'whatsapp') {
            $email = $this->liveEmailCountsForOwner((string) $agent->id);
            $open += $email['open'];
            $red += $email['red'];
        }

        return [
            'open' => $open,
            'red' => $red,
            'unassigned_red' => 0,
        ];
    }

    /**
     * @return array{open: int, red: int}
     */
    private function liveCountsForOwnerFilter(string $ownerFilter): array
    {
        if (! config('whatsapp_cloud.enabled')) {
            return ['open' => 0, 'red' => 0];
        }

        $payload = $this->whatsAppInboxService->threads(
            needsReplyOnly: true,
            ownerFilter: $ownerFilter,
            limit: 100,
        );

        $open = 0;
        $red = 0;
        foreach ($payload['threads'] as $thread) {
            if (empty($thread['needs_reply'])) {
                continue;
            }
            $open++;
            if (($thread['sla_dot_class'] ?? null) === 'wa-inbox-dot--delayed') {
                $red++;
            }
        }

        return ['open' => $open, 'red' => $red];
    }

    /**
     * @return array{open: int, red: int}
     */
    private function liveEmailCountsForOwner(string $ownerFilter): array
    {
        if (! $this->emailInboxService->inboxActive()) {
            return ['open' => 0, 'red' => 0];
        }

        $payload = $this->emailInboxService->threads(
            needsReplyOnly: true,
            ownerFilter: $ownerFilter,
            limit: 100,
        );

        $open = 0;
        $red = 0;
        foreach ($payload['threads'] as $thread) {
            if (empty($thread['needs_reply'])) {
                continue;
            }
            $open++;
            if (($thread['sla_dot_class'] ?? null) === 'wa-inbox-dot--delayed') {
                $red++;
            }
        }

        return ['open' => $open, 'red' => $red];
    }
}