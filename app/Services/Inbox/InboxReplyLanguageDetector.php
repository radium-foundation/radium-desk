<?php

namespace App\Services\Inbox;

class InboxReplyLanguageDetector
{
    /** @var list<string> */
    private const HINGLISH_UNAMBIGUOUS_TOKENS = [
        'nahi', 'nhi', 'chalega', 'bhejo', 'bhejiye', 'chahiye', 'kaise', 'kitne', 'kitna',
        'paisa', 'paise', 'bapas', 'wapas', 'mera', 'uska', 'karna',
    ];

    /** @var list<string> */
    private const HINGLISH_TOKENS = [
        'mera', 'meri', 'mere', 'uska', 'iska', 'kya', 'nahi', 'nhi', 'chalega', 'chal',
        'bhejo', 'bhejiye', 'karna', 'karne', 'chahiye', 'kitne', 'kitna', 'kab', 'kaise',
        'kaun', 'kam', 'kaam', 'paisa', 'paise', 'bapas', 'wapas', 'abhi', 'tak', 'mila',
        'hua', 'hai', 'h', 'ho', 'rha', 'raha', 'rahi', 'kar', 'dekh', 'batao', 'bataiye',
        'dusre', 'mein', 'me', 'se', 'ko', 'ka', 'ki', 'ke', 'pe', 'par',
    ];

    /** @var array<string, array{code: string, label: string, pattern: string}> */
    private const SCRIPTS = [
        'devanagari' => [
            'code' => 'hi',
            'label' => 'Hindi',
            'pattern' => '/\p{Devanagari}/u',
        ],
        'tamil' => [
            'code' => 'ta',
            'label' => 'Tamil',
            'pattern' => '/\p{Tamil}/u',
        ],
        'telugu' => [
            'code' => 'te',
            'label' => 'Telugu',
            'pattern' => '/\p{Telugu}/u',
        ],
        'bengali' => [
            'code' => 'bn',
            'label' => 'Bengali',
            'pattern' => '/\p{Bengali}/u',
        ],
        'gujarati' => [
            'code' => 'gu',
            'label' => 'Gujarati',
            'pattern' => '/\p{Gujarati}/u',
        ],
        'kannada' => [
            'code' => 'kn',
            'label' => 'Kannada',
            'pattern' => '/\p{Kannada}/u',
        ],
        'malayalam' => [
            'code' => 'ml',
            'label' => 'Malayalam',
            'pattern' => '/\p{Malayalam}/u',
        ],
        'gurmukhi' => [
            'code' => 'pa',
            'label' => 'Punjabi',
            'pattern' => '/\p{Gurmukhi}/u',
        ],
    ];

    /**
     * @return array{code: string, label: string}
     */
    public function detect(?string $text): array
    {
        $text = trim(strip_tags((string) $text));
        if ($text === '') {
            return ['code' => 'en', 'label' => 'English'];
        }

        $scores = [];
        foreach (self::SCRIPTS as $key => $script) {
            $count = preg_match_all($script['pattern'], $text, $matches);
            if ($count > 0) {
                $scores[$key] = $count;
            }
        }

        if ($scores === []) {
            if ($this->isHinglish($text)) {
                return ['code' => 'hi', 'label' => 'Hindi'];
            }

            return ['code' => 'en', 'label' => 'English'];
        }

        arsort($scores);
        $winner = array_key_first($scores);
        $meta = self::SCRIPTS[$winner];

        return [
            'code' => $meta['code'],
            'label' => $meta['label'],
        ];
    }

    private function isHinglish(string $text): bool
    {
        $normalized = mb_strtolower($text);
        $normalized = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $normalized) ?? $normalized;
        $parts = preg_split('/\s+/u', trim($normalized), -1, PREG_SPLIT_NO_EMPTY);
        if (! is_array($parts) || $parts === []) {
            return false;
        }

        $matched = [];
        foreach ($parts as $part) {
            if (in_array($part, self::HINGLISH_TOKENS, true)) {
                $matched[$part] = true;
            }
        }

        if ($matched === []) {
            return false;
        }

        $matchCount = count($matched);
        if ($matchCount >= 2) {
            return true;
        }

        foreach (array_keys($matched) as $token) {
            if (in_array($token, self::HINGLISH_UNAMBIGUOUS_TOKENS, true)) {
                return true;
            }
        }

        return false;
    }
}