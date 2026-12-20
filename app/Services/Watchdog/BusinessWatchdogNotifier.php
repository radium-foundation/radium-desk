<?php

namespace App\Services\Watchdog;

use App\Models\User;
use App\Services\Operations\SuperAdminTelegramRecipientService;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Facades\Log;

final class BusinessWatchdogNotifier
{
    public function __construct(
        private readonly SuperAdminTelegramRecipientService $recipients,
        private readonly TelegramBotService $telegram,
    ) {}

    /**
     * @param  list<string>  $lines
     */
    public function format(array $lines): string
    {
        $width = max(8, (int) config('watchdog.telegram_line_width', 27));
        $fitted = [];

        foreach ($lines as $line) {
            $fitted[] = $this->fit((string) $line, $width);
        }

        return implode("\n", $fitted);
    }

    public function send(string $message, bool $dryRun): bool
    {
        if ($dryRun || $message === '') {
            return $dryRun;
        }

        $targets = $this->recipients->eligibleSuperAdminTelegramRecipients()
            ->filter(fn (User $user): bool => $this->usableChatId($user->telegram_chat_id))
            ->values();

        if ($targets->isEmpty()) {
            Log::warning('Business watchdog: no authorized Super Admin Telegram recipient.');

            return false;
        }

        $sent = 0;

        foreach ($targets as $recipient) {
            $result = $this->telegram->sendMessage((string) $recipient->telegram_chat_id, $message);

            if ($result->success) {
                $sent++;
            } else {
                Log::warning('Business watchdog Telegram was not delivered.', [
                    'user_id' => $recipient->id,
                    'skipped' => $result->skipped,
                    'error' => $result->error,
                ]);
            }
        }

        return $sent > 0;
    }

    private function fit(string $line, int $width): string
    {
        if (mb_strlen($line) <= $width) {
            return $line;
        }

        return mb_substr($line, 0, $width - 1).'…';
    }

    private function usableChatId(mixed $chatId): bool
    {
        if (is_int($chatId)) {
            $chatId = (string) $chatId;
        }

        return is_string($chatId) && trim($chatId) !== '';
    }
}
