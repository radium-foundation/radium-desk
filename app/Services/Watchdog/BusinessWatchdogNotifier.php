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
        private readonly PendencyStaffTelegramRecipientService $pendencyStaffRecipients,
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
        return $this->sendToRecipients($message, $dryRun, $this->superAdminTelegramRecipients());
    }

    public function sendPendency(string $message, bool $dryRun): bool
    {
        $targets = $this->superAdminTelegramRecipients()
            ->concat($this->pendencyStaffRecipients->eligibleRecipients())
            ->unique(fn (User $user): string => (string) $user->id)
            ->filter(fn (User $user): bool => $this->usableChatId($user->telegram_chat_id))
            ->unique(fn (User $user): string => trim((string) $user->telegram_chat_id));

        return $this->sendToRecipients($message, $dryRun, $targets);
    }

    /**
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function superAdminTelegramRecipients(): \Illuminate\Support\Collection
    {
        return $this->recipients->eligibleSuperAdminTelegramRecipients()
            ->filter(fn (User $user): bool => $this->usableChatId($user->telegram_chat_id))
            ->values();
    }

    /**
     * @param  \Illuminate\Support\Collection<int, User>  $targets
     */
    private function sendToRecipients(string $message, bool $dryRun, \Illuminate\Support\Collection $targets): bool
    {
        if ($dryRun || $message === '') {
            return $dryRun;
        }

        if ($targets->isEmpty()) {
            Log::warning('Business watchdog: no Telegram recipients for message.');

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
