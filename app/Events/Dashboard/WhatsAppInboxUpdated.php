<?php

namespace App\Events\Dashboard;

use App\Broadcasting\Concerns\UsesQueuedRealtimeBroadcast;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class WhatsAppInboxUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;
    use UsesQueuedRealtimeBroadcast;

    public function __construct(
        public string $type,
        public string $threadKey,
        public int $ts,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('whatsapp-inbox'),
        ];
    }

    public function broadcastAs(): string
    {
        return 'WhatsAppInboxUpdated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'type' => $this->type,
            'thread_key' => $this->threadKey,
            'ts' => $this->ts,
        ];
    }
}