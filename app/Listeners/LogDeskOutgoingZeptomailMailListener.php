<?php

namespace App\Listeners;

use App\Services\ZeptoMail\ZeptomailDeskOutboundLogger;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Email;
use Throwable;

final class LogDeskOutgoingZeptomailMailListener
{
    public function __construct(
        private readonly ZeptomailDeskOutboundLogger $deskOutboundLogger,
    ) {}

    public function handle(MessageSent $event): void
    {
        if (! (bool) config('inbound_email.zeptomail.log_desk_mails', true)) {
            return;
        }

        try {
            $message = $event->message;
            if (! $message instanceof Email) {
                return;
            }

            $this->deskOutboundLogger->logSentEmail($message, now());
        } catch (Throwable $exception) {
            Log::warning('[ZeptoMail] Desk outbound log skipped', [
                'message' => $exception->getMessage(),
            ]);
        }
    }
}