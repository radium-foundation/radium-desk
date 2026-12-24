<?php

namespace App\Services\ZeptoMail;

use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\Mail\EmailSuppressionService;
use App\Support\Customer360\Customer360IncidentResolver;
use Illuminate\Support\Carbon;

final class ZeptomailWebhookProcessorService
{
    public function __construct(
        private readonly Customer360IncidentResolver $customer360IncidentResolver,
        private readonly EmailInboxService $emailInboxService,
        private readonly EmailSuppressionService $emailSuppressionService,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function process(array $payload): void
    {
        $eventNames = $this->normalizeEventNames($payload['event_name'] ?? null);
        if ($eventNames === []) {
            return;
        }

        $status = $this->mapEventStatus($eventNames);
        if ($status === null) {
            return;
        }

        $messages = $payload['event_message'] ?? [];
        if (! is_array($messages)) {
            return;
        }

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            $this->upsertFromEventMessage($message, $status, $payload);
        }
    }

    /**
     * @param  array<string, mixed>  $message
     * @param  array<string, mixed>  $rawPayload
     */
    private function upsertFromEventMessage(array $message, string $status, array $rawPayload): void
    {
        $emailInfo = is_array($message['email_info'] ?? null) ? $message['email_info'] : [];
        $requestId = $this->firstNonEmptyString([
            $message['request_id'] ?? null,
            $emailInfo['email_reference'] ?? null,
        ]);

        if ($requestId === null) {
            return;
        }

        $from = $this->addressParts($emailInfo['from'] ?? null);
        $to = $this->resolveRecipient($emailInfo, $message, $status);
        if ($to['email'] === '') {
            return;
        }

        $processedAt = $this->parseTime(
            $emailInfo['processed_time'] ?? null,
            $this->bounceTime($message),
        );

        $row = ZeptomailOutboundEmail::query()->firstOrNew(['request_id' => $requestId]);
        if (! $row->exists) {
            $row->event_status = ZeptomailOutboundEmail::STATUS_SENT;
        }

        $row->message_id = $this->firstNonEmptyString([
            $row->message_id,
            $emailInfo['email_reference'] ?? null,
        ]);
        $row->from_email = $from['email'] !== '' ? $from['email'] : ($row->from_email ?: 'unknown@unknown');
        $row->from_name = $from['name'] ?: $row->from_name;
        $row->to_email = strtolower($to['email']);
        $row->to_name = $to['name'] ?: $row->to_name;
        $row->subject = $this->firstNonEmptyString([$emailInfo['subject'] ?? null, $row->subject]);

        if ($row->sent_at === null && $processedAt !== null) {
            $row->sent_at = $processedAt;
        }

        $this->applyStatusTransition($row, $status, $message, $processedAt);
        $preservedBodyText = is_array($row->raw_payload) ? ($row->raw_payload['body_text'] ?? null) : null;
        $row->raw_payload = $rawPayload;
        if (is_string($preservedBodyText) && trim($preservedBodyText) !== '' && is_array($row->raw_payload)) {
            $merged = $row->raw_payload;
            $merged['body_text'] = $preservedBodyText;
            $row->raw_payload = $merged;
        }

        if ($row->order_id === null || $row->incident_id === null) {
            $this->attachCustomerLinks($row);
        }

        $row->save();

        if ($status === ZeptomailOutboundEmail::STATUS_HARD_BOUNCE) {
            $this->emailSuppressionService->recordHardBounceFromWebhook(
                $row->to_email,
                $row->bounce_reason,
                $row->bounced_at,
            );
        }

        if ($status === ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE) {
            $this->emailSuppressionService->recordSoftBounceMailboxFullFromWebhook(
                $row->to_email,
                $row->bounce_reason,
                $row->bounced_at,
            );
        }

        if (in_array($status, [
            ZeptomailOutboundEmail::STATUS_DELIVERED,
            ZeptomailOutboundEmail::STATUS_OPENED,
        ], true)) {
            $this->emailSuppressionService->releaseTemporarySoftBounceIfActive($row->to_email);
        }

        $this->emailInboxService->forgetNeedsReplyCache();
    }

    private function applyStatusTransition(
        ZeptomailOutboundEmail $row,
        string $incomingStatus,
        array $message,
        ?Carbon $processedAt,
    ): void {
        if ($this->isBounceStatus($incomingStatus)) {
            $row->event_status = $incomingStatus;
            $row->bounced_at = $processedAt ?? now();
            $row->bounce_reason = $this->bounceReason($message) ?? $row->bounce_reason;

            return;
        }

        if ($incomingStatus === ZeptomailOutboundEmail::STATUS_OPENED) {
            if (! $row->isBounce()) {
                $row->event_status = ZeptomailOutboundEmail::STATUS_OPENED;
                $row->opened_at = $processedAt ?? now();
            }

            return;
        }

        if ($incomingStatus === ZeptomailOutboundEmail::STATUS_DELIVERED) {
            if ($row->isBounce()) {
                return;
            }
            if ($row->event_status !== ZeptomailOutboundEmail::STATUS_OPENED) {
                $row->event_status = ZeptomailOutboundEmail::STATUS_DELIVERED;
            }
            $row->delivered_at = $processedAt ?? now();
        }
    }

    private function attachCustomerLinks(ZeptomailOutboundEmail $row): void
    {
        $order = $this->customer360IncidentResolver->latestOrderForCustomerEmail($row->to_email);
        if ($order === null) {
            return;
        }

        $row->order_id = $order->id;
        $incident = $this->customer360IncidentResolver->incidentForOrderCustomer360($order);
        if ($incident !== null) {
            $row->incident_id = $incident->id;
        }
    }

