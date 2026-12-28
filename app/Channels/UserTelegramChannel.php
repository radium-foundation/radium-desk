<?php

namespace App\Channels;

use App\Services\Telegram\TelegramBotService;
use App\Services\UserTelegramSettingsService;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Facades\Log;

class UserTelegramChannel
{
    public function __construct(
        private readonly TelegramBotService $telegram,
        private readonly UserTelegramSettingsService $telegramSettings,
    ) {}

    public function send(object $notifiable, Notification $notification): void
    {
        if (! config('todos.telegram_enabled', false)) {
            return;
        }

        if (! $this->telegramSettings->isConnected($notifiable)) {
            return;
        }

        if (! method_exists($notification, 'toUserTelegram')) {
            return;
        }

        $message = $notification->toUserTelegram($notifiable);

        if (! is_string($message) || trim($message) === '') {
            return;
        }

        $parseMode = null;
        if (method_exists($notification, 'userTelegramParseMode')) {
            $parseMode = $notification->userTelegramParseMode();
        }

        try {
            $result = $this->telegram->sendMessage((string) $notifiable->telegram_chat_id, $message, null, $parseMode);

            if (! $result->success && ! $result->skipped) {
                Log::warning('user_telegram.notification.failed', [
                    'user_id' => $notifiable->id ?? null,
                    'notification' => $notification::class,
                    'error' => $result->error,
                ]);
            }
        } catch (\Throwable $exception) {
            Log::warning('user_telegram.notification.exception', [
                'user_id' => $notifiable->id ?? null,
                'notification' => $notification::class,
                'error' => $exception->getMessage(),
            ]);
        }
    }
}
