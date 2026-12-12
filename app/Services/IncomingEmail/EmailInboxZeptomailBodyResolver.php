<?php

namespace App\Services\IncomingEmail;

use App\Models\OutgoingEmailMessage;
use App\Models\ZeptomailOutboundEmail;
use Illuminate\Support\Carbon;

class EmailInboxZeptomailBodyResolver
{
    public function __construct(
        private readonly EmailInboxMessageHtmlService $messageHtmlService,
    ) {}

    /**
     * @return array{has_body: bool, body_text: string}
     */
    public function resolve(ZeptomailOutboundEmail $mail): array
    {
        $fromPayload = $this->bodyFromRawPayload($mail->raw_payload);
        if ($fromPayload !== null) {
            return [
                'has_body' => true,
                'body_text' => $fromPayload,
            ];
        }

        $fromOutgoing = $this->bodyFromOutgoingEmailMessage($mail);
        if ($fromOutgoing !== null) {
            return [
                'has_body' => true,
                'body_text' => $fromOutgoing,
            ];
        }

        return [
            'has_body' => false,
            'body_text' => '',
        ];
    }

    /**
     * @param  mixed  $rawPayload
     */
    private function bodyFromRawPayload(mixed $rawPayload): ?string
    {
        if (! is_array($rawPayload)) {
            return null;
        }

        $bodyText = $rawPayload['body_text'] ?? null;
        if (is_string($bodyText) && trim($bodyText) !== '') {
            return trim($bodyText);
        }

        $bodyHtml = $rawPayload['body_html'] ?? null;
        if (! is_string($bodyHtml) || trim($bodyHtml) === '') {
            return null;
        }

        $plain = $this->messageHtmlService->htmlToPlainText($bodyHtml);

        return $plain !== null && $plain !== '' ? $plain : null;
    }

    private function bodyFromOutgoingEmailMessage(ZeptomailOutboundEmail $mail): ?string
    {
        $identifiers = array_values(array_filter([
            is_string($mail->message_id) ? trim($mail->message_id) : null,
            is_string($mail->request_id) ? trim($mail->request_id) : null,
        ]));

        if ($identifiers !== []) {
            $byProvider = OutgoingEmailMessage::query()
                ->where(function ($query) use ($identifiers): void {
                    foreach ($identifiers as $id) {
                        $query->orWhere('provider_message_id', $id)
                            ->orWhere('rfc_message_id', $id);
                    }
                })
                ->orderByDesc('sent_at')
                ->orderByDesc('id')
                ->first();

            $text = $this->plainFromOutgoing($byProvider);
            if ($text !== null) {
                return $text;
            }
        }

        $sentAt = $mail->sent_at;
        if (! $sentAt instanceof Carbon) {
            return null;
        }

        $toEmail = strtolower(trim((string) $mail->to_email));
        $subject = trim((string) $mail->subject);
        if ($toEmail === '' || $subject === '') {
            return null;
        }

        $windowStart = $sentAt->copy()->subMinutes(5);
        $windowEnd = $sentAt->copy()->addMinutes(5);

        $fallback = OutgoingEmailMessage::query()
            ->where('to_email', $toEmail)
            ->where('subject', $subject)
            ->whereBetween('sent_at', [$windowStart, $windowEnd])
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        return $this->plainFromOutgoing($fallback);
    }

    private function plainFromOutgoing(?OutgoingEmailMessage $message): ?string
    {
        if ($message === null) {
            return null;
        }

        if (filled($message->body_text)) {
            return trim((string) $message->body_text);
        }

        if (filled($message->body_html)) {
            $plain = $this->messageHtmlService->htmlToPlainText((string) $message->body_html);

            return $plain !== null && $plain !== '' ? $plain : null;
        }

        return null;
    }
}