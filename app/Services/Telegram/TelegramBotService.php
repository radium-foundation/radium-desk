<?php

namespace App\Services\Telegram;

use App\Data\Telegram\TelegramSendResult;
use App\Services\SystemSettingsService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TelegramBotService
{
    public const DISABLED_BY_SYSTEM_SETTINGS = 'Telegram notifications disabled by System Settings.';

    public function __construct(
        private readonly SystemSettingsService $systemSettings,
    ) {}

    public function isConfigured(): bool
    {
        $token = config('services.telegram.bot_token');

        return is_string($token) && trim($token) !== '';
    }

    /**
     * @param  list<array{type: string, offset: int, length: int, url?: string}>|null  $entities
     */
    public function sendMessage(string $chatId, string $text, ?array $entities = null, ?string $parseMode = null): TelegramSendResult
    {
        if (! $this->systemSettings->getBool('notifications.telegram.enabled', false)) {
            return TelegramSendResult::skipped(self::DISABLED_BY_SYSTEM_SETTINGS);
        }

        if (! $this->isConfigured()) {
            return TelegramSendResult::failure('Telegram bot token is not configured.');
        }

        $token = (string) config('services.telegram.bot_token');
        $url = "https://api.telegram.org/bot{$token}/sendMessage";

        $payload = [
            'chat_id' => $chatId,
            'text' => $text,
            'disable_web_page_preview' => true,
        ];

        if ($entities !== null && $entities !== []) {
            $payload['entities'] = $entities;
        }

        if ($parseMode !== null && $parseMode !== '') {
            $payload['parse_mode'] = $parseMode;
        }

        try {
            $response = Http::timeout(10)
                ->asJson()
                ->post($url, $payload);

            if ($response->successful() && ($response->json('ok') === true)) {
                $messageId = $response->json('result.message_id');

                return TelegramSendResult::success(
                    messageId: $messageId !== null ? (string) $messageId : null,
                );
            }

            $error = $response->json('description')
                ?? $response->body()
                ?? 'Telegram API request failed.';

            Log::warning('telegram.send.failed', [
                'chat_id' => $chatId,
                'status' => $response->status(),
                'error' => $error,
            ]);

            return TelegramSendResult::failure((string) $error);
        } catch (\Throwable $exception) {
            Log::error('telegram.send.exception', [
                'chat_id' => $chatId,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);

            return TelegramSendResult::failure($exception->getMessage());
        }
    }
}
