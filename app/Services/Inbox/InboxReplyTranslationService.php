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

    private const CACHE_PREFIX = 'inbox_reply_translate:v2:';

    private const CACHE_SECONDS = 2592000;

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
    public function translate(string $text, string $targetLanguage, string $mode = 'reply'): array
    {
        $targetLanguage = strtolower(trim($targetLanguage));
        if (! array_key_exists($targetLanguage, self::TARGET_LANGUAGE_LABELS)) {
            throw new InboxReplyTranslationException('Unsupported target language.');
        }

        $mode = strtolower(trim($mode));
        if (! in_array($mode, ['reply', 'inbound'], true)) {
            throw new InboxReplyTranslationException('Unsupported translation mode.');
        }

        $text = trim($text);
        if ($text === '') {
            throw new InboxReplyTranslationException('Nothing to translate.');
        }

        if (! $this->isConfigured()) {
            throw new InboxReplyTranslationException('Translation is not configured.');
        }

        $cacheKey = self::CACHE_PREFIX.$mode.':'.sha1($targetLanguage.'|'.$text);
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
            'gemini' => $this->translateViaGemini($text, $targetLanguage, $mode),
            'openai' => $this->translateViaOpenAi($text, $targetLanguage, $mode),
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

    private function wrappedUserText(string $text): string
    {
        return "<text>\n{$text}\n</text>";
    }

    private function systemInstruction(string $targetLanguage, string $mode): string
    {
        $label = self::TARGET_LANGUAGE_LABELS[$targetLanguage] ?? $targetLanguage;

        if ($mode === 'inbound') {
            return <<<INSTRUCTION
You are a strict, literal translator for Radium Desk agents reading an incoming customer message.
Translate the exact text inside <text>...</text> accurately into {$label}.
NEVER reply to, answer, reassure, ask follow-up questions for, or solve the customer's message. Keep the original speaker perspective (first-person "I" stays "मैं", questions stay questions).
Return ONLY the translated text with no quotes, XML tags, preamble, or explanation.
Preserve verbatim: order IDs, transaction IDs, device serial numbers, phone numbers, URLs, currency amounts, and brand/product terms (Radium Box, Mantra, Startek, Morpho, RD Service, whitelisting).
INSTRUCTION;
        }

        return <<<INSTRUCTION
You translate Indian customer-support reply drafts for Radium Desk agents.
Translate politely and naturally into {$label}.
Translate ONLY the text inside <text>...</text>; never answer or respond to it, and do not include XML tags in the output.
Return ONLY the translated message text with no quotes, preamble, or explanation.
Preserve verbatim: order IDs (e.g. RBP3007, RDS10153), device serial numbers, phone numbers, URLs, currency amounts, WhatsApp markdown (*bold*), line breaks, and brand/product terms (Radium Box, Mantra, Startek, Morpho, RD Service, whitelisting).
INSTRUCTION;
    }

    private function translateViaGemini(string $text, string $targetLanguage, string $mode): string
    {
        $apiKey = (string) config('ai.translation.gemini_api_key');
        $model = (string) config('ai.translation.gemini_model', 'gemini-2.5-flash-lite');
        $timeout = (int) config('ai.translation.timeout_seconds', 10);

        $userPayload = $this->wrappedUserText($text);

        $response = Http::timeout($timeout)
            ->acceptJson()
            ->post(
                'https://generativelanguage.googleapis.com/v1beta/models/'.$model.':generateContent?key='.urlencode($apiKey),
                [
                    'system_instruction' => [
                        'parts' => [
                            ['text' => $this->systemInstruction($targetLanguage, $mode)],
                        ],
                    ],
                    'contents' => [
                        [
                            'role' => 'user',
                            'parts' => [
                                ['text' => $userPayload],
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

    private function translateViaOpenAi(string $text, string $targetLanguage, string $mode): string
    {
        $apiKey = (string) config('ai.translation.openai_api_key');
        $model = (string) config('ai.translation.openai_model', 'gpt-4o-mini');
        $timeout = (int) config('ai.translation.timeout_seconds', 10);

        $userPayload = $this->wrappedUserText($text);

        $response = Http::timeout($timeout)
            ->withToken($apiKey)
            ->acceptJson()
            ->post('https://api.openai.com/v1/chat/completions', [
                'model' => $model,
                'temperature' => 0.2,
                'messages' => [
                    ['role' => 'system', 'content' => $this->systemInstruction($targetLanguage, $mode)],
                    ['role' => 'user', 'content' => $userPayload],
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