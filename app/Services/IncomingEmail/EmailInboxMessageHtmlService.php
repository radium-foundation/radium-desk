<?php

namespace App\Services\IncomingEmail;

use App\Models\IncomingEmailMessage;
use Illuminate\Support\Facades\Cache;

class EmailInboxMessageHtmlService
{
    public function __construct(
        private readonly IncomingEmailLiveContentService $liveContentService,
    ) {}

    public function messageHasStoredOrResolvableHtml(IncomingEmailMessage $message): bool
    {
        if (is_string($message->legacyBodyHtml()) && trim($message->legacyBodyHtml()) !== '') {
            return true;
        }

        return $message->provider === 'gmail' && filled($message->provider_message_id);
    }

    public function sanitizedHtml(IncomingEmailMessage $message): string
    {
        $html = Cache::remember(
            'email_inbox:message_html:'.$message->id,
            now()->addMinutes(15),
            fn (): ?string => $this->resolveRawHtml($message),
        );

        if (! is_string($html) || trim($html) === '') {
            abort(404, 'HTML body is not available for this message.');
        }

        return $this->sanitize($html);
    }

    public function htmlToPlainText(?string $html): ?string
    {
        if ($html === null || trim($html) === '') {
            return null;
        }

        $normalized = preg_replace('/<(br|hr)\s*\/?>/i', "\n", $html) ?? $html;
        $normalized = preg_replace('/<\/(p|div|tr|li|h[1-6]|blockquote)>/i', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<(p|div|tr|li|h[1-6]|blockquote)\b[^>]*>/i', "\n", $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/(td|th)>/i', ' ', $normalized) ?? $normalized;
        $normalized = preg_replace('/<\/a>/i', "\n", $normalized) ?? $normalized;
        $normalized = str_replace("\xc2\xa0", ' ', $normalized);
        $text = html_entity_decode(strip_tags($normalized), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/\r\n|\r/", "\n", $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return trim($text);
    }

    /**
     * @return array{body: string, signature: ?string}
     */
    public function splitOutboundSignature(?string $text): array
    {
        if (! is_string($text) || trim($text) === '') {
            return ['body' => is_string($text) ? $text : '', 'signature' => null];
        }

        $normalized = preg_replace("/\r\n|\r/", "\n", $text) ?? $text;

        if (preg_match('/^(.*)\n--\n(.+)$/s', $normalized, $matches) === 1) {
            $body = rtrim($matches[1]);
            $signature = trim($matches[2]);
            if ($body !== '' && $signature !== '') {
                return ['body' => $body, 'signature' => $signature];
            }
        }

        $companyMarkers = ['Radium Company', 'Phil Technologies (P) Limited', 'Radium Box Support'];
        $companyPos = null;
        foreach ($companyMarkers as $marker) {
            $pos = strripos($normalized, $marker);
            if ($pos !== false && ($companyPos === null || $pos > $companyPos)) {
                $companyPos = $pos;
            }
        }

        if ($companyPos === null) {
            return ['body' => $normalized, 'signature' => null];
        }

        $tail = substr($normalized, $companyPos);
        $looksLikeSignature = str_contains($normalized, 'Customer Service')
            || str_contains($tail, '84343 84343')
            || str_contains($tail, 'Harmony Mall')
            || str_contains($tail, 'mail@radiumbox.com');
        if (! $looksLikeSignature) {
            return ['body' => $normalized, 'signature' => null];
        }

        $before = substr($normalized, 0, $companyPos);
        $splitAt = $companyPos;

        if (preg_match('/\n([^\n]*Customer Service[^\n]*)$/i', $before, $roleMatch, PREG_OFFSET_CAPTURE) === 1) {
            $splitAt = $roleMatch[1][1];
            $prefix = substr($normalized, 0, $splitAt);
            if (preg_match('/\n([^\n]{1,60})\n$/', $prefix, $nameMatch, PREG_OFFSET_CAPTURE) === 1) {
                $candidate = trim($nameMatch[1][0]);
                if ($candidate !== '' && preg_match('/[.!?]$/', $candidate) !== 1 && ! str_contains($candidate, '@')) {
                    $splitAt = $nameMatch[1][1];
                }
            }
        } else {
            $rolePos = strripos($before, 'Customer Service');
            if ($rolePos !== false) {
                $splitAt = $rolePos;
                $walk = $rolePos;
                while ($walk > 0 && in_array($normalized[$walk - 1], [' ', ',', "\t"], true)) {
                    $walk--;
                }
                $nameEnd = $walk;
                while ($walk > 0) {
                    $previous = $normalized[$walk - 1];
                    if (preg_match('/[A-Za-z\'-]/', $previous) === 1) {
                        $walk--;
                        continue;
                    }
                    if ($previous === ' ' && $walk > 1 && preg_match('/[A-Za-z]/', $normalized[$walk - 2]) === 1) {
                        $walk--;
                        continue;
                    }
                    break;
                }
                $name = trim(substr($normalized, $walk, $nameEnd - $walk));
                if ($name !== '' && preg_match('/^[A-Za-z][A-Za-z\' -]{0,58}$/', $name) === 1) {
                    $splitAt = $walk;
                }
            } else {
                $newline = strrpos($before, "\n");
                if ($newline !== false) {
                    $splitAt = $newline + 1;
                }
            }
        }

        $body = rtrim(substr($normalized, 0, $splitAt));
        $signature = trim(substr($normalized, $splitAt));
        if ($body === '' || $signature === '' || strlen($signature) < 12) {
            return ['body' => $normalized, 'signature' => null];
        }

        return ['body' => $body, 'signature' => $signature];
    }

    public function renderPlainTextBody(?string $text): string
    {
        if (! is_string($text) || $text === '') {
            return '';
        }

        $pattern = '/<(https?:\/\/[^>\s]+)>|(?<![A-Za-z0-9+.-])(https?:\/\/[^\s<]+)/iu';
        $found = preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE);
        if ($found === false || $found === 0) {
            return nl2br(e($text));
        }

        $html = '';
        $cursor = 0;

        foreach ($matches[0] as $index => $full) {
            $start = $full[1];
            if ($start < $cursor) {
                continue;
            }

            $html .= e(substr($text, $cursor, $start - $cursor));
            $rawUrl = ($matches[1][$index][0] ?? '') !== ''
                ? $matches[1][$index][0]
                : (string) ($matches[2][$index][0] ?? '');
            [$url, $suffix] = $this->splitTrailingUrlPunctuation($rawUrl);

            if ($this->isLinkableHttpUrl($url)) {
                $safe = e($url);
                $html .= '<a href="'.$safe.'" target="_blank" rel="noopener noreferrer">'.$safe.'</a>'.e($suffix);
            } else {
                $html .= e($full[0]);
            }

            $cursor = $start + strlen($full[0]);
        }

        $html .= e(substr($text, $cursor));

        return nl2br($html);
    }

