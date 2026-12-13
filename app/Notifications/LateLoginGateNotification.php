<?php

namespace App\Notifications;

use App\Enums\LateLoginGateInAppKind;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class LateLoginGateNotification extends Notification
{
    use Queueable;

    public function __construct(
        private readonly string $title,
        private readonly string $message,
        private readonly string $url,
        private readonly LateLoginGateInAppKind $kind = LateLoginGateInAppKind::LoginLockEscalation,
    ) {}

    public function inAppKind(): LateLoginGateInAppKind
    {
        return $this->kind;
    }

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
            'url' => $this->url,
            'kind' => $this->kind->value,
        ];
    }
}
