<?php

namespace App\Jobs;

use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\ShortLinks\ShortLinkService;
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
        ShortLinkService $shortLinkService,
    ): void {
        $message = WhatsAppCloudMessage::query()->find($this->whatsappCloudMessageId);
        if ($message === null || $message->direction !== 'inbound') {
            return;
        }

        if (! $autoReplyService->shouldSendForInbound($message)) {
            return;
        }

        if (WhatsAppCloudContact::query()
            ->where('wa_id', $message->wa_id)
            ->where('is_spam', true)
            ->exists()) {
            return;
        }

        $reply = $shortLinkService->shortenUrlsInText(
            (string) config('whatsapp_cloud.offline_auto_reply_message'),
            source: 'whatsapp_offline_auto_reply',
        );

        $client->sendText(
            $message->wa_id,
            $reply,
            isAutoReply: true,
            preserveWaId: true,
        );
    }
}