    public function presentHtmlFragment(string $html): string
    {
        return $this->sanitize($html);
    }

    private function resolveRawHtml(IncomingEmailMessage $message): ?string
    {
        $legacy = $message->legacyBodyHtml();
        if (is_string($legacy) && trim($legacy) !== '') {
            return $legacy;
        }

        $resolved = $this->liveContentService->resolve($message);
        $html = $resolved['body_html'] ?? null;

        return is_string($html) && trim($html) !== '' ? $html : null;
    }

    private function sanitize(string $html): string
    {
        $html = preg_replace('/<script\b[^>]*>.*?<\/script>/is', '', $html) ?? $html;
        $html = preg_replace('/<style\b[^>]*>.*?<\/style>/is', '', $html) ?? $html;
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html) ?? $html;
        $html = preg_replace('/\s(href|src)\s*=\s*("javascript:[^"]*"|\'javascript:[^\']*\')/i', '', $html) ?? $html;

        $html = strip_tags($html, implode('', [
            '<p>', '<br>', '<div>', '<span>', '<b>', '<strong>', '<i>', '<em>', '<u>', '<a>',
            '<ul>', '<ol>', '<li>', '<table>', '<thead>', '<tbody>', '<tr>', '<td>', '<th>',
            '<img>', '<h1>', '<h2>', '<h3>', '<h4>', '<blockquote>',
        ]));

        return $this->enforceExternalLinkAttributes($html);
    }

    private function enforceExternalLinkAttributes(string $html): string
    {
        $updated = preg_replace_callback('/<a\b([^>]*)>/i', function (array $matches): string {
            $attrs = preg_replace('/\s(?:target|rel)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $matches[1]) ?? $matches[1];

            return '<a'.$attrs.' target="_blank" rel="noopener noreferrer">';
        }, $html);

        return is_string($updated) ? $updated : $html;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitTrailingUrlPunctuation(string $url): array
    {
        if (preg_match('/^(.*?)([.,;:!?]+)$/u', $url, $trimmed) === 1 && ($trimmed[1] ?? '') !== '') {
            return [$trimmed[1], $trimmed[2]];
        }

        return [$url, ''];
    }

    private function isLinkableHttpUrl(string $url): bool
    {
        if (preg_match('/^https?:\/\/[^\s<>"\']+$/i', $url) !== 1) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = (string) ($parts['host'] ?? '');

        return in_array($scheme, ['http', 'https'], true) && $host !== '';
    }
}
