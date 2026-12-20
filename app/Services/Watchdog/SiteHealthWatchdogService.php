<?php

namespace App\Services\Watchdog;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

final class SiteHealthWatchdogService
{
    public function __construct(
        private readonly BusinessWatchdogNotifier $notifier,
    ) {}

    /**
     * @return array{status: string, messages: list<string>, sent: int, checks: list<array{name: string, ok: bool, status: int|null}>}
     */
    public function run(bool $dryRun): array
    {
        $enabled = (bool) config('watchdog.enabled', false);
        if (! $enabled && ! $dryRun) {
            return ['status' => 'skipped', 'messages' => [], 'sent' => 0, 'checks' => []];
        }

        $messages = [];
        $sent = 0;
        $checks = [];
        $needed = max(2, (int) config('watchdog.site_health_consecutive_failures', 2));
        $timeout = max(1, (int) config('watchdog.http_timeout_seconds', 8));

        foreach ((array) config('watchdog.monitored_sites', []) as $site) {
            $name = (string) ($site['name'] ?? '');
            $url = (string) ($site['url'] ?? '');
            if ($name === '' || $url === '') {
                continue;
            }

            [$ok, $status] = $this->ping($url, $timeout);
            $checks[] = ['name' => $name, 'ok' => $ok, 'status' => $status];

            $failKey = 'watchdog:site:'.$name.':failures';
            $alertKey = 'watchdog:site:'.$name.':alerted';
            $failures = $dryRun ? 0 : (int) Cache::get($failKey, 0);
            $alerted = $dryRun ? false : (bool) Cache::get($alertKey, false);

            if ($ok) {
                if ($alerted) {
                    $message = $this->notifier->format([
                        '🟢 Site recovered',
                        $name,
                    ]);
                    $messages[] = $message;
                    if ($this->notifier->send($message, $dryRun)) {
                        $sent++;
                    }
                }

                if (! $dryRun) {
                    Cache::forget($failKey);
                    Cache::forget($alertKey);
                }

                continue;
            }

            $failures++;

            if ($failures >= $needed && ! $alerted) {
                $message = $this->notifier->format([
                    '🔴 Site down',
                    $name,
                    $failures.' checks failed',
                ]);
                $messages[] = $message;
                $delivered = $this->notifier->send($message, $dryRun);
                if ($delivered) {
                    $sent++;
                }
                $alerted = $dryRun ? false : $delivered;
            }

            if (! $dryRun) {
                Cache::put($failKey, $failures, now()->addDays(7));
                if ($alerted) {
                    Cache::put($alertKey, true, now()->addDays(7));
                }
            }
        }

        return [
            'status' => $dryRun ? 'dry_run' : 'ok',
            'messages' => $messages,
            'sent' => $dryRun ? 0 : $sent,
            'checks' => $checks,
        ];
    }

    /**
     * @return array{0: bool, 1: int|null}
     */
    private function ping(string $url, int $timeout): array
    {
        try {
            $response = Http::timeout($timeout)
                ->connectTimeout($timeout)
                ->get($url);

            return [$response->status() === 200, $response->status()];
        } catch (Throwable) {
            return [false, null];
        }
    }
}
