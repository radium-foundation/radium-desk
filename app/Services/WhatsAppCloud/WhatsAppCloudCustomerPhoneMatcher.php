<?php

namespace App\Services\WhatsAppCloud;

use App\Models\WhatsAppCloudMessage;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

class WhatsAppCloudCustomerPhoneMatcher
{
    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    /**
     * @return list<string>
     */
    public function matchVariants(string $phone): array
    {
        $trimmed = trim($phone);
        if ($trimmed === '') {
            return [];
        }

        $normalized = $this->phoneNormalizer->customerPhoneFromWaId($trimmed);
        $e164 = $this->phoneNormalizer->toE164Digits($trimmed);
        $digits = $this->phoneNormalizer->normalizeWaId($trimmed);

        return array_values(array_unique(array_filter(
            [$trimmed, $normalized, $e164, $digits],
            static fn (string $value): bool => $value !== '',
        )));
    }

    public function hasCloudThread(string $phone): bool
    {
        if ($phone === '') {
            return false;
        }

        return $this->messagesQueryForPhone($phone)->exists();
    }

    public function messagesQueryForPhone(string $phone): Builder
    {
        $variants = $this->matchVariants($phone);

        return WhatsAppCloudMessage::query()->where(function (Builder $query) use ($variants): void {
            $query->whereIn('customer_phone', $variants)
                ->orWhereIn('wa_id', $variants);
        });
    }

    public function resolveWaId(string $phone): string
    {
        $variants = $this->matchVariants($phone);
        if ($variants === []) {
            return '';
        }

        $fromMessage = $this->messagesQueryForPhone($phone)
            ->orderByDesc('id')
            ->value('wa_id');

        if (is_string($fromMessage) && $fromMessage !== '') {
            return $this->phoneNormalizer->normalizeWaId($fromMessage);
        }

        return $this->phoneNormalizer->toE164Digits($phone);
    }

    public function inboxUrlForPhone(string $phone): ?string
    {
        if (! config('whatsapp_cloud.enabled')) {
            return null;
        }

        $waId = $this->resolveWaId($phone);
        if ($waId === '') {
            return null;
        }

        return route('whatsapp-cloud.inbox', ['wa_id' => $waId]);
    }

    public function latestCloudAt(string $phone, string $direction): ?CarbonInterface
    {
        if ($phone === '' || ! in_array($direction, ['inbound', 'outbound'], true)) {
            return null;
        }

        /** @var WhatsAppCloudMessage|null $message */
        $message = $this->messagesQueryForPhone($phone)
            ->where('direction', $direction)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first(['sent_at', 'created_at']);

        if ($message === null) {
            return null;
        }

        return $message->sent_at ?? $message->created_at;
    }

    /**
     * @return null|array{
     *     messages_exchanged_count: int,
     *     last_activity_at: CarbonInterface,
     *     last_direction: string,
     *     last_body: string|null,
     *     wa_id: string,
     * }
     */
    public function activitySummary(string $phone): ?array
    {
        if ($phone === '') {
            return null;
        }

        /** @var WhatsAppCloudMessage|null $latest */
        $latest = $this->messagesQueryForPhone($phone)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first();

        if ($latest === null) {
            return null;
        }

        $count = (int) $this->messagesQueryForPhone($phone)->count();

        return [
            'messages_exchanged_count' => $count,
            'last_activity_at' => $latest->sent_at ?? $latest->created_at,
            'last_direction' => (string) $latest->direction,
            'last_body' => filled($latest->body) ? (string) $latest->body : null,
            'wa_id' => $this->phoneNormalizer->normalizeWaId((string) $latest->wa_id),
        ];
    }

    public function conversationFeedMessages(string $phone, int $limit = 8): Builder
    {
        return $this->messagesQueryForPhone($phone)
            ->where(function (Builder $query): void {
                $query->where('direction', 'inbound')
                    ->orWhere(function (Builder $outbound): void {
                        $outbound->where('direction', 'outbound')
                            ->where('is_auto_reply', false);
                    });
            })
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit($limit);
    }
}