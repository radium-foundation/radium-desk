<?php

namespace App\Listeners;

use App\Models\EmailSuppression;
use App\Services\Mail\EmailSuppressionService;
use App\Services\Mail\MailDomainMxGuardService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class PreventSuppressedOutboundMailListener
{
    private const SYSTEM_ALERT_HEADER = 'X-Radium-Desk-System-Mail';

    public function __construct(
        private readonly EmailSuppressionService $emailSuppressionService,
        private readonly MailDomainMxGuardService $mailDomainMxGuardService,
    ) {}

    public function handle(MessageSending $event): bool
    {
        if (! (bool) config('mail.hard_bounce_suppression_enabled', true)) {
            return true;
        }

        $message = $event->message;
        if (! $message instanceof Email) {
            return true;
        }

        if ($this->isSystemAlertMessage($message)) {
            return true;
        }

        $toAddresses = $message->getTo() ?? [];
        if ($toAddresses === []) {
            return true;
        }

        $allowed = [];
        $blocked = [];

        foreach ($toAddresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = $this->emailSuppressionService->normalizeEmail($address->getAddress());
            if ($email === '' || $this->emailSuppressionService->isExemptRecipient($email)) {
                $allowed[] = $address;

                continue;
            }

            $suppression = $this->emailSuppressionService->findActiveSuppression($email);
            if ($suppression === null) {
                $suppression = $this->mailDomainMxGuardService->maybeSuppressDeadDomain($email);
            }

            if ($suppression instanceof EmailSuppression) {
                $this->emailSuppressionService->recordBlock($suppression);
                $blocked[] = [
                    'email' => $email,
                    'reason' => $suppression->reason,
                    'source' => $suppression->source,
                ];

                continue;
            }

            $allowed[] = $address;
        }

        if ($allowed === []) {
            Log::warning('mail.outbound.suppressed', [
                'recipients' => array_column($blocked, 'email'),
                'blocked' => $blocked,
                'subject' => $message->getSubject(),
            ]);

            return false;
        }

        if (count($allowed) < count($toAddresses)) {
            $message->to(...$allowed);
        }

        return true;
    }

    private function isSystemAlertMessage(Email $message): bool
    {
        if ($message->getHeaders()->has(self::SYSTEM_ALERT_HEADER)) {
            return true;
        }

        $subject = (string) $message->getSubject();
        $prefixes = config('mail.suppression.system_alert_subject_prefixes', []);
        if (! is_array($prefixes)) {
            return false;
        }

        foreach ($prefixes as $prefix) {
            if (! is_string($prefix) || $prefix === '') {
                continue;
            }
            if (str_starts_with($subject, $prefix)) {
                return true;
            }
        }

        return false;
    }
}