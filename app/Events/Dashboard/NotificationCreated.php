<?php

namespace App\Events\Dashboard;

use App\Broadcasting\Concerns\UsesQueuedRealtimeBroadcast;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class NotificationCreated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;
    use UsesQueuedRealtimeBroadcast;

    public function __construct(
        public User $recipient,
        public string $notificationId,
        public string $title,
        public string $message,
        public string $url,
        public int $unreadCount,
        public string $bellHtml,
        public ?array $interaction = null,
        public bool $suppressDesktopNotification = false,
        public string $category = 'other',
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('notifications.'.$this->recipient->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'NotificationCreated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = [
            'id' => $this->notificationId,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
            'unread_count' => $this->unreadCount,
            'bell_html' => $this->bellHtml,
            'category' => $this->category,
        ];

        if ($this->suppressDesktopNotification) {
            $payload['suppress_desktop_notification'] = true;
        }

        if ($this->interaction !== null) {
            $payload['interaction'] = $this->interaction;
        }

        return $payload;
    }
}
