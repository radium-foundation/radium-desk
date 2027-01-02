<?php

namespace App\Services\Watchdog;

use App\Enums\IncomingEmailDisposition;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\IncomingEmailMessage;
use App\Models\OutgoingEmailMessage;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\WhatsAppInboundNeedsReplyNoiseFilter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final class ReplyPendencyWatchdogService
{
    /** @var array<string, mixed> */
    private array $memory = [];

    public function __construct(
        private readonly BusinessWatchdogNotifier $notifier,
        private readonly WhatsAppInboundNeedsReplyNoiseFilter $whatsAppNoiseFilter,
    ) {}

    /**
     * @return array{count: int, oldest_minutes: int}
     */
    public function whatsAppPendencyMetrics(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(WatchdogBusinessHours::timezone());
        $sla = max(1, (int) config('watchdog.wa_pending_sla_minutes', 30));

        return $this->whatsAppPending($now, $sla);
    }

    /**
     * @return array{count: int, oldest_minutes: int}
     */
    public function emailPendencyMetrics(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(WatchdogBusinessHours::timezone());
        $sla = max(1, (int) config('watchdog.email_pending_sla_minutes', 60));

        return $this->emailPending($now, $sla);
    }

    public function formatKpiOldestLabel(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0m';
        }

        if ($minutes < 60) {
            return $minutes.'m';
        }

        $hours = intdiv($minutes, 60);
        $remain = $minutes % 60;

        return $remain === 0 ? $hours.'h' : $hours.'h '.$remain.'m';
    }

    public function kpiDelayLevelForWhatsApp(int $needsAttention, int $oldestMinutes): ?string
    {
        return $this->kpiDelayLevel(
            $needsAttention,
            $oldestMinutes,
            max(1, (int) config('watchdog.wa_pending_sla_minutes', 30)),
            60,
            120,
            max(1, (int) config('watchdog.wa_pending_red_floor', 25)),
        );
    }

    public function kpiDelayLevelForEmail(int $needsAttention, int $oldestMinutes): ?string
    {
        return $this->kpiDelayLevel(
            $needsAttention,
            $oldestMinutes,
            max(1, (int) config('watchdog.email_pending_sla_minutes', 60)),
            240,
            720,
            max(1, (int) config('watchdog.email_pending_red_floor', 25)),
        );
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    public function attachWhatsAppDashboardDelay(array $widget): array
    {
        $needsAttention = (int) ($widget['needs_attention'] ?? 0);
        $metrics = $this->whatsAppPendencyMetrics();
        $oldestMinutes = (int) ($metrics['oldest_minutes'] ?? 0);
        $widget['oldest_minutes'] = $oldestMinutes;
        $widget['oldest_label'] = $this->formatKpiOldestLabel($oldestMinutes);
        $widget['delay_level'] = $this->kpiDelayLevelForWhatsApp($needsAttention, $oldestMinutes);

        return $widget;
    }

    /**
     * @param  array<string, mixed>  $widget
     * @return array<string, mixed>
     */
    public function attachEmailDashboardDelay(array $widget): array
    {
        $needsAttention = (int) ($widget['needs_attention'] ?? 0);
        $metrics = $this->emailPendencyMetrics();
        $oldestMinutes = (int) ($metrics['oldest_minutes'] ?? 0);
        $widget['oldest_minutes'] = $oldestMinutes;
        $widget['oldest_label'] = $this->formatKpiOldestLabel($oldestMinutes);
        $widget['delay_level'] = $this->kpiDelayLevelForEmail($needsAttention, $oldestMinutes);

        return $widget;
    }

    private function kpiDelayLevel(
        int $needsAttention,
        int $oldestMinutes,
        int $slaMinutes,
        int $orangeMinutes,
        int $redMinutes,
        int $redFloor,
    ): ?string {
        if ($needsAttention === 0 || $oldestMinutes < $slaMinutes) {
            return null;
        }

        if ($needsAttention >= $redFloor || $oldestMinutes >= $redMinutes) {
            return 'red';
        }

        if ($oldestMinutes >= $orangeMinutes) {
            return 'orange';
        }

        return 'yellow';
    }

    /**
     * @return array{status: string, messages: list<string>, sent: int, channels: list<array<string, mixed>>}
     */
    public function run(bool $dryRun, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(WatchdogBusinessHours::timezone());
        $enabled = (bool) config('watchdog.enabled', false);

        if (! $enabled && ! $dryRun) {
            return ['status' => 'skipped', 'messages' => [], 'sent' => 0, 'channels' => []];
        }

        $endHm = (string) config('watchdog.pendency_business_hours_end', '19:30');
        if (! WatchdogBusinessHours::isOpen($now, $endHm)) {
            return ['status' => $dryRun ? 'dry_run' : 'ok', 'messages' => [], 'sent' => 0, 'channels' => []];
        }

        $this->memory = [];
        $messages = [];
        $sent = 0;
        $channels = [];

        foreach ($this->channelSnapshots($now) as $snapshot) {
            $evaluation = $this->evaluateChannel($snapshot, $now, $dryRun);
            $channels[] = $evaluation;

            foreach ($evaluation['messages'] as $message) {
                $messages[] = $message;
                if ($this->notifier->sendPendency($message, $dryRun)) {
                    $sent++;
                }
            }

            $this->maybeMirrorRed($evaluation, $dryRun);
        }

        return [
            'status' => $dryRun ? 'dry_run' : 'ok',
            'messages' => $messages,
            'sent' => $dryRun ? 0 : $sent,
            'channels' => $channels,
        ];
    }

    /**
     * @return list<array{channel: string, label: string, sla_minutes: int, warn_floor: int, red_floor: int, count: int, oldest_minutes: int}>
     */
    private function channelSnapshots(Carbon $now): array
    {
        $waSla = max(1, (int) config('watchdog.wa_pending_sla_minutes', 30));
        $emailSla = max(1, (int) config('watchdog.email_pending_sla_minutes', 60));
        $wa = $this->whatsAppPending($now, $waSla);
        $email = $this->emailPending($now, $emailSla);

        return [
            [
                'channel' => 'whatsapp',
                'label' => '💬 WA backlog',
                'eased_label' => '💬 WA eased',
                'sla_minutes' => $waSla,
                'warn_floor' => max(1, (int) config('watchdog.wa_pending_warn_floor', 15)),
                'red_floor' => max(1, (int) config('watchdog.wa_pending_red_floor', 25)),
                'count' => $wa['count'],
                'oldest_minutes' => $wa['oldest_minutes'],
            ],
            [
                'channel' => 'email',
                'label' => '✉️ Mail backlog',
                'eased_label' => '✉️ Mail eased',
                'sla_minutes' => $emailSla,
                'warn_floor' => max(1, (int) config('watchdog.email_pending_warn_floor', 15)),
                'red_floor' => max(1, (int) config('watchdog.email_pending_red_floor', 25)),
                'count' => $email['count'],
                'oldest_minutes' => $email['oldest_minutes'],
            ],
        ];
    }

    /**
     * @param  array{channel: string, label: string, sla_minutes: int, warn_floor: int, red_floor: int, count: int, oldest_minutes: int}  $snapshot
     * @return array{channel: string, count: int, oldest_minutes: int, level: string|null, messages: list<string>}
     */
    private function evaluateChannel(array $snapshot, Carbon $now, bool $dryRun): array
    {
        $count = $snapshot['count'];
        $recoveryBelow = max(1, (int) config('watchdog.pendency_recovery_below', 10));
        $state = $this->stateGet($this->stateKey($snapshot['channel']), $dryRun);
        $state = is_array($state) ? $state : null;
        $messages = [];
        $level = $this->levelFor($count, $snapshot['warn_floor'], $snapshot['red_floor']);

        if ($count < $recoveryBelow) {
            if ($state !== null) {
                $messages[] = $this->notifier->format([
                    '🟢 '.($snapshot['eased_label'] ?? $snapshot['label']),
                    'Now '.$count.' · Oldest '.$this->durationLabel($snapshot['oldest_minutes']),
                ]);
                $this->stateForget($this->stateKey($snapshot['channel']), $dryRun);
            }

            return [
                'channel' => $snapshot['channel'],
                'count' => $count,
                'oldest_minutes' => $snapshot['oldest_minutes'],
                'level' => null,
                'messages' => $messages,
            ];
        }

        if ($level === null) {
            return [
                'channel' => $snapshot['channel'],
                'count' => $count,
                'oldest_minutes' => $snapshot['oldest_minutes'],
                'level' => null,
                'messages' => [],
            ];
        }

        if ($this->shouldAlert($state, $level, $count, $now)) {
            $icon = $level === 'red' ? '🔴' : '🟡';
            $messages[] = $this->notifier->format([
                $icon.' '.$snapshot['label'],
                $count.' >'.$snapshot['sla_minutes'].'m · Oldest '.$this->durationLabel($snapshot['oldest_minutes']),
            ]);
            $this->statePut($this->stateKey($snapshot['channel']), [
                'level' => $level,
                'count' => $count,
                'alerted_at' => $now->toIso8601String(),
            ], $dryRun);
        }

        return [
            'channel' => $snapshot['channel'],
            'count' => $count,
            'oldest_minutes' => $snapshot['oldest_minutes'],
            'level' => $level,
            'messages' => $messages,
        ];
    }

    /**
     * @param  array{level?: string, count?: int, alerted_at?: string}|null  $state
     */
    private function shouldAlert(?array $state, string $level, int $count, Carbon $now): bool
    {
        if ($state === null) {
            return true;
        }

        $previousLevel = (string) ($state['level'] ?? '');
        $previousCount = (int) ($state['count'] ?? 0);

        if ($level === 'red' && $previousLevel !== 'red') {
            return true;
        }

        $worsenRatio = (float) config('watchdog.pendency_worsen_ratio', 0.50);
        if ($previousCount > 0 && $count >= (int) ceil($previousCount * (1 + $worsenRatio))) {
            return true;
        }

        $alertedAt = isset($state['alerted_at']) ? Carbon::parse((string) $state['alerted_at']) : null;
        $cooldown = max(1, (int) config('watchdog.pendency_cooldown_minutes', 60));

        return $alertedAt !== null && $alertedAt->copy()->addMinutes($cooldown)->lte($now);
    }

    private function levelFor(int $count, int $warnFloor, int $redFloor): ?string
    {
        if ($count >= $redFloor) {
            return 'red';
        }

        if ($count >= $warnFloor) {
            return 'warn';
        }

        return null;
    }

    /**
     * @return array{count: int, oldest_minutes: int}
     */
    private function whatsAppPending(Carbon $now, int $slaMinutes): array
    {
        $cutoff = $now->copy()->subMinutes($slaMinutes);
        $lookbackHours = max(1, (int) config('watchdog.wa_pending_lookback_hours', 48));
        $lookbackStart = $now->copy()->subHours($lookbackHours);
        $spamWaIds = WhatsAppCloudContact::query()
            ->where('is_spam', true)
            ->pluck('wa_id')
            ->all();

        $waIds = WhatsAppCloudMessage::query()
            ->where('direction', 'inbound')
            ->when($spamWaIds !== [], fn ($query) => $query->whereNotIn('wa_id', $spamWaIds))
            ->distinct()
            ->pluck('wa_id')
            ->all();

        if ($waIds === []) {
            return ['count' => 0, 'oldest_minutes' => 0];
        }

        $lastActionable = [];
        $inbound = WhatsAppCloudMessage::query()
            ->whereIn('wa_id', $waIds)
            ->where('direction', 'inbound')
            ->orderByDesc('id')
            ->cursor();

        foreach ($inbound as $message) {
            if (isset($lastActionable[$message->wa_id])) {
                continue;
            }
            if ($this->whatsAppNoiseFilter->isNeedsReplyActionable($message)) {
                $lastActionable[$message->wa_id] = $message;
            }
        }

        $lastHumanOutbound = WhatsAppCloudMessage::query()
            ->whereIn('wa_id', $waIds)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->selectRaw('wa_id, MAX(created_at) as last_human_outbound_at')
            ->groupBy('wa_id')
            ->pluck('last_human_outbound_at', 'wa_id');

        $dismissedAt = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->whereNotNull('needs_reply_dismissed_at')
            ->pluck('needs_reply_dismissed_at', 'wa_id');

        $count = 0;
        $oldestMinutes = 0;

        foreach ($lastActionable as $waId => $message) {
            $inboundAt = $message->created_at instanceof Carbon
                ? $message->created_at->copy()
                : Carbon::parse((string) $message->created_at);

            if ($inboundAt->greaterThan($cutoff)) {
                continue;
            }

            if ($inboundAt->lessThan($lookbackStart)) {
                continue;
            }

            $dismissedRaw = $dismissedAt->get($waId);
            if ($dismissedRaw !== null) {
                $dismissed = Carbon::parse((string) $dismissedRaw);
                if (! $inboundAt->greaterThan($dismissed)) {
                    continue;
                }
            }

            $outboundRaw = $lastHumanOutbound->get($waId);
            if ($outboundRaw !== null) {
                $outboundAt = Carbon::parse((string) $outboundRaw);
                if (! $inboundAt->greaterThan($outboundAt)) {
                    continue;
                }
            }

            $count++;
            $oldestMinutes = max($oldestMinutes, (int) $inboundAt->diffInMinutes($now));
        }

        return ['count' => $count, 'oldest_minutes' => $oldestMinutes];
    }

    /**
     * @return array{count: int, oldest_minutes: int}
     */
    private function emailPending(Carbon $now, int $slaMinutes): array
    {
        $cutoff = $now->copy()->subMinutes($slaMinutes);
        $lookbackHours = max(1, (int) config('watchdog.email_pending_lookback_hours', 48));
        $lookbackStart = $now->copy()->subHours($lookbackHours);
        $repliedIds = OutgoingEmailMessage::query()
            ->whereNotNull('in_reply_to_incoming_email_message_id')
            ->pluck('in_reply_to_incoming_email_message_id')
            ->all();

        $query = IncomingEmailMessage::query()
            ->where('received_at', '>=', $lookbackStart)
            ->where('received_at', '<=', $cutoff)
            ->where(function ($inner): void {
                $inner->whereIn('status', [
                    IncomingEmailMessageStatus::NeedsReview,
                    IncomingEmailMessageStatus::Failed,
                ])->orWhere('disposition', IncomingEmailDisposition::KeepPending);
            })
            ->where(function ($inner): void {
                $inner->whereNull('disposition')
                    ->orWhere('disposition', IncomingEmailDisposition::KeepPending);
            })
            ->where('status', '!=', IncomingEmailMessageStatus::Ignored);

        if ($repliedIds !== []) {
            $query->whereNotIn('id', $repliedIds);
        }

        $rows = $query->orderBy('received_at')->get(['id', 'received_at']);
        $count = $rows->count();
        $oldestMinutes = 0;

        if ($count > 0 && $rows->first()?->received_at !== null) {
            $oldestMinutes = (int) Carbon::parse($rows->first()->received_at)->diffInMinutes($now);
        }

        return ['count' => $count, 'oldest_minutes' => $oldestMinutes];
    }

    /**
     * @param  array{channel: string, count: int, oldest_minutes: int, level: string|null, messages: list<string>}  $evaluation
     */
    private function maybeMirrorRed(array $evaluation, bool $dryRun): void
    {
        if ($dryRun || ($evaluation['level'] ?? null) !== 'red') {
            return;
        }

        if (! (bool) config('watchdog.whatsapp_mirror_enabled', false)) {
            return;
        }

        // Meta WABA billing is blocked; keep the mirror gated and do not send.
    }

    private function durationLabel(int $minutes): string
    {
        if ($minutes <= 0) {
            return '0 min';
        }

        if ($minutes < 60) {
            return $minutes.' min';
        }

        $hours = intdiv($minutes, 60);
        $remain = $minutes % 60;

        return $remain === 0 ? $hours.'h' : $hours.'h '.$remain.'m';
    }

    private function stateKey(string $channel): string
    {
        return 'watchdog:pendency:'.$channel;
    }

    private function stateGet(string $key, bool $dryRun): mixed
    {
        if ($dryRun) {
            return $this->memory[$key] ?? Cache::get($key);
        }

        return Cache::get($key);
    }

    private function statePut(string $key, mixed $value, bool $dryRun): void
    {
        if ($dryRun) {
            $this->memory[$key] = $value;

            return;
        }

        Cache::put($key, $value, now()->addDays(7));
    }

    private function stateForget(string $key, bool $dryRun): void
    {
        if ($dryRun) {
            unset($this->memory[$key]);

            return;
        }

        Cache::forget($key);
    }
}
