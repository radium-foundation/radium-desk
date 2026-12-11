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
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function buildReport(string $range = 'today', string $channel = 'all'): array
    {
        [$start, $end] = $this->resolveRange($range);
        $agents = $this->activeSupportAgents();
        $agentRows = $agents
            ->map(fn (User $agent): array => $this->agentRow($agent, $start, $end, $channel))
            ->values()
            ->all();

        return [
            'range' => $range,
            'channel' => $channel,
            'period_start' => $start,
            'period_end' => $end,
            'kpis' => $this->teamKpis($agentRows, $channel, $start, $end),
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
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveRange(string $range): array
    {
        $tz = config('app.timezone');
        $now = now($tz);

        return match ($range) {
            'yesterday' => [
                $now->copy()->subDay()->startOfDay(),
                $now->copy()->subDay()->endOfDay(),
            ],
            '7d' => [
                $now->copy()->subDays(6)->startOfDay(),
                $now->copy()->endOfDay(),
            ],
            '30d' => [
                $now->copy()->subDays(29)->startOfDay(),
                $now->copy()->endOfDay(),
            ],
            default => [
                $now->copy()->startOfDay(),
                $now->copy()->endOfDay(),
            ],
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function agentRow(User $agent, Carbon $start, Carbon $end, string $channel): array
    {
        $wa = $channel === 'email' ? $this->emptyChannelMetrics() : $this->whatsappAgentMetrics($agent, $start, $end);
        $email = $channel === 'whatsapp' ? $this->emptyChannelMetrics() : $this->emailAgentMetrics($agent, $start, $end);

        $replied = $wa['replied_threads'] + $email['replied_threads'];
        $messagesSent = $wa['messages_sent'] + $email['messages_sent'];
        $archived = $wa['archived'] + $email['archived'];
        $cleared = $replied + $archived;
        $archivedPct = $cleared > 0 ? round(($archived / $cleared) * 100, 1) : 0.0;

        $frtMinutes = array_merge($wa['frt_minutes'], $email['frt_minutes']);
        $slaEpisodes = $wa['sla_episodes'] + $email['sla_episodes'];
        $slaMet = $wa['sla_met'] + $email['sla_met'];

        $live = $this->liveOpenAndRedDots($agent, $channel);

        return [
            'agent_id' => $agent->id,
            'agent_name' => $agent->name,
            'replied' => $replied,
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'archived_pct' => $archivedPct,
            'cleared' => $cleared,
            'archive_abuse' => $archivedPct > 25 && $cleared >= 5,
            'median_frt_minutes' => $this->median($frtMinutes),
            'median_frt_label' => $this->formatMinutes($this->median($frtMinutes)),
            'sla_met_pct' => $slaEpisodes > 0 ? round(($slaMet / $slaEpisodes) * 100, 1) : null,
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
     * @return array{replied_threads: int, messages_sent: int, archived: int, frt_minutes: list<int>, sla_episodes: int, sla_met: int}
     */
    private function whatsappAgentMetrics(User $agent, Carbon $start, Carbon $end): array
    {
        $outbound = WhatsAppCloudMessage::query()
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('sent_by_user_id', $agent->id)
            ->whereBetween('created_at', [$start, $end])
            ->get(['wa_id', 'created_at']);

        $repliedWaIds = $outbound->pluck('wa_id')->unique();
        $messagesSent = $outbound->count();

        $archivedRows = WhatsAppCloudContact::query()
            ->where('needs_reply_dismissed_by_user_id', $agent->id)
            ->whereBetween('needs_reply_dismissed_at', [$start, $end])
            ->get(['wa_id', 'needs_reply_dismissed_at']);

        $archived = $archivedRows->count();

        $frtMinutes = [];
        $slaEpisodes = 0;
        $slaMet = 0;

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
        }

        foreach ($archivedRows as $row) {
            if ($repliedWaIds->contains($row->wa_id)) {
                continue;
            }
            $clearedAt = $row->needs_reply_dismissed_at;
            if ($clearedAt === null) {
                continue;
            }
            $episode = $this->whatsappEpisodeStart((string) $row->wa_id, $clearedAt);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $clearedAt);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::WHATSAPP_SLA_MINUTES) {
                $slaMet++;
            }
        }

        return [
            'replied_threads' => $repliedWaIds->count(),
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'frt_minutes' => $frtMinutes,
            'sla_episodes' => $slaEpisodes,
            'sla_met' => $slaMet,
        ];
    }

    /**
     * @return array{replied_threads: int, messages_sent: int, archived: int, frt_minutes: list<int>, sla_episodes: int, sla_met: int}
     */
    private function emailAgentMetrics(User $agent, Carbon $start, Carbon $end): array
    {
        $outbound = OutgoingEmailMessage::query()
            ->where('sent_by_user_id', $agent->id)
            ->whereNotNull('sent_at')
            ->whereBetween('sent_at', [$start, $end])
            ->get(['thread_id', 'sent_at']);

        $repliedThreads = $outbound->pluck('thread_id')->filter()->unique();
        $messagesSent = $outbound->count();

        $archivedRows = EmailInboxThreadState::query()
            ->where('needs_reply_dismissed_by_user_id', $agent->id)
            ->whereBetween('needs_reply_dismissed_at', [$start, $end])
            ->get(['thread_id', 'needs_reply_dismissed_at']);

        $archived = $archivedRows->count();

        $frtMinutes = [];
        $slaEpisodes = 0;
        $slaMet = 0;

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
        }

        foreach ($archivedRows as $row) {
            if ($repliedThreads->contains($row->thread_id)) {
                continue;
            }
            $clearedAt = $row->needs_reply_dismissed_at;
            if ($clearedAt === null) {
                continue;
            }
            $episode = $this->emailEpisodeStart((string) $row->thread_id, $clearedAt);
            if ($episode === null) {
                continue;
            }
            $minutes = $this->workingMinutesForAgent($agent, $episode, $clearedAt);
            $frtMinutes[] = $minutes;
            $slaEpisodes++;
            if ($minutes <= self::EMAIL_SLA_MINUTES) {
                $slaMet++;
            }
        }

        return [
            'replied_threads' => $repliedThreads->count(),
            'messages_sent' => $messagesSent,
            'archived' => $archived,
            'frt_minutes' => $frtMinutes,
            'sla_episodes' => $slaEpisodes,
            'sla_met' => $slaMet,
        ];
    }

    /**
     * @return array{replied_threads: int, messages_sent: int, archived: int, frt_minutes: list<int>, sla_episodes: int, sla_met: int}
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
        ];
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
            ->where('direction', 'inbound')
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

        return $this->slaCalculator->elapsedBusinessMinutes($from, $to, $agent, $schedule);
    }

    private function defaultSchedule(): TeamMemberWorkSchedule
    {
        return $this->slaCalculator->defaultSchedule();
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
    private function teamKpis(array $agentRows, string $channel, Carbon $start, Carbon $end): array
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
                $wa = $this->whatsappAgentMetrics($agent, $start, $end);
                $waFrt = array_merge($waFrt, $wa['frt_minutes']);
                $slaEpisodes += $wa['sla_episodes'];
                $slaMet += $wa['sla_met'];
            }
            if ($channel !== 'whatsapp') {
                $em = $this->emailAgentMetrics($agent, $start, $end);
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