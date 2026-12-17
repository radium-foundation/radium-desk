<?php

namespace App\Support\Customer360;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Enums\InteraktMessageDirection;
use App\Enums\WhatsAppTemplateDispatchStatus;
use App\Models\ExternalCustomerCommunication;
use App\Models\Incident;
use App\Models\InteraktMessage;
use App\Models\Remark;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Models\ZeptomailOutboundEmail;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Services\Integrations\ExternalCustomerCommunicationDeskDuplicateMatcher;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Support\AppDateFormatter;
use App\Support\Timeline\TimelineCommunicationTitleMapper;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Read-only preview of messages already stored for this case.
 * Does not send, audit, or change conversation state.
 */
final class Customer360ConversationFeedPresenter
{
    public const PREVIEW_LIMIT = 4;

    public function __construct(
        private readonly IncomingEmailConversationService $emailConversations,
        private readonly ?ExternalCustomerCommunicationDeskDuplicateMatcher $externalCommunications,
        private readonly WhatsAppCloudCustomerPhoneMatcher $whatsAppCloudPhoneMatcher,
    ) {}

    /**
     * @return array{entries: list<array<string, mixed>>, preview_limit: int}
     */
    public function forIncident(Incident $incident, ?User $user): array
    {
        $incident->loadMissing('order');
        $entries = [];

        foreach ($this->whatsappEntries($incident) as $entry) {
            $entries[] = $entry;
        }

        foreach ($this->whatsappDispatchEntries($incident) as $entry) {
            $entries[] = $entry;
        }

        $entries = $this->dedupeWhatsappDispatches($entries);

        if ($user instanceof User) {
            foreach ($this->emailEntries($incident, $user) as $entry) {
                $entries[] = $entry;
            }
            foreach ($this->zeptomailEmailEntries($incident) as $entry) {
                $entries[] = $entry;
            }
        }

        foreach ($this->externalEntries($incident) as $entry) {
            $entries[] = $entry;
        }

        foreach ($this->noteEntries($incident) as $entry) {
            $entries[] = $entry;
        }

        return $this->present($entries);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return array{entries: list<array<string, mixed>>, preview_limit: int}
     */
    public function present(array $entries): array
    {
        $entries = $this->mergeEmailDeliveryRecords($entries);

        usort($entries, function (array $left, array $right): int {
            $leftAt = (string) ($left['occurred_at'] ?? '');
            $rightAt = (string) ($right['occurred_at'] ?? '');

            return strcmp($rightAt, $leftAt);
        });

        $entries = array_map(function (array $entry): array {
            $entry['preview'] = $this->readablePreview((string) ($entry['preview'] ?? ''));

            return $entry;
        }, $entries);

        return [
            'entries' => array_values($entries),
            'preview_limit' => self::PREVIEW_LIMIT,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function whatsappEntries(Incident $incident): array
    {
        $phone = trim((string) ($incident->order?->customer_phone ?? ''));
        if ($phone === '') {
            return [];
        }

        $entries = [];

        foreach ($this->whatsAppCloudPhoneMatcher->conversationFeedMessages($phone, 8)->get() as $message) {
            $entries[] = $this->cloudWhatsappEntry($message);
        }

        foreach (InteraktMessage::query()
            ->where('customer_phone', $phone)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(8)
            ->get() as $message) {
            $entries[] = $this->interaktWhatsappEntry($message);
        }

        usort($entries, function (array $left, array $right): int {
            return strcmp((string) ($right['occurred_at'] ?? ''), (string) ($left['occurred_at'] ?? ''));
        });

        return array_values(array_slice(
            array_filter($entries, fn (array $entry): bool => $entry['occurred_at'] !== null),
            0,
            8,
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function cloudWhatsappEntry(WhatsAppCloudMessage $message): array
    {
        $at = $message->sent_at ?? $message->created_at;
        $incoming = $message->direction === 'inbound';
        $preview = trim((string) ($message->body ?? ''));
        if ($preview === '') {
            $preview = match ($message->message_type) {
                'image' => '[Photo]',
                'video' => '[Video]',
                'audio' => '[Audio]',
                'document' => '[Document]',
                default => 'WhatsApp message',
            };
        }

        return $this->entry(
            channel: 'WhatsApp',
            occurredAt: $at,
            preview: $preview,
            attribution: $incoming ? 'Customer' : null,
            viewUrl: null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function interaktWhatsappEntry(InteraktMessage $message): array
    {
        $at = $message->sent_at ?? $message->created_at;
        $incoming = $message->direction === InteraktMessageDirection::Incoming;

        return $this->entry(
            channel: 'WhatsApp',
            occurredAt: $at,
            preview: trim((string) ($message->text ?: $message->template_name ?: 'WhatsApp message')),
            attribution: $incoming ? 'Customer' : null,
            viewUrl: null,
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zeptomailEmailEntries(Incident $incident): array
    {
        return ZeptomailOutboundEmail::query()
            ->where(function ($query) use ($incident): void {
                $query->where('incident_id', $incident->id);
                if ($incident->order_id !== null) {
                    $query->orWhere('order_id', $incident->order_id);
                }
            })
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(function (ZeptomailOutboundEmail $mail): array {
                $subject = trim((string) ($mail->subject ?? ''));
                $entry = $this->entry(
                    channel: 'Email',
                    occurredAt: $mail->sent_at ?? $mail->created_at,
                    preview: $subject !== '' ? $subject : 'Email',
                    attribution: null,
                    viewUrl: null,
                );
                $entry['purpose'] = $subject !== '' ? $subject : 'Email';
                $entry['status'] = $this->zeptomailStatus($mail);
                $entry['delivery_record'] = true;
                if ($mail->isBounce()) {
                    $entry['email_bounced'] = true;
                }

                return $entry;
            })
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function whatsappDispatchEntries(Incident $incident): array
    {
        return WhatsAppTemplateDispatch::query()
            ->where(function ($query) use ($incident): void {
                $query->where('incident_id', $incident->id);
                if ($incident->order_id !== null) {
                    $query->orWhere('order_id', $incident->order_id);
                }
            })
            ->whereIn('status', [
                WhatsAppTemplateDispatchStatus::Sent,
                WhatsAppTemplateDispatchStatus::Failed,
            ])
            ->orderByDesc('dispatched_at')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(function (WhatsAppTemplateDispatch $dispatch): array {
                $purpose = $this->whatsappDispatchPurpose($dispatch);
                $entry = $this->entry(
                    channel: 'WhatsApp',
                    occurredAt: $dispatch->dispatched_at ?? $dispatch->created_at,
                    preview: $purpose,
                    attribution: null,
                    viewUrl: null,
                );
                $entry['purpose'] = $purpose;
                $entry['status'] = $dispatch->status === WhatsAppTemplateDispatchStatus::Failed ? 'failed' : 'sent';
                $entry['whatsapp_dispatch'] = true;

                return $entry;
            })
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
    }

    private function whatsappDispatchPurpose(WhatsAppTemplateDispatch $dispatch): string
    {
        $display = trim((string) $dispatch->template_display_name);
        if ($display !== '') {
            return $display;
        }

        $key = trim((string) $dispatch->template_key);
        if ($key !== '') {
            return TimelineCommunicationTitleMapper::titleFor($key);
        }

        $name = trim((string) $dispatch->template_name);

        return $name !== '' ? $name : 'WhatsApp message';
    }

    /**
     * Header status comes from template dispatches. Keep that send in the rows
     * unless a WhatsApp message with the same subject is already listed.
     *
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function dedupeWhatsappDispatches(array $entries): array
    {
        $messages = array_values(array_filter(
            $entries,
            fn (array $entry): bool => ($entry['channel'] ?? '') === 'WhatsApp'
                && ($entry['whatsapp_dispatch'] ?? false) !== true,
        ));

        $kept = [];
        foreach ($entries as $entry) {
            if (($entry['whatsapp_dispatch'] ?? false) !== true) {
                $kept[] = $entry;

                continue;
            }

            if ($this->whatsappDispatchAlreadyShown($messages, $entry)) {
                continue;
            }

            $kept[] = $entry;
        }

        return $kept;
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @param  array<string, mixed>  $dispatch
     */
    private function whatsappDispatchAlreadyShown(array $messages, array $dispatch): bool
    {
        $purpose = trim((string) ($dispatch['purpose'] ?? $dispatch['preview'] ?? ''));
        $dispatchAt = $this->timestamp($dispatch['occurred_at'] ?? null);
        if ($purpose === '' || $dispatchAt === null) {
            return false;
        }

        foreach ($messages as $message) {
            $messageAt = $this->timestamp($message['occurred_at'] ?? null);
            if ($messageAt === null || abs($messageAt - $dispatchAt) > 300) {
                continue;
            }

            $preview = trim((string) ($message['preview'] ?? ''));
            $messagePurpose = trim((string) ($message['purpose'] ?? ''));
            if ($this->sameWhatsappSubject($purpose, $preview) || $this->sameWhatsappSubject($purpose, $messagePurpose)) {
                return true;
            }
        }

        return false;
    }

    private function sameWhatsappSubject(string $left, string $right): bool
    {
        $normalize = function (string $value): string {
            $value = strtolower(str_replace(['_', '-'], ' ', $value));
            $value = preg_replace('/\bsent\b/', '', $value) ?? $value;

            return trim(preg_replace('/\s+/', ' ', $value) ?? $value);
        };

        $left = $normalize($left);
        $right = $normalize($right);
        if ($left === '' || $right === '') {
            return false;
        }

        return $left === $right || str_contains($left, $right) || str_contains($right, $left);
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @return list<array<string, mixed>>
     */
    private function mergeEmailDeliveryRecords(array $entries): array
    {
        $content = [];
        $deliveries = [];
        foreach ($entries as $entry) {
            if (($entry['delivery_record'] ?? false) === true) {
                $deliveries[] = $entry;

                continue;
            }

            $content[] = $entry;
        }

        foreach ($deliveries as $delivery) {
            $index = $this->matchingEmailIndex($content, $delivery);
            if ($index === null) {
                $content[] = $delivery;

                continue;
            }

            $content[$index]['status'] = $delivery['status'] ?? ($content[$index]['status'] ?? null);
            if (($delivery['email_bounced'] ?? false) === true) {
                $content[$index]['email_bounced'] = true;
            }
        }

        return $content;
    }

    /**
     * @param  list<array<string, mixed>>  $entries
     * @param  array<string, mixed>  $delivery
     */
    private function matchingEmailIndex(array $entries, array $delivery): ?int
    {
        $subject = $this->emailSubjectKey($delivery);
        $deliveryAt = $this->timestamp($delivery['occurred_at'] ?? null);
        if ($subject === '' || $deliveryAt === null) {
            return null;
        }

        $best = null;
        $bestDelta = null;
        foreach ($entries as $index => $entry) {
            if (($entry['channel'] ?? '') !== 'Email') {
                continue;
            }

            if ($this->emailSubjectKey($entry) !== $subject) {
                continue;
            }

            $at = $this->timestamp($entry['occurred_at'] ?? null);
            if ($at === null) {
                continue;
            }

            $delta = abs($at - $deliveryAt);
            if ($delta > 300) {
                continue;
            }

            if ($bestDelta === null || $delta < $bestDelta) {
                $best = $index;
                $bestDelta = $delta;
            }
        }

        return $best;
    }

    /**
     * @param  array<string, mixed>  $entry
     */
    private function emailSubjectKey(array $entry): string
    {
        $subject = trim((string) ($entry['purpose'] ?? ''));
        if ($subject === '') {
            $subject = trim((string) ($entry['preview'] ?? ''));
        }

        $subject = preg_replace('/\s*·\s*ZeptoMail\s*·.*$/i', '', $subject) ?? $subject;
        $subject = strtolower(trim($subject));

        return preg_replace('/\s+/', ' ', $subject) ?? $subject;
    }

    private function timestamp(mixed $value): ?int
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->getTimestamp();
        }

        if (! is_string($value) || $value === '') {
            return null;
        }

        $timestamp = strtotime($value);

        return $timestamp === false ? null : $timestamp;
    }

    private function zeptomailStatus(ZeptomailOutboundEmail $mail): string
    {
        return match ($mail->event_status) {
            ZeptomailOutboundEmail::STATUS_DELIVERED => 'delivered',
            ZeptomailOutboundEmail::STATUS_OPENED => 'opened',
            ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE,
            ZeptomailOutboundEmail::STATUS_HARD_BOUNCE => 'bounced',
            ZeptomailOutboundEmail::STATUS_FAILED => 'failed',
            default => 'sent',
        };
    }

    private function emailEntries(Incident $incident, User $user): array
    {
        $thread = $this->emailConversations->threadForIncident($incident, $user, ['limit' => 8]);
        $messages = is_array($thread['messages'] ?? null) ? $thread['messages'] : [];
        $entries = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
                continue;
            }

            if (($message['direction'] ?? '') === 'zeptomail') {
                continue;
            }

            // Storefront mail is already rendered by externalEntries, with source and status.
            if ($this->externalCommunications !== null && ($message['direction'] ?? '') === 'automated') {
                continue;
            }

            $incoming = ($message['direction'] ?? '') === 'inbound';
            $entries[] = $this->entry(
                channel: 'Email',
                occurredAt: $message['occurred_at'] ?? null,
                preview: trim((string) ($message['subject'] ?: $message['preview'] ?: 'Email')),
                attribution: $incoming ? 'Customer' : null,
                viewUrl: null,
            );
        }

        return array_values(array_filter(
            $entries,
            fn (array $entry): bool => $entry['occurred_at'] !== null,
        ));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function externalEntries(Incident $incident): array
    {
        if ($this->externalCommunications === null || $incident->order === null) {
            return [];
        }

        return $this->externalCommunications->visibleRows($incident->order)
            ->map(fn (ExternalCustomerCommunication $row): array => $this->externalEntry($row))
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function externalEntry(ExternalCustomerCommunication $row): array
    {
        $subject = trim($row->subject_or_template);
        $preview = trim((string) ($row->preview ?: $subject));
        $failed = $row->status === ExternalCustomerCommunicationStatus::Failed;
        $subjectLabel = $row->channel === ExternalCustomerCommunicationChannel::WhatsApp
            ? 'Template'
            : 'Subject';

        $details = [
            ['label' => 'Recipient', 'value' => trim($row->recipient)],
            ['label' => $subjectLabel, 'value' => $subject],
            ['label' => 'Status', 'value' => $failed ? 'Failed' : 'Sent'],
        ];

        if ($failed && filled($row->failure_reason)) {
            $details[] = ['label' => 'Failure reason', 'value' => trim((string) $row->failure_reason)];
        }

        $details[] = ['label' => 'Source', 'value' => $row->source_site->value];
        $details[] = ['label' => 'Event', 'value' => trim($row->event_type)];

        $entry = $this->entry(
            channel: $row->channel->label(),
            occurredAt: $row->sent_at ?? $row->created_at,
            preview: $preview !== '' ? $preview : $row->channel->label(),
            attribution: null,
            viewUrl: null,
        );
        $entry['purpose'] = $subject !== '' ? $subject : $row->channel->label();
        $entry['source'] = $row->source_site->value;
        $entry['status'] = $row->status->value;
        if (filled($entry['preview'] ?? null)) {
            $details[] = ['label' => 'Preview', 'value' => (string) $entry['preview']];
        }
        $entry['details'] = $details;

        return $entry;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function noteEntries(Incident $incident): array
    {
        return Remark::query()
            ->with('user')
            ->where('remarkable_type', $incident->getMorphClass())
            ->where('remarkable_id', $incident->id)
            ->orderByDesc('created_at')
            ->limit(8)
            ->get()
            ->map(function (Remark $remark): array {
                $name = Customer360AgentNamePresenter::displayFirstName(
                    $remark->user?->name,
                    $remark->user?->first_name,
                );

                return $this->entry(
                    channel: 'Note',
                    occurredAt: $remark->created_at,
                    preview: trim((string) $remark->body) !== '' ? trim((string) $remark->body) : 'Note',
                    attribution: $name,
                    viewUrl: null,
                );
            })
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function entry(
        string $channel,
        mixed $occurredAt,
        string $preview,
        ?string $attribution,
        ?string $viewUrl,
    ): array {
        $iso = $this->iso($occurredAt);

        return [
            'channel' => $channel,
            'occurred_at' => $iso,
            'timestamp_label' => $iso === null ? null : $this->label($iso),
            'preview' => $this->readablePreview($preview),
            'attribution' => filled($attribution) ? $attribution : null,
            'view_url' => $viewUrl,
            'time_short' => $iso === null ? null : $this->shortTime($iso),
        ];
    }

    private function iso(mixed $value): ?string
    {
        if ($value instanceof \DateTimeInterface) {
            return CarbonImmutable::instance($value)->toIso8601String();
        }

        if (is_string($value) && $value !== '') {
            return $value;
        }

        return null;
    }

    private function readablePreview(string $preview): string
    {
        $readable = preg_replace('/\{\{\s*\d+\s*\}\}/', '…', $preview) ?? $preview;
        $readable = preg_replace('/[ \t]{2,}/', ' ', $readable) ?? $readable;

        return trim($readable);
    }

    private function shortTime(string $iso): ?string
    {
        try {
            return AppDateFormatter::format(Carbon::parse($iso), 'h:i A');
        } catch (\Throwable) {
            return null;
        }
    }

    private function label(string $iso): string
    {
        try {
            return AppDateFormatter::format(Carbon::parse($iso), 'd M, h:i A');
        } catch (\Throwable) {
            return $iso;
        }
    }
}
