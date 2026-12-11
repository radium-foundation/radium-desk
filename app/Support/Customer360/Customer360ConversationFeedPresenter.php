<?php

namespace App\Support\Customer360;

use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Enums\InteraktMessageDirection;
use App\Models\ExternalCustomerCommunication;
use App\Models\Incident;
use App\Models\InteraktMessage;
use App\Models\Remark;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Models\ZeptomailOutboundEmail;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Services\Integrations\ExternalCustomerCommunicationDeskDuplicateMatcher;
use App\Support\AppDateFormatter;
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
                $preview = trim($subject.' · ZeptoMail · '.$mail->statusLabel());
                $entry = $this->entry(
                    channel: 'Email',
                    occurredAt: $mail->sent_at ?? $mail->created_at,
                    preview: $preview,
                    attribution: null,
                    viewUrl: null,
                );
                if ($mail->isBounce()) {
                    $entry['email_bounced'] = true;
                }

                return $entry;
            })
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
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
