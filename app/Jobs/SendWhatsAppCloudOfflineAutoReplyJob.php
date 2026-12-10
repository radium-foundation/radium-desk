<?php

namespace App\Jobs;

use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudOfflineAutoReplyService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendWhatsAppCloudOfflineAutoReplyJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 2;

    public function __construct(
        public readonly int $whatsappCloudMessageId,
    ) {
        $this->onQueue((string) config('whatsapp_cloud.media_queue', 'maintenance'));
    }

    public function handle(
        WhatsAppCloudOfflineAutoReplyService $autoReplyService,
        WhatsAppCloudClient $client,
    ): void {
        $message = WhatsAppCloudMessage::query()->find($this->whatsappCloudMessageId);
        if ($message === null || $message->direction !== 'inbound') {
            return;
        }

        if (WhatsAppCloudContact::query()
            ->where('wa_id', $message->wa_id)
            ->where('is_spam', true)
            ->exists()) {
            return;
        }

        if ($autoReplyService->hasLiveSupportAgent()) {
            return;
        }

        if (! $autoReplyService->shouldSendForInbound($message)) {
            return;
        }

        $client->sendText(
            $message->wa_id,
            (string) config('whatsapp_cloud.offline_auto_reply_message'),
            isAutoReply: true,
        );
    }
}