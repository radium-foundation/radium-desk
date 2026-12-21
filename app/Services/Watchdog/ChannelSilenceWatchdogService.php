<?php

namespace App\Services\Watchdog;

use App\Models\BonvoiceCallEvent;
use App\Models\IncomingEmailMessage;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

final class ChannelSilenceWatchdogService
{
    /** @var array<string, mixed> */
    private array $memory = [];

    public function __construct(
        private readonly BusinessWatchdogNotifier $notifier,
    ) {}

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

        $endHm = (string) config('watchdog.silence_business_hours_end', '19:00');
        if (! WatchdogBusinessHours::isOpen($now, $endHm)) {
            return ['status' => $dryRun ? 'dry_run' : 'ok', 'messages' => [], 'sent' => 0, 'channels' => []];
        }

        $this->memory = [];
        $messages = [];
        $sent = 0;
        $channels = [];

        foreach ($this->channelDefinitions() as $key => $definition) {
            $evaluation = $this->evaluateChannel($key, $definition, $now, $dryRun);
            $channels[] = $evaluation;

            foreach ($evaluation['messages'] as $message) {
                $messages[] = $message;
                if ($this->notifier->send($message, $dryRun)) {
                    $sent++;
                }
            }
        }

        return [
            'status' => $dryRun ? 'dry_run' : 'ok',
            'messages' => $messages,
            'sent' => $dryRun ? 0 : $sent,
            'channels' => $channels,
        ];
    }

    /**
     * @return array<string, array{label: string, unit: string, window_minutes: int, baseline_floor: float}>
     */
    private function channelDefinitions(): array
    {
        $configured = (array) config('watchdog.silence_channels', []);

        return [
            'bonvoice' => [
                'label' => 'BonVoice IVR',
                'unit' => 'calls',
                'window_minutes' => max(1, (int) ($configured['bonvoice']['window_minutes'] ?? 90)),
                'baseline_floor' => (float) ($configured['bonvoice']['baseline_floor'] ?? 3),
            ],
            'whatsapp' => [
                'label' => 'WhatsApp inbound',
                'unit' => 'msgs',
                'window_minutes' => max(1, (int) ($configured['whatsapp']['window_minutes'] ?? 90)),
                'baseline_floor' => (float) ($configured['whatsapp']['baseline_floor'] ?? 5),
            ],
            'email' => [
                'label' => 'Email inbound',
                'unit' => 'mails',
                'window_minutes' => max(1, (int) ($configured['email']['window_minutes'] ?? 120)),
                'baseline_floor' => (float) ($configured['email']['baseline_floor'] ?? 3),
            ],
        ];
    }

    /**
     * @param  array{label: string, unit: string, window_minutes: int, baseline_floor: float}  $definition
     * @return array{channel: string, current: int, baseline: float, silent: bool, messages: list<string>}
     */
    private function evaluateChannel(string $key, array $definition, Carbon $now, bool $dryRun): array
    {
        $window = $definition['window_minutes'];
        $current = $this->countInbound($key, $now->copy()->subMinutes($window), $now);
        $baseline = $this->baseline($key, $now, $window);
        $alerted = (bool) $this->stateGet($this->alertKey($key), $dryRun);
        $messages = [];
        $silent = $current === 0 && $baseline >= $definition['baseline_floor'];

        if ($silent && ! $alerted) {
            $messages[] = $this->notifier->format([
                '🔴 '.$definition['label'].' silent',
                '0 '.$definition['unit'].' in '.$window.' min',
                'Typical '.$this->n($baseline).' same slot',
            ]);
            $this->statePut($this->alertKey($key), true, $dryRun);
        } elseif ($alerted && $current > 0) {
            $messages[] = $this->notifier->format([
                '🟢 '.$definition['label'].' resumed',
                $current.' '.$definition['unit'].' in '.$window.' min',
            ]);
            $this->stateForget($this->alertKey($key), $dryRun);
        }

        return [
            'channel' => $key,
            'current' => $current,
            'baseline' => $baseline,
            'silent' => $silent,
            'messages' => $messages,
        ];
    }

    private function baseline(string $channel, Carbon $now, int $windowMinutes): float
    {
        $days = max(30, (int) config('watchdog.silence_baseline_days', 90));
        $samples = [];

        for ($i = 1; $i <= $days; $i++) {
            $anchor = $now->copy()->subDays($i);
            if ($anchor->dayOfWeekIso !== $now->dayOfWeekIso) {
                continue;
            }

            $samples[] = $this->countInbound(
                $channel,
                $anchor->copy()->subMinutes($windowMinutes),
                $anchor,
            );
        }

        if ($samples === []) {
            return 0.0;
        }

        return array_sum($samples) / count($samples);
    }

    private function countInbound(string $channel, Carbon $start, Carbon $end): int
    {
        return match ($channel) {
            'bonvoice' => $this->countBonvoice($start, $end),
            'whatsapp' => $this->countWhatsApp($start, $end),
            'email' => $this->countEmail($start, $end),
            default => 0,
        };
    }

    private function countBonvoice(Carbon $start, Carbon $end): int
    {
        $query = BonvoiceCallEvent::query()
            ->where(function ($inner): void {
                $inner->whereRaw('LOWER(COALESCE(direction, \'\')) in (?, ?, ?)', ['inbound', 'in', 'incoming']);
            })
            ->whereRaw('COALESCE(started_at, created_at) >= ?', [$start->toDateTimeString()])
            ->whereRaw('COALESCE(started_at, created_at) < ?', [$end->toDateTimeString()]);

        return (int) $query->distinct()->count('call_id');
    }

    private function countWhatsApp(Carbon $start, Carbon $end): int
    {
        return WhatsAppCloudMessage::query()
            ->where('direction', 'inbound')
            ->where(function ($inner): void {
                $inner->whereNull('message_type')
                    ->orWhereNotIn('message_type', WhatsAppCloudMessage::NON_ACTIONABLE_INBOUND_TYPES);
            })
            ->whereRaw('COALESCE(sent_at, created_at) >= ?', [$start->toDateTimeString()])
            ->whereRaw('COALESCE(sent_at, created_at) < ?', [$end->toDateTimeString()])
            ->count();
    }

    private function countEmail(Carbon $start, Carbon $end): int
    {
        return IncomingEmailMessage::query()
            ->where('received_at', '>=', $start)
            ->where('received_at', '<', $end)
            ->count();
    }

    private function n(float $value): string
    {
        return abs($value - round($value)) < 0.05
            ? (string) (int) round($value)
            : number_format($value, 1, '.', '');
    }

    private function alertKey(string $channel): string
    {
        return 'watchdog:silence:'.$channel.':alerted';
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
