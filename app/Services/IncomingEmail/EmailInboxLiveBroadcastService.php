<?php

namespace App\Services\IncomingEmail;

use App\Models\IncomingEmailMessage;
use App\Services\Inbox\InboxLiveBroadcastService;

/**
 * @deprecated Prefer {@see InboxLiveBroadcastService} — kept for ingest call sites.
 */
class EmailInboxLiveBroadcastService
{
    public function __construct(
        private readonly InboxLiveBroadcastService $inboxLiveBroadcast,
    ) {}

    public function notifyIncomingMessageStored(IncomingEmailMessage $message): void
    {
        $this->inboxLiveBroadcast->notifyEmailInboundStored($message);
    }
}