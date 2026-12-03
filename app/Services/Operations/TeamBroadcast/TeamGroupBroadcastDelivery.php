<?php

namespace App\Services\Operations\TeamBroadcast;

use App\Models\AgentPerformanceTelegramReceipt;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * One idempotent send to the existing agent-performance group chat.
 *
 * Receipt rows reuse agent_performance_telegram_receipts. delivery_kind keeps
 * them distinct from agent-performance receipts. The unique key is kind +
 * daily period + IST date window + audience + group target.
 */
final class TeamGroupBroadcastDelivery
{
    public const AUDIENCE_GROUP = 'group';

    private const LOCK_SECONDS = 120;

    public function __construct(
        private readonly TelegramBotService $telegram,
    ) {}

    public function groupChatId(): ?string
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

    /**
     * @param  list<string>  $chunks
     * @return 'sent'|'skipped'|'failed'
     */
    public function deliver(
        string $deliveryKind,
        string $windowKey,
        string $audience,
        string $targetId,
        array $chunks,
    ): string {
        $chatId = $this->groupChatId();

        if ($chatId === null || $chunks === []) {
            return 'failed';
        }

        $lock = Cache::lock($this->lockKey($deliveryKind, $windowKey, $audience, $targetId), self::LOCK_SECONDS);

        if (! $lock->get()) {
            Log::warning('Team Telegram broadcast: lock contention.', [
                'delivery_kind' => $deliveryKind,
                'window_key' => $windowKey,
                'audience' => $audience,
            ]);

            return 'failed';
        }

        try {
            if ($this->hasReceipt($deliveryKind, $windowKey, $audience, $targetId)) {
                return 'skipped';
            }

            $lastMessageId = null;

            foreach ($chunks as $chunk) {
                $result = $this->telegram->sendMessage($chatId, $chunk);

                if (! $result->success || $result->skipped) {
                    Log::warning('Team Telegram broadcast: send did not succeed. No receipt recorded.', [
                        'delivery_kind' => $deliveryKind,
                        'window_key' => $windowKey,
                        'audience' => $audience,
                        'skipped' => $result->skipped,
                        'error' => $result->error,
                    ]);

                    return 'failed';
                }

                $lastMessageId = $result->messageId ?? $lastMessageId;
            }

            try {
                AgentPerformanceTelegramReceipt::query()->create([
                    'delivery_kind' => $deliveryKind,
                    'period' => 'daily',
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

    private function hasReceipt(string $deliveryKind, string $windowKey, string $audience, string $targetId): bool
    {
        return AgentPerformanceTelegramReceipt::query()
            ->where('delivery_kind', $deliveryKind)
            ->where('period', 'daily')
            ->where('window_key', $windowKey)
            ->where('audience', $audience)
            ->where('target_id', $targetId)
            ->exists();
    }

    private function lockKey(string $deliveryKind, string $windowKey, string $audience, string $targetId): string
    {
        return 'operations:team-broadcast:'.$deliveryKind.':'.$windowKey.':'.$audience.':'.$targetId;
    }
}
