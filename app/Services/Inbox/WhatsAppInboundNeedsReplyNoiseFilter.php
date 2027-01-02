<?php

namespace App\Services\Inbox;

use App\Models\WhatsAppCloudMessage;

class WhatsAppInboundNeedsReplyNoiseFilter
{
    public function __construct(
        private readonly InboxAcknowledgmentDetector $acknowledgmentDetector,
    ) {}

    public function isNeedsReplyActionable(WhatsAppCloudMessage $message): bool
    {
        if ($message->direction !== 'inbound') {
            return false;
        }

        if ($message->isNonActionableInbound()) {
            return false;
        }

        if ($this->inboundHasActionableMedia($message)) {
            return true;
        }

        if ($this->acknowledgmentDetector->isWhatsAppClosingAck($message)) {
            return false;
        }

        $body = trim((string) ($message->body ?? ''));

        if ($body !== '' && $this->isPunctuationOrSymbolOnlyPing($body)) {
            return false;
        }

        if ($body !== '' && $this->isBusinessAutoAwayGreeting($body)) {
            return false;
        }

        return true;
    }

    private function inboundHasActionableMedia(WhatsAppCloudMessage $message): bool
    {
        $type = (string) ($message->message_type ?? '');

        if (in_array($type, ['image', 'video', 'audio', 'document'], true)) {
            return true;
        }

        if (filled($message->media_id) || filled($message->media_mime)) {
            return true;
        }

        return false;
    }

    private function isPunctuationOrSymbolOnlyPing(string $body): bool
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return false;
        }

        return preg_match('/[\p{L}\p{N}]/u', $trimmed) !== 1;
    }

    private function isBusinessAutoAwayGreeting(string $body): bool
    {
        if ($this->containsNeedsReplySafetySignal($body)) {
            return false;
        }

        $normalized = $this->normalizeBusinessMessageText($body);

        if ($normalized === '') {
            return false;
        }

        $contactPhrases = [
            'thank you for contacting',
            'thanks for contacting',
            'thank you for contact ',
            'thanks for contact ',
            'thank you for contact.',
            'thanks for contact.',
            'thank you for reaching out',
            'thanks for reaching out',
            'thank you for messaging',
            'thanks for messaging',
        ];

        foreach ($contactPhrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        $hasThanksForMessage = str_contains($normalized, 'thank you for your message')
            || str_contains($normalized, 'thanks for your message');
        if ($hasThanksForMessage) {
            $awayMarkers = [
                'unavailable',
                'away',
                'respond as soon as',
                'get back to you',
                'let us know how we can help',
                'business hours',
            ];
            foreach ($awayMarkers as $marker) {
                if (str_contains($normalized, $marker)) {
                    return true;
                }
            }
        }

        $standaloneAwayPhrases = [
            "we're unavailable right now",
            'we are unavailable right now',
            'currently unavailable',
            'out of office',
            'not available right now',
            'will respond as soon as possible',
        ];

        foreach ($standaloneAwayPhrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        $multilingualAwayPhrases = [
            'मुझे आपका मैसेज प्राप्त हुआ',
            'आपका मैसेज प्राप्त हुआ',
            'हम अभी उपलब्ध नहीं',
            'हम जल्द ही आपसे संपर्क',
            'reply soon',
            'will reply soon',
            'unavailable right now',
        ];

        foreach ($multilingualAwayPhrases as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        if (str_contains($normalized, 'जल्द ही')
            && (str_contains($normalized, 'रिप्लाई')
                || str_contains($normalized, 'जवाब')
                || str_contains($normalized, 'संपर्क'))) {
            return true;
        }

        if (str_contains($normalized, 'welcome to ')
            && (str_contains($normalized, 'how can we help')
                || str_contains($normalized, 'let us know how we can help'))) {
            return true;
        }

        return false;
    }

    private function containsNeedsReplySafetySignal(string $body): bool
    {
        $normalized = $this->normalizeBusinessMessageText($body);

        if (preg_match('/\b(?:rbp|rds|rb|rd)\d+/i', $body) === 1) {
            return true;
        }

        if (preg_match('/\d{6,}/', $body) === 1) {
            return true;
        }

        $keywords = [
            'refund',
            'cancel',
            'error',
            'not working',
            'not active',
            'invoice',
            'bill',
            'complaint',
            'problem',
            'issue',
        ];

        foreach ($keywords as $keyword) {
            if (str_contains($normalized, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function normalizeBusinessMessageText(string $body): string
    {
        $body = mb_strtolower(trim($body));
        $body = preg_replace('/\s+/u', ' ', $body) ?? $body;

        return trim($body);
    }
}