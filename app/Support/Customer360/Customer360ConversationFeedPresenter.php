<?php

namespace App\Support\Customer360;

use App\Enums\InteraktMessageDirection;
use App\Models\Incident;
use App\Models\InteraktMessage;
use App\Models\Remark;
use App\Models\User;
use App\Services\IncomingEmail\IncomingEmailConversationService;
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

        return InteraktMessage::query()
            ->where('customer_phone', $phone)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(8)
            ->get()
            ->map(function (InteraktMessage $message): array {
                $at = $message->sent_at ?? $message->created_at;
                $incoming = $message->direction === InteraktMessageDirection::Incoming;

                return $this->entry(
                    channel: 'WhatsApp',
                    occurredAt: $at,
                    preview: trim((string) ($message->text ?: $message->template_name ?: 'WhatsApp message')),
                    attribution: $incoming ? 'Customer' : null,
                    viewUrl: null,
                );
            })
            ->filter(fn (array $entry): bool => $entry['occurred_at'] !== null)
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function emailEntries(Incident $incident, User $user): array
    {
        $thread = $this->emailConversations->threadForIncident($incident, $user, ['limit' => 8]);
        $messages = is_array($thread['messages'] ?? null) ? $thread['messages'] : [];
        $entries = [];

        foreach ($messages as $message) {
            if (! is_array($message)) {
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

    private function label(string $iso): string
    {
        try {
            return AppDateFormatter::format(Carbon::parse($iso), 'd M, h:i A');
        } catch (\Throwable) {
            return $iso;
        }
    }
}
