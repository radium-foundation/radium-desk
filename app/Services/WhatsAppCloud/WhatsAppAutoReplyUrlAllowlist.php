<?php

namespace App\Services\WhatsAppCloud;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WhatsAppAutoReplyUrlAllowlist
{
    /** @var list<string> */
    public const APPROVED_HOSTS = [
        'radiumbox.com',
        'rdservice.in',
        'rdservice.net',
        'rdserviceonline.in',
        'radiumsign.com',
        'ra8.in',
        'forms.gle',
        'docs.google.com',
        'drive.google.com',
        'goo.gl',
    ];

    /**
     * @throws ValidationException
     */
    public function assertRepliesOnlyApprovedUrls(?string $replyEn, ?string $replyHi): void
    {
        $invalidHosts = [];
        foreach ([$replyEn, $replyHi] as $reply) {
            if (! filled($reply)) {
                continue;
            }
            foreach ($this->extractUrlHosts((string) $reply) as $host) {
                if (! $this->isHostApproved($host)) {
                    $invalidHosts[$host] = $host;
                }
            }
        }

        if ($invalidHosts === []) {
            return;
        }

        $hostList = implode(', ', array_values($invalidHosts));

        throw ValidationException::withMessages([
            'reply_en' => "URLs must use an approved Radium domain only. Invalid host(s): {$hostList}.",
        ]);
    }

    public function isUrlApproved(string $url): bool
    {
        $host = $this->hostFromUrl($url);

        return $host !== '' && $this->isHostApproved($host);
    }

    public function isHostApproved(string $host): bool
    {
        $normalized = $this->normalizeHost($host);
        if ($normalized === '') {
            return false;
        }

        return in_array($normalized, self::APPROVED_HOSTS, true);
    }

    public function normalizeHost(string $host): string
    {
        $host = strtolower(trim($host));
        if ($host === '') {
            return '';
        }

        return Str::startsWith($host, 'www.') ? substr($host, 4) : $host;
    }

    /**
     * @return list<string>
     */
    public function extractUrlHosts(string $text): array
    {
        $hosts = [];
        $pattern = '/https?:\/\/[^\s<>"\']+/i';

        if (preg_match_all($pattern, $text, $matches) < 1) {
            return [];
        }

        foreach ($matches[0] as $raw) {
            $url = $this->stripTrailingUrlPunctuation($raw);
            if ($url === '') {
                continue;
            }
            $host = $this->hostFromUrl($url);
            if ($host !== '') {
                $hosts[] = $host;
            }
        }

        return array_values(array_unique($hosts));
    }

    private function hostFromUrl(string $url): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return '';
        }

        return $this->normalizeHost((string) ($parts['host'] ?? ''));
    }

    private function stripTrailingUrlPunctuation(string $url): string
    {
        while ($url !== '' && preg_match('/[.,;!?)]$/', $url) === 1) {
            $url = substr($url, 0, -1);
        }

        return $url;
    }
}
