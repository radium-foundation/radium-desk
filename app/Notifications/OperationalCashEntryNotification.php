<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class OperationalCashEntryNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $actionUrl,
        private readonly string $dedupeKey,
        private readonly int $entryId,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        return [
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->actionUrl,
            'dedupe_key' => $this->dedupeKey,
            'cash_book_entry_id' => $this->entryId,
            'priority' => 'normal',
            'category' => 'operational',
        ];
    }
}