<?php

namespace App\Notifications;

use App\Models\CashBookEntry;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class CashBookEntryCreatedNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly CashBookEntry $entry,
        private readonly User $actor,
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
        $amount = number_format((float) $this->entry->amount, 2);
        $typeLabel = $this->entry->type?->value ?? (string) $this->entry->type;

        return [
            'title' => 'New Cash Entry ('.$this->entry->entry_no.')',
            'message' => $this->actor->name.' recorded '.$typeLabel.' of ₹'.$amount.' — '.$this->entry->categoryLabel(),
            'url' => route('cash-book.index'),
            'cash_book_entry_id' => $this->entry->id,
        ];
    }
}