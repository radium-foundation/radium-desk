<?php

namespace App\Events\Dashboard;

use App\Broadcasting\Concerns\UsesQueuedRealtimeBroadcast;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class EmailInboxUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;
    use UsesQueuedRealtimeBroadcast;

    public function __construct(
        public User $recipient,
        public string $signature,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('email-inbox.'.$this->recipient->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'EmailInboxUpdated';
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'signature' => $this->signature,
        ];
    }
}