    /**
     * @param  array<string, mixed>  $emailInfo
     * @param  array<string, mixed>  $message
     * @return array{email: string, name: ?string}
     */
    private function resolveRecipient(array $emailInfo, array $message, string $status): array
    {
        if ($this->isBounceStatus($status)) {
            $bounced = $this->bouncedRecipient($message);
            if ($bounced !== '') {
                return ['email' => $bounced, 'name' => null];
            }
        }

        $toList = $emailInfo['to'] ?? [];
        if (! is_array($toList)) {
            return ['email' => '', 'name' => null];
        }

        foreach ($toList as $item) {
            if (! is_array($item)) {
                continue;
            }

            $address = $item['email_address'] ?? $item;
            $parts = $this->addressParts($address);
            if ($parts['email'] !== '') {
                return $parts;
            }
        }

        return ['email' => '', 'name' => null];
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function bounceReason(array $message): ?string
    {
        $eventData = $message['event_data'] ?? [];
        if (! is_array($eventData)) {
            return null;
        }

        foreach ($eventData as $block) {
            if (! is_array($block)) {
                continue;
            }
            $details = $block['details'] ?? null;
            if (! is_array($details)) {
                continue;
            }
            foreach ($details as $detail) {
                if (! is_array($detail)) {
                    continue;
                }
                $reason = trim((string) ($detail['reason'] ?? ''));
                $diagnostic = trim((string) ($detail['diagnostic_message'] ?? ''));
                $combined = trim($reason.($diagnostic !== '' ? ': '.$diagnostic : ''));
                if ($combined !== '') {
                    return $combined;
                }
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function bouncedRecipient(array $message): string
    {
        $eventData = $message['event_data'] ?? [];
        if (! is_array($eventData)) {
            return '';
        }

        foreach ($eventData as $block) {
            if (! is_array($block)) {
                continue;
            }
            $details = $block['details'] ?? null;
            if (! is_array($details)) {
                continue;
            }
            foreach ($details as $detail) {
                if (! is_array($detail)) {
                    continue;
                }
                $email = strtolower(trim((string) ($detail['bounced_recipient'] ?? '')));
                if ($email !== '') {
                    return $email;
                }
            }
        }

        return '';
    }

    /**
     * @param  array<string, mixed>  $message
     */
    private function bounceTime(array $message): ?string
    {
        $eventData = $message['event_data'] ?? [];
        if (! is_array($eventData)) {
            return null;
        }

        foreach ($eventData as $block) {
            if (! is_array($block)) {
                continue;
            }
            $details = $block['details'] ?? null;
            if (! is_array($details)) {
                continue;
            }
            foreach ($details as $detail) {
                if (! is_array($detail)) {
                    continue;
                }
                $time = $detail['time'] ?? null;
                if (is_string($time) && $time !== '') {
                    return $time;
                }
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function normalizeEventNames(mixed $eventName): array
    {
        if (is_string($eventName) && $eventName !== '') {
            return [strtolower($eventName)];
        }

        if (! is_array($eventName)) {
            return [];
        }

        $normalized = [];
        foreach ($eventName as $name) {
            if (is_string($name) && $name !== '') {
                $normalized[] = strtolower($name);
            }
        }

        return $normalized;
    }

    /**
     * @param  list<string>  $eventNames
     */
    private function mapEventStatus(array $eventNames): ?string
    {
        foreach ($eventNames as $name) {
            if (in_array($name, ['hardbounce', 'hard_bounce'], true)) {
                return ZeptomailOutboundEmail::STATUS_HARD_BOUNCE;
            }
        }
        foreach ($eventNames as $name) {
            if (in_array($name, ['softbounce', 'soft_bounce'], true)) {
                return ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE;
            }
        }
        foreach ($eventNames as $name) {
            if (in_array($name, ['email_open', 'email_link_click', 'open', 'click'], true)) {
                return ZeptomailOutboundEmail::STATUS_OPENED;
            }
        }
        foreach ($eventNames as $name) {
            if (in_array($name, ['email_sent', 'delivered'], true)) {
                return ZeptomailOutboundEmail::STATUS_DELIVERED;
            }
        }

        return null;
    }

    private function isBounceStatus(string $status): bool
    {
        return in_array($status, [
            ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE,
            ZeptomailOutboundEmail::STATUS_HARD_BOUNCE,
        ], true);
    }

    /**
     * @return array{email: string, name: ?string}
     */
    private function addressParts(mixed $address): array
    {
        if (! is_array($address)) {
            return ['email' => '', 'name' => null];
        }

        $email = strtolower(trim((string) ($address['address'] ?? '')));
        $name = trim((string) ($address['name'] ?? ''));

        return [
            'email' => $email,
            'name' => $name !== '' ? $name : null,
        ];
    }

  /**
     * @param  list<mixed>  $candidates
     */
    private function firstNonEmptyString(array $candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }
            $trimmed = trim($candidate);
            if ($trimmed !== '') {
                return $trimmed;
            }
        }

        return null;
    }

    private function parseTime(mixed ...$candidates): ?Carbon
    {
        foreach ($candidates as $candidate) {
            if (! is_string($candidate) || trim($candidate) === '') {
                continue;
            }
            try {
                return Carbon::parse($candidate);
            } catch (\Throwable) {
                continue;
            }
        }

        return null;
    }
}