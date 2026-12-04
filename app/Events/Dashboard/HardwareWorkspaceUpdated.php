<?php

namespace App\Events\Dashboard;

use App\Broadcasting\Concerns\UsesQueuedRealtimeBroadcast;
use App\Models\User;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

/**
 * Compact hardware-workspace refresh hint. Payload is JSON metadata only.
 */
class HardwareWorkspaceUpdated implements ShouldBroadcast
{
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;
    use UsesQueuedRealtimeBroadcast;

    public function __construct(
        public User $recipient,
        public int $fulfilmentId,
        public string $sourceId,
        public string $reason,
        public string $updatedAt,
    ) {}

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('dashboard.'.$this->recipient->id),
        ];
    }

    public function broadcastAs(): string
    {
        return 'HardwareWorkspaceUpdated';
    }

    /**
     * @return array{fulfilment_id: int, source_id: string, reason: string, updated_at: string}
     */
    public function broadcastWith(): array
    {
        return [
            'fulfilment_id' => $this->fulfilmentId,
            'source_id' => $this->sourceId,
            'reason' => $this->reason,
            'updated_at' => $this->updatedAt,
        ];
    }
}
