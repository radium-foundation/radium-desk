<?php

namespace App\Services\WhatsAppCloud;

use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WorkSession;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

class WhatsAppCloudOfflineAutoReplyService
{
    public function hasLiveSupportAgent(?Carbon $at = null): bool
    {
        $at = $at ?? now();
        $cutoff = $at->copy()->subMinutes((int) config('presence.away_timeout_minutes', 15));

        return WorkSession::query()
            ->whereNull('logout_at')
            ->where('last_activity_at', '>=', $cutoff)
            ->whereIn('user_id', User::query()->select('id'))
            ->exists();
    }

    public function shouldSendForInbound(WhatsAppCloudMessage $inboundMessage): bool
    {
        if (! config('whatsapp_cloud.enabled') || ! config('whatsapp_cloud.offline_auto_reply_enabled')) {
            return false;
        }

        if ($inboundMessage->direction !== 'inbound') {
            return false;
        }

        if (! app(WhatsAppCloudInboxService::class)->inboundEligibleForOfflineAutoReply($inboundMessage)) {
            return false;
        }

        if (WhatsAppCloudContact::query()
            ->where('wa_id', $inboundMessage->wa_id)
            ->where('is_spam', true)
            ->exists()) {
            return false;
        }

        if ($this->hasLiveSupportAgent()) {
            return false;
        }

        $cooldownHours = (int) config('whatsapp_cloud.offline_auto_reply_cooldown_hours', 12);
        $phoneNumberId = (string) $inboundMessage->phone_number_id;
        $waId = (string) $inboundMessage->wa_id;

        return Cache::add(
            "whatsapp_cloud:offline_auto_reply:{$phoneNumberId}:{$waId}",
            true,
            now()->addHours($cooldownHours),
        );
    }
}