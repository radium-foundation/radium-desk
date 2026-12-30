<?php

namespace App\Jobs;

use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWhatsAppCloudQaAutoReplyJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $whatsappCloudMessageId,
    ) {
        $this->onQueue((string) config('whatsapp_cloud.media_queue', 'maintenance'));
    }

    public function handle(WhatsAppCloudQaAutoReplyService $qaAutoReplyService): void
    {
        $message = WhatsAppCloudMessage::query()->find($this->whatsappCloudMessageId);
        if ($message === null) {
            return;
        }

        $qaAutoReplyService->processInboundMessage($message->fresh() ?? $message);
    }
}
