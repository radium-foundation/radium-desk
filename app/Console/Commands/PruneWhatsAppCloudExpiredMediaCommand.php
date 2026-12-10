<?php

namespace App\Console\Commands;

use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

#[Signature('whatsapp-cloud:prune-expired-media')]
#[Description('Delete expired WhatsApp Cloud video media from R2 and mark rows expired')]
class PruneWhatsAppCloudExpiredMediaCommand extends Command
{
    public function handle(CloudflareR2Client $r2Client): int
    {
        $candidates = WhatsAppCloudMessage::query()
            ->where('media_status', 'synced')
            ->whereNotNull('media_r2_key')
            ->whereNotNull('media_expires_at')
            ->where('media_expires_at', '<=', now())
            ->orderBy('id')
            ->get();

        $deleted = 0;
        foreach ($candidates as $message) {
            $key = (string) $message->media_r2_key;
            if ($r2Client->isConfigured() && $key !== '') {
                $r2Client->deleteObject($key);
            }

            $message->media_status = 'expired';
            $message->media_r2_key = null;
            $message->save();
            $deleted++;
        }

        $this->info(sprintf('Pruned %d expired WhatsApp Cloud media object(s).', $deleted));

        Log::info('whatsapp_cloud.prune_expired_media.completed', [
            'count' => $deleted,
        ]);

        return self::SUCCESS;
    }
}