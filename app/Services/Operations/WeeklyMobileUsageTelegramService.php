<?php

namespace App\Services\Operations;

use App\Models\AgentPerformanceTelegramReceipt;
use App\Models\User;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Private Monday digest of the previous Mon–Sun mobile usage.
 * Recipients come only from SuperAdminTelegramRecipientService. The team
 * group chat is never used.
 */
final class WeeklyMobileUsageTelegramService
{
    private const LOCK_SECONDS = 120;

    public function __construct(
        private readonly MobileDeskUsageService $usage,
        private readonly SuperAdminTelegramRecipientService $recipients,
        private readonly TelegramBotService $telegram,
    ) {}

    /**
     * @return array{status: string, reason: ?string, messages: list<string>, sent: int, week_start: string}
     */
    public function run(bool $dryRun, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy()->timezone(MobileDeskUsageService::TIMEZONE);
        [$start, $end] = $this->usage->previousCompletedWeek($now);
        $weekStart = $start->toDateString();
        $rows = $this->usage->summaryBetween($start, $end);
        $base = [
            'reason' => null,
            'messages' => [],
            'sent' => 0,
            'week_start' => $weekStart,
        ];

        if ($rows === []) {
            return array_merge($base, [
                'status' => 'skipped',
            ]);
        }

        $message = $this->message($start, $end, $rows);

        if ($dryRun) {
            return array_merge($base, [
                'status' => 'dry_run',
                'messages' => [$message],
            ]);
        }

        $targets = $this->recipients->eligibleSuperAdminTelegramRecipients()
            ->filter(fn (User $user): bool => $this->usableChatId($user->telegram_chat_id))
            ->values();

        if ($targets->isEmpty()) {
            return array_merge($base, [
                'status' => 'failed',
                'reason' => 'No authorized Super Admin Telegram recipient. Nothing was sent.',
            ]);
        }

        $sent = 0;
        $failed = 0;

        foreach ($targets as $recipient) {
            $outcome = $this->deliver($recipient, $weekStart, $message);

            if ($outcome === 'sent') {
                $sent++;
            } elseif ($outcome === 'failed') {
                $failed++;
            }
        }

        if ($failed > 0 && $sent === 0) {
            return array_merge($base, [
                'status' => 'failed',
                'reason' => 'Telegram delivery failed. No receipts were written for the failed recipients.',
            ]);
        }

        return array_merge($base, [
            'status' => $sent > 0 ? 'sent' : 'skipped',
            'reason' => $sent === 0 ? 'Already sent.' : null,
            'messages' => $sent > 0 ? [$message] : [],
            'sent' => $sent,
        ]);
    }

    /**
     * @param  list<array{user_id: int, name: string, logins: int, active_seconds: int, actions: int}>  $rows
     */
    public function message(Carbon $start, Carbon $end, array $rows): string
    {
        $lines = [
            'Mobile usage · '.$start->format('j M').'–'.$end->format('j M'),
            '',
            'Name | Logins | Time (H:MM) | Actions',
        ];

        foreach ($rows as $row) {
            $lines[] = $row['name']
                .' | '.$row['logins']
                .' | '.$this->usage->formatDuration($row['active_seconds'])
                .' | '.$row['actions'];
        }

        return implode("\n", $lines);
    }

    /**
     * @return 'sent'|'skipped'|'failed'
     */
    private function deliver(User $recipient, string $weekStart, string $message): string
    {
        $chatId = trim((string) $recipient->telegram_chat_id);
        $lock = Cache::lock($this->lockKey($weekStart, (int) $recipient->id), self::LOCK_SECONDS);

        if (! $lock->get()) {
            Log::warning('Weekly mobile usage Telegram: lock contention.', [
                'week_start' => $weekStart,
                'user_id' => $recipient->id,
            ]);

            return 'failed';
        }

        try {
            if (! $this->recipients->assertEligibleSuperAdminTelegramRecipient($recipient)) {
                return 'skipped';
            }

            if ($this->hasReceipt($weekStart, $chatId)) {
                return 'skipped';
            }

            $result = $this->telegram->sendMessage($chatId, $message);

            if ($result->skipped || ! $result->success) {
                Log::warning('Weekly mobile usage Telegram was not delivered.', [
                    'week_start' => $weekStart,
                    'user_id' => $recipient->id,
                    'skipped' => $result->skipped,
                    'error' => $result->error,
                ]);

                return 'failed';
            }

            try {
                AgentPerformanceTelegramReceipt::query()->create([
                    'delivery_kind' => AgentPerformanceTelegramReceipt::KIND_WEEKLY_MOBILE_USAGE,
                    'period' => 'weekly',
                    'window_key' => $weekStart,
                    'audience' => 'superadmin',
                    'target_id' => $chatId,
                    'telegram_message_id' => $result->messageId,
                    'delivered_at' => now(),
                ]);
            } catch (UniqueConstraintViolationException) {
                return 'sent';
            }

            return 'sent';
        } finally {
            $lock->release();
        }
    }

    private function hasReceipt(string $weekStart, string $chatId): bool
    {
        return AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', AgentPerformanceTelegramReceipt::KIND_WEEKLY_MOBILE_USAGE)
            ->where('period', 'weekly')
            ->where('window_key', $weekStart)
            ->where('audience', 'superadmin')
            ->where('target_id', $chatId)
            ->exists();
    }

    private function usableChatId(mixed $chatId): bool
    {
        if (is_int($chatId)) {
            $chatId = (string) $chatId;
        }

        return is_string($chatId) && trim($chatId) !== '';
    }

    private function lockKey(string $weekStart, int $userId): string
    {
        return 'operations:weekly-mobile-usage:'.$weekStart.':user:'.$userId;
    }
}
