<?php

namespace App\Services\Inbox;

use App\Models\OutgoingEmailMessage;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InboxAcknowledgmentDetector
{
    /** @var null|Collection<string, list<string>> */
    private ?Collection $preloadedWhatsAppHumanOutboundAtByWaId = null;
    /** @var list<string> */
    private const CLOSING_EMOJIS = [
        '👍', '👍🏻', '👍🏼', '👍🏽', '👍🏾', '👍🏿',
        '👌', '🙏', '✅', '🤝', '😊', '🙂',
    ];

    /** @var list<string> */
    private const CLOSING_PHRASES = [
        'ok',
        'okay',
        'k',
        'kk',
        'thanks',
        'thank you',
        'thx',
        'tq',
        'ty',
        'done',
        'ji',
        'haan',
        'noted',
        'great',
        'got it',
        'fine',
        'good',
        'welcome',
        'dhanyawad',
        'shukriya',
        'theek hai',
        'thik hai',
        'ok sir',
        'okay sir',
        'thank you sir',
        'thanks sir',
    ];

    public function isClosingAckBody(string $body): bool
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return false;
        }

        if (in_array($trimmed, self::CLOSING_EMOJIS, true)) {
            return true;
        }

        $normalized = $this->normalizeAckBody($trimmed);

        return $normalized !== '' && in_array($normalized, self::CLOSING_PHRASES, true);
    }

    public function isWhatsAppClosingAck(WhatsAppCloudMessage $latestMessage, ?Carbon $lastInboundAt = null): bool
    {
        if ($latestMessage->direction !== 'inbound') {
            return false;
        }

        $inboundAt = $lastInboundAt ?? $latestMessage->created_at;
        if ($inboundAt === null) {
            return false;
        }

        if (! $this->hasWhatsAppDeskReplyWithin24Hours((string) $latestMessage->wa_id, $inboundAt)) {
            return false;
        }

        return $this->isClosingAckBody((string) $latestMessage->body);
    }

    /**
     * @param  list<string>  $waIds
     */
    public function preloadWhatsAppHumanOutboundsForWaIds(array $waIds): void
    {
        if ($waIds === []) {
            $this->preloadedWhatsAppHumanOutboundAtByWaId = collect();

            return;
        }

        $rows = WhatsAppCloudMessage::query()
            ->whereIn('wa_id', $waIds)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->orderByDesc('created_at')
            ->get(['wa_id', 'created_at']);

        /** @var array<string, list<string>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $waId = (string) $row->wa_id;
            $grouped[$waId][] = (string) $row->created_at;
        }

        $this->preloadedWhatsAppHumanOutboundAtByWaId = collect($grouped);
    }

    public function clearWhatsAppHumanOutboundPreload(): void
    {
        $this->preloadedWhatsAppHumanOutboundAtByWaId = null;
    }

    public function hasWhatsAppHumanOutboundPreload(): bool
    {
        return $this->preloadedWhatsAppHumanOutboundAtByWaId !== null;
    }

    public function isEmailClosingAck(
        string $threadId,
        string $latestInboundBody,
        mixed $lastInboundAt,
        mixed $lastOutboundAt,
    ): bool {
        if ($lastInboundAt === null || trim($latestInboundBody) === '') {
            return false;
        }

        $inbound = $this->coerceCarbon($lastInboundAt);
        if ($inbound === null) {
            return false;
        }

        if ($lastOutboundAt !== null) {
            $outbound = $this->coerceCarbon($lastOutboundAt);
            if ($outbound === null) {
                return false;
            }
            if (! $inbound->greaterThan($outbound)) {
                return false;
            }
        }

        if (! $this->hasEmailDeskReplyWithin24Hours($threadId, $inbound)) {
            return false;
        }

        return $this->isClosingAckBody($latestInboundBody);
    }

    private function hasWhatsAppDeskReplyWithin24Hours(string $waId, Carbon $inboundAt): bool
    {
        $windowStart = $inboundAt->copy()->subHours(24);

        if ($this->preloadedWhatsAppHumanOutboundAtByWaId !== null) {
            /** @var list<string> $outboundAts */
            $outboundAts = $this->preloadedWhatsAppHumanOutboundAtByWaId->get($waId, []);

            foreach ($outboundAts as $outboundAtRaw) {
                $outboundAt = Carbon::parse($outboundAtRaw);
                if ($outboundAt->greaterThanOrEqualTo($windowStart) && $outboundAt->lessThanOrEqualTo($inboundAt)) {
                    return true;
                }
            }

            return false;
        }

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('created_at', '>=', $windowStart)
            ->where('created_at', '<=', $inboundAt)
            ->exists();
    }

    private function hasEmailDeskReplyWithin24Hours(string $threadId, Carbon $inboundAt): bool
    {
        $windowStart = $inboundAt->copy()->subHours(24);

        return OutgoingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->whereNotNull('sent_at')
            ->where('sent_at', '>=', $windowStart)
            ->where('sent_at', '<=', $inboundAt)
            ->exists();
    }

    private function normalizeAckBody(string $body): string
    {
        $body = mb_strtolower(trim($body));
        $body = preg_replace('/[\p{P}\p{S}]+/u', '', $body) ?? $body;
        $body = preg_replace('/\s+/u', ' ', $body) ?? $body;

        return trim($body);
    }

    private function coerceCarbon(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_object($value)) {
            return null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}