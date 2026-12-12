<?php

namespace App\Http\Support;

use App\Services\Inbox\InboxReplyLanguageDetector;
use App\Services\Inbox\InboxReplyTranslationService;

class InboxReplyTranslateComposer
{
    public function __construct(
        private readonly InboxReplyLanguageDetector $languageDetector,
        private readonly InboxReplyTranslationService $translationService,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return array{
     *     detectedCustomerLanguage: array{code: string, label: string},
     *     translateEnabled: bool,
     *     translateReplyUrl: string,
     *     translateLanguages: list<array{code: string, label: string}>,
     * }
     */
    public function viewDataForMessageList(array $messages): array
    {
        $latestInbound = $this->latestInboundBody($messages);

        return [
            'detectedCustomerLanguage' => $this->languageDetector->detect($latestInbound),
            'translateEnabled' => $this->translationService->isConfigured(),
            'translateReplyUrl' => route('inbox.translate-reply'),
            'translateLanguages' => $this->languageOptions(),
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    private function latestInboundBody(array $messages): string
    {
        $latestBody = '';
        $latestSortKey = null;

        foreach ($messages as $message) {
            if (! is_array($message) || ($message['direction'] ?? '') !== 'inbound') {
                continue;
            }

            $body = trim((string) ($message['body'] ?? ''));
            if ($body === '' && isset($message['body_text'])) {
                $body = trim(strip_tags((string) $message['body_text']));
            }
            if ($body === '' && isset($message['body_html'])) {
                $body = trim(strip_tags((string) $message['body_html']));
            }

            if ($body === '') {
                continue;
            }

            $sortKey = $message['sort_at'] ?? null;
            if (! is_numeric($sortKey)) {
                $rawAt = $message['created_at'] ?? $message['occurred_at'] ?? null;
                $sortKey = $rawAt ? strtotime((string) $rawAt) : 0;
            }
            $sortKey = (int) $sortKey;

            if ($latestSortKey === null || $sortKey >= $latestSortKey) {
                $latestSortKey = $sortKey;
                $latestBody = $body;
            }
        }

        return $latestBody;
    }

    /**
     * @return list<array{code: string, label: string}>
     */
    private function languageOptions(): array
    {
        $options = [];
        foreach (InboxReplyTranslationService::TARGET_LANGUAGE_LABELS as $code => $label) {
            $options[] = ['code' => $code, 'label' => $label];
        }

        return $options;
    }
}