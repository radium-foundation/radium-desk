<?php

namespace App\Services\Inbox;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

class InboxReplyTranslationService
{
    /** @var array<string, string> */
    public const TARGET_LANGUAGE_LABELS = [
        'hi' => 'Hindi',
        'hinglish' => 'Hinglish',
        'ta' => 'Tamil',
        'te' => 'Telugu',
        'mr' => 'Marathi',
        'bn' => 'Bengali',
        'gu' => 'Gujarati',
        'kn' => 'Kannada',
        'ml' => 'Malayalam',
        'pa' => 'Punjabi',
        'en' => 'English',
    ];

    private const CACHE_PREFIX = 'inbox_reply_translate:v1:';

    private const CACHE_SECONDS = 86400;

    public function isConfigured(): bool
    {
        if (! (bool) config('ai.translation.enabled', true)) {
            return false;
        }

        return $this->resolveProvider() !== null;
    }

    /**
     * @return array{translated_text: string, target_language: string, cached: bool}
     */
    public function translate(string $text, string $targetLanguage): array
    {
        $targetLanguage = strtolower(trim($targetLanguage));
        if (! array_key_exists($targetLanguage, self::TARGET_LANGUAGE_LABELS)) {
            throw new InboxReplyTranslationException('Unsupported target language.');
        }

        $text = trim($text);
        if ($text === '') {
            throw new InboxReplyTranslationException('Nothing to translate.');
        }

        if (! $this->isConfigured()) {
            throw new InboxReplyTranslationException('Translation is not configured.');
        }

        $cacheKey = self::CACHE_PREFIX.sha1($targetLanguage.'|'.$text);
        $cached = Cache::get($cacheKey);
        if (is_string($cached) && $cached !== '') {
            return [
                'translated_text' => $cached,
                'target_language' => $targetLanguage,
                'cached' => true,
            ];
        }

        $provider = $this->resolveProvider();
        $translated = match ($provider) {
            'gemini' => $this->translateViaGemini($text, $targetLanguage),
            'openai' => $this->translateViaOpenAi($text, $targetLanguage),
            default => throw new InboxReplyTranslationException('Translation provider is not available.'),
        };

        $translated = trim($translated);
        if ($translated === '') {
            throw new InboxReplyTranslationException('Translation provider returned an empty result.');
        }

        Cache::put($cacheKey, $translated, self::CACHE_SECONDS);

        return [
            'translated_text' => $translated,
            'target_language' => $targetLanguage,
            'cached' => false,
        ];
    }

    private function resolveProvider(): ?string
    {
        $configured = strtolower((string) config('ai.translation.provider', 'auto'));
        if ($configured === 'gemini' && filled(config('ai.translation.gemini_api_key'))) {
            return 'gemini';
        }
        if ($configured === 'openai' && filled(config('ai.translation.openai_api_key'))) {
            return 'openai';
        }
        if ($configured !== 'auto') {
            return null;
        }

        if (filled(config('ai.translation.gemini_api_key'))) {
            return 'gemini';
        }
        if (filled(config('ai.translation.openai_api_key'))) {
            return 'openai';
        }

        return null;
    }

    private function systemInstruction(string $targetLanguage): string
    {
        $label = self::TARGET_LANGUAGE_LABELS[$targetLanguage] ?? $targetLanguage;

        return <<<INSTRUCTION
You translate Indian customer-support reply drafts for Radium Desk agents.
Translate politely and naturally into {$label}.
Return ONLY the translated message text with no quotes, preamble, or explanation.
Preserve verbatim: order IDs (e.g. RBP3007, RDS10153), device serial numbers, phone numbers, URLs, currency amounts, WhatsApp markdown (*bold*), line breaks, and brand/product terms (Radium Box, Mantra, Startek, Morpho, RD Service, whitelisting).
INSTRUCTION;
    }

    private function translateViaGemini(string $text, string $targetLanguage): string
    {
        $apiKey = (string) config('ai.translation.gemini_api_key');
        $model = (string) config('ai.translation.gemini_model', 'gemini-2.5-flash-lite');
        $timeout = (int) config('ai.translation.timeout_seconds', 10);

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->post(
                'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent?key='.urlencode($apiKey),
                [
                    'system_instruction' => [
                        'parts' => [
                            ['text' => $this->systemInstruction($targetLanguage)],
                        ],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                ['text' => $text],
                            ],
                        ],
                    ],
                    'generationConfig' => [
                        'temperature' => 0.2,
                    ],
                ],
            );

        if (! $response->successful()) {
            throw new InboxReplyTranslationException('Translation provider is temporarily unavailable.');
        }

        $translated = data_get($response->json(), 'candidates.0.content.parts.0.text');
        if (! is_string($translated)) {
            throw new InboxReplyTranslationException('Translation provider returned an unexpected response.');
        }

        return $this->stripWrappingQuotes($translated);
    }

    private function translateViaOpenAi(string $text, string $targetLanguage): string
    {
        $apiKey = (string) config('ai.translation.openai_api_key');
        $model = (string) config('ai.translation.openai_model', 'gpt-4o-mini');
        $timeout = (int) config('ai.translation.timeout_seconds', 10);

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemInstruction($targetLanguage)],
                    ['role' => 'user', 'content' => $text],
                ],
            ]);

        if (! $response->successful()) {
            throw new InboxReplyTranslationException('Translation provider is temporarily unavailable.');
        }

        $translated = data_get($response->json(), 'choices.0.message.content');
        if (! is_string($translated)) {
            throw new InboxReplyTranslationException('Translation provider returned an unexpected response.');
        }

        return $this->stripWrappingQuotes($translated);
    }

    private function stripWrappingQuotes(string $text): string
    {
        $text = trim($text);
        if (Str::startsWith($text, '"') && Str::endsWith($text, '"') && strlen($text) >= 2) {
            return trim(substr($text, 1, -1));
        }

        return $text;
    }
}