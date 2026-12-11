<?php

namespace App\Services\ZeptoMail;

use App\Models\ZeptomailOutboundEmail;
use App\Support\Customer360\Customer360IncidentResolver;
use Illuminate\Support\Carbon;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

final class ZeptomailDeskOutboundLogger
{
    public function __construct(
        private readonly Customer360IncidentResolver $customer360IncidentResolver,
    ) {}

    public function logSentEmail(Email $email, ?Carbon $sentAt = null): void
    {
        $from = $this->firstAddress($email->getFrom());
        $to = $this->firstAddress($email->getTo());
        if ($to === null || trim($to->getAddress()) === '') {
            return;
        }

        $messageId = $email->getHeaders()->get('Message-ID')?->getBodyAsString();
        $messageId = is_string($messageId) ? trim($messageId, " \t\n\r\0\x0B<>") : null;
        $requestId = $messageId !== null && $messageId !== ''
            ? $messageId
            : sha1(implode('|', [
                strtolower($to->getAddress()),
                (string) $email->getSubject(),
                ($sentAt ?? now())->toIso8601String(),
            ]));

        $row = ZeptomailOutboundEmail::query()->firstOrNew(['request_id' => $requestId]);
        if ($row->exists && $row->event_status !== ZeptomailOutboundEmail::STATUS_SENT) {
            return;
        }

        $row->message_id = $messageId ?: $row->message_id;
        $row->from_email = $from !== null ? strtolower($from->getAddress()) : ($row->from_email ?: 'mail@radiumbox.com');
        $row->from_name = $from?->getName() ?: $row->from_name;
        $row->to_email = strtolower($to->getAddress());
        $row->to_name = $to->getName() ?: $row->to_name;
        $row->subject = (string) $email->getSubject();
        $row->event_status = ZeptomailOutboundEmail::STATUS_SENT;
        $row->sent_at = $sentAt ?? now();

        if ($row->order_id === null || $row->incident_id === null) {
            $order = $this->customer360IncidentResolver->latestOrderForCustomerEmail($row->to_email);
            if ($order !== null) {
                $row->order_id = $order->id;
                $incident = $this->customer360IncidentResolver->incidentForOrderCustomer360($order);
                if ($incident !== null) {
                    $row->incident_id = $incident->id;
                }
            }
        }

        $row->save();
    }

    /**
     * @param  Address[]  $addresses
     */
    private function firstAddress(array $addresses): ?Address
    {
        return $addresses[0] ?? null;
    }
}