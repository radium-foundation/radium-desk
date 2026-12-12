<?php

namespace App\Services\Inbox;

class InboxReplyLanguageDetector
{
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
}