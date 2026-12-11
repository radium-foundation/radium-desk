<?php

namespace App\Services\Inbox;

use App\Broadcasting\ResilientRealtimeBroadcaster;
use App\Events\Dashboard\EmailInboxUpdated;
use App\Events\Dashboard\WhatsAppInboxUpdated;
use App\Models\IncomingEmailMessage;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\Realtime\RealtimeRuntimeConfig;

class InboxLiveBroadcastService
{
    public function __construct(
        private readonly ResilientRealtimeBroadcaster $realtimeBroadcaster,
        private readonly RealtimeRuntimeConfig $realtimeRuntime,
        private readonly EmailInboxService $emailInboxService,
    ) {}

    public function notifyEmailInboxChange(string $type, string $threadKey): void
    {
        if (! $this->emailInboxService->inboxActive() || ! $this->realtimeRuntime->shouldInitializeEcho()) {
            return;
        }

        $threadKey = trim($threadKey);
        if ($threadKey === '') {
            return;
        }

        if (! in_array($type, ['inbound', 'outbound', 'state'], true)) {
            $type = 'state';
        }

        $this->emailInboxService->forgetNeedsReplyCache();
        $this->realtimeBroadcaster->dispatch(new EmailInboxUpdated($type, $threadKey, time()));
    }

    public function notifyEmailInboundStored(IncomingEmailMessage $message): void
    {
        if (! $this->emailInboxService->inboxActive() || $this->emailInboxService->inboxCutoff() === null) {
            return;
        }

        $cutoff = $this->emailInboxService->inboxCutoff();
        if ($cutoff !== null && $message->received_at !== null && $message->received_at->lt($cutoff)) {
            return;
        }

        $this->notifyEmailInboxChange('inbound', $this->emailInboxService->effectiveThreadId($message));
    }

    public function notifyWhatsAppInboxChange(string $type, string $waId): void
    {
        if (! config('whatsapp_cloud.enabled') || ! $this->realtimeRuntime->shouldInitializeEcho()) {
            return;
        }

        $waId = trim($waId);
        if ($waId === '') {
            return;
        }

        if (! in_array($type, ['inbound', 'outbound', 'state'], true)) {
            $type = 'state';
        }

        $this->realtimeBroadcaster->dispatch(new WhatsAppInboxUpdated($type, $waId, time()));
    }
}