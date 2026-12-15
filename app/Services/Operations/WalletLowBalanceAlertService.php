<?php

namespace App\Services\Operations;

use App\Models\User;
use App\Notifications\WalletLowBalanceNotification;
use App\Services\Oem\Startek\Exceptions\StartekAcplDisabledException;
use App\Services\Oem\Startek\StartekAcplAdapterService;
use App\Services\Oem\Startek\StartekAdapterConfiguration;
use App\Services\Shipping\ShiprocketWalletBalanceReadService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class WalletLowBalanceAlertService
{
    public function __construct(
        private readonly StartekAcplAdapterService $startek,
        private readonly StartekAdapterConfiguration $startekConfig,
        private readonly ShiprocketWalletBalanceReadService $shiprocket,
        private readonly TelegramBotService $telegram,
    ) {}

    /**
     * @return array{
     *     enabled: bool,
     *     startek: array{status: string, balance: float|null, detail: string|null},
     *     shiprocket: array{status: string, balance: float|null, detail: string|null}
     * }
     */
    public function run(): array
    {
        if (! (bool) config('wallet_alerts.enabled', true)) {
            return [
                'enabled' => false,
                'startek' => $this->outcome('skipped', null, 'Alerts are disabled.'),
                'shiprocket' => $this->outcome('skipped', null, 'Alerts are disabled.'),
            ];
        }

        return [
            'enabled' => true,
            'startek' => $this->checkStartek(),
            'shiprocket' => $this->checkShiprocket(),
        ];
    }

    /**
     * @return array{status: string, balance: float|null, detail: string|null}
     */
    private function checkStartek(): array
    {
        if (! $this->startekConfig->isEnabled()) {
            return $this->outcome('skipped', null, 'Startek ACPL is disabled.');
        }

        try {
            $summary = $this->startek->getWalletSummary(forceRefresh: true);
        } catch (Throwable $exception) {
            Log::warning('wallet_alerts.startek_unavailable', [
                'error' => $exception->getMessage(),
            ]);

            $detail = $exception instanceof StartekAcplDisabledException
                ? $exception->getMessage()
                : 'Startek ACPL wallet balance is unavailable.';

            return $this->outcome('unavailable', null, $detail);
        }

        $threshold = (float) config('wallet_alerts.startek_threshold', 20000);

        return $this->evaluate(
            wallet: 'startek',
            balance: $summary->availableCredit,
            threshold: $threshold,
            title: 'Low Startek ACPL Wallet Balance',
            message: sprintf(
                '⚠️ Low Startek ACPL Wallet Balance — Current: ₹%s (threshold: ₹%s). Please replenish ACPL wallet.',
                $this->formatAmount($summary->availableCredit),
                $this->formatThreshold($threshold),
            ),
            url: route('oem.startek.wallet'),
        );
    }

    /**
     * @return array{status: string, balance: float|null, detail: string|null}
     */
    private function checkShiprocket(): array
    {
        try {
            $result = $this->shiprocket->readLiveBalance();
        } catch (Throwable $exception) {
            Log::warning('wallet_alerts.shiprocket_unavailable', [
                'error' => $exception->getMessage(),
            ]);

            return $this->outcome('unavailable', null, 'Shiprocket wallet balance is unavailable.');
        }

        if ($result->failureKind === 'disabled' || $result->status === 'unavailable') {
            return $this->outcome('skipped', null, $result->error ?? 'Shiprocket wallet balance is not configured.');
        }

        if ($result->status !== 'available' || $result->balanceAmount === null) {
            Log::warning('wallet_alerts.shiprocket_unavailable', [
                'status' => $result->status,
                'failure_kind' => $result->failureKind,
                'error' => $result->error,
            ]);

            return $this->outcome('unavailable', null, 'Shiprocket wallet balance is unavailable.');
        }

        $threshold = (float) config('wallet_alerts.shiprocket_threshold', 500);
        $balance = (float) $result->balanceAmount;

        return $this->evaluate(
            wallet: 'shiprocket',
            balance: $balance,
            threshold: $threshold,
            title: 'Low Shiprocket Wallet Balance',
            message: sprintf(
                '⚠️ Low Shiprocket Wallet Balance — Current: ₹%s (threshold: ₹%s). Please replenish Shiprocket wallet.',
                $this->formatAmount($balance),
                $this->formatThreshold($threshold),
            ),
            url: route('dashboard', ['workspace' => 'hardware']),
        );
    }

    /**
     * @return array{status: string, balance: float|null, detail: string|null}
     */
    private function evaluate(
        string $wallet,
        float $balance,
        float $threshold,
        string $title,
        string $message,
        string $url,
    ): array {
        $balance = round($balance, 2);
        $threshold = round($threshold, 2);
        $key = $this->cacheKey($wallet);

        if (! $this->isBelow($balance, $threshold)) {
            $recovered = Cache::has($key);
            Cache::forget($key);

            return $this->outcome($recovered ? 'recovered' : 'silent', $balance, null);
        }

        if (Cache::has($key)) {
            return $this->outcome('cooldown', $balance, null);
        }

        if (! $this->notify($title, $message, $url)) {
            return $this->outcome('undelivered', $balance, 'No recipient received the alert.');
        }

        Cache::put($key, now()->toIso8601String(), now()->addHours($this->cooldownHours()));

        return $this->outcome('alerted', $balance, $message);
    }

    private function notify(string $title, string $message, string $url): bool
    {
        $recipients = $this->recipients();
        if ($recipients->isEmpty()) {
            Log::warning('wallet_alerts.no_recipients', [
                'emails' => $this->recipientEmails(),
            ]);

            return false;
        }

        $delivered = false;

        foreach ($recipients as $recipient) {
            try {
                $recipient->notify(new WalletLowBalanceNotification($title, $message, $url));
                $delivered = true;
            } catch (Throwable $exception) {
                Log::warning('wallet_alerts.in_app_failed', [
                    'user_id' => $recipient->id,
                    'error' => $exception->getMessage(),
                ]);
            }

            $chatId = trim((string) $recipient->telegram_chat_id);
            if ($chatId === '' || ! $recipient->telegram_notifications_enabled) {
                Log::info('wallet_alerts.telegram_skipped', [
                    'user_id' => $recipient->id,
                    'reason' => $chatId === '' ? 'missing_chat_id' : 'notifications_disabled',
                ]);

                continue;
            }

            try {
                $result = $this->telegram->sendMessage($chatId, $message);
                if ($result->success) {
                    $delivered = true;
                } else {
                    Log::warning('wallet_alerts.telegram_failed', [
                        'user_id' => $recipient->id,
                        'skipped' => $result->skipped,
                        'error' => $result->error,
                    ]);
                }
            } catch (Throwable $exception) {
                Log::warning('wallet_alerts.telegram_failed', [
                    'user_id' => $recipient->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        return $delivered;
    }

    /**
     * @return Collection<int, User>
     */
    private function recipients(): Collection
    {
        $emails = $this->recipientEmails();
        if ($emails === []) {
            return collect();
        }

        return User::query()
            ->where('is_active', true)
            ->where(function ($query) use ($emails): void {
                foreach ($emails as $email) {
                    $query->orWhereRaw('LOWER(email) = ?', [$email]);
                }
            })
            ->get()
            ->unique('id')
            ->values();
    }

    /**
     * @return list<string>
     */
    private function recipientEmails(): array
    {
        $configured = config('wallet_alerts.recipient_emails', []);
        $emails = [];

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (is_array($configured)) {
            foreach ($configured as $email) {
                $normalized = strtolower(trim((string) $email));
                if ($normalized !== '') {
                    $emails[] = $normalized;
                }
            }
        }

        $emails = array_values(array_unique($emails));
        if ($emails !== []) {
            return $emails;
        }

        $fallback = strtolower(trim((string) config('workforce.leave_approver.email', '')));

        return $fallback === '' ? [] : [$fallback];
    }

    private function isBelow(float $balance, float $threshold): bool
    {
        return bccomp($this->money($balance), $this->money($threshold), 2) < 0;
    }

    private function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    private function formatAmount(float $amount): string
    {
        return number_format($amount, 2, '.', ',');
    }

    private function formatThreshold(float $threshold): string
    {
        $normalized = $this->money($threshold);
        if (str_ends_with($normalized, '.00')) {
            return number_format($threshold, 0, '.', ',');
        }

        return number_format($threshold, 2, '.', ',');
    }

    private function cooldownHours(): int
    {
        return max(1, (int) config('wallet_alerts.cooldown_hours', 12));
    }

    private function cacheKey(string $wallet): string
    {
        return 'wallet_alerts:low:'.$wallet;
    }

    /**
     * @return array{status: string, balance: float|null, detail: string|null}
     */
    private function outcome(string $status, ?float $balance, ?string $detail): array
    {
        return [
            'status' => $status,
            'balance' => $balance,
            'detail' => $detail,
        ];
    }
}
