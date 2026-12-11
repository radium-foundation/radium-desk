<?php

namespace App\Services\OutgoingEmail;

class OutgoingEmailMimeBuilder
{
    /**
     * Build a base64url-encoded RFC 822 message for Gmail users.messages.send.
     */
    /**
     * @param  list<array{filename: string, mime_type: string, content: string}>  $attachments
     */
    public function buildRawBase64Url(
        string $fromEmail,
        string $toEmail,
        string $subject,
        string $bodyHtml,
        ?string $inReplyToMessageId = null,
        ?string $references = null,
        array $attachments = [],
    ): string {
        $altBoundary = 'radium_alt_'.bin2hex(random_bytes(12));
        $messageId = sprintf('<%s@radium-desk.local>', bin2hex(random_bytes(16)));
        $encodedSubject = $this->encodeHeader($subject);
        $plain = trim(html_entity_decode(strip_tags($bodyHtml), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        if ($plain === '') {
            $plain = '(no content)';
        }

        $alternativePart = implode("\r\n", [
            'Content-Type: multipart/alternative; boundary="'.$altBoundary.'"',
            '',
            '--'.$altBoundary,
            'Content-Type: text/plain; charset="UTF-8"',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            $this->quotedPrintable($plain),
            '--'.$altBoundary,
            'Content-Type: text/html; charset="UTF-8"',
            'Content-Transfer-Encoding: quoted-printable',
            '',
            $this->quotedPrintable($bodyHtml),
            '--'.$altBoundary.'--',
        ]);

        $headers = [
            'MIME-Version: 1.0',
            'From: '.$this->formatFromAddress($fromEmail),
            'To: '.$this->sanitizeAddress($toEmail),
            'Subject: '.$encodedSubject,
            'Message-ID: '.$messageId,
            'Date: '.gmdate('D, d M Y H:i:s O'),
        ];

        if ($inReplyToMessageId !== null && trim($inReplyToMessageId) !== '') {
            $normalized = $this->normalizeMessageId($inReplyToMessageId);
            $headers[] = 'In-Reply-To: '.$normalized;
            $headers[] = 'References: '.($references !== null && trim($references) !== ''
                ? $this->normalizeReferences($references)
                : $normalized);
        }

        if ($attachments === []) {
            $headers[] = 'Content-Type: multipart/alternative; boundary="'.$altBoundary.'"';
            $body = [
                '--'.$altBoundary,
                'Content-Type: text/plain; charset="UTF-8"',
                'Content-Transfer-Encoding: quoted-printable',
                '',
                $this->quotedPrintable($plain),
                '--'.$altBoundary,
                'Content-Type: text/html; charset="UTF-8"',
                'Content-Transfer-Encoding: quoted-printable',
                '',
                $this->quotedPrintable($bodyHtml),
                '--'.$altBoundary.'--',
                '',
            ];
            $raw = implode("\r\n", $headers)."\r\n\r\n".implode("\r\n", $body);

            return $this->base64UrlEncode($raw);
        }

        $mixedBoundary = 'radium_mix_'.bin2hex(random_bytes(12));
        $headers[] = 'Content-Type: multipart/mixed; boundary="'.$mixedBoundary.'"';

        $body = [
            '--'.$mixedBoundary,
            $alternativePart,
        ];

        foreach ($attachments as $attachment) {
            $filename = $this->sanitizeAttachmentFilename((string) ($attachment['filename'] ?? 'attachment'));
            $mimeType = trim((string) ($attachment['mime_type'] ?? 'application/octet-stream'));
            if ($mimeType === '') {
                $mimeType = 'application/octet-stream';
            }
            $content = (string) ($attachment['content'] ?? '');

            $body[] = '--'.$mixedBoundary;
            $body[] = 'Content-Type: '.$mimeType.'; name="'.$filename.'"';
            $body[] = 'Content-Transfer-Encoding: base64';
            $body[] = 'Content-Disposition: attachment; filename="'.$filename.'"';
            $body[] = '';
            $body[] = chunk_split(base64_encode($content), 76, "\r\n");
        }

        $body[] = '--'.$mixedBoundary.'--';
        $body[] = '';

        $raw = implode("\r\n", $headers)."\r\n\r\n".implode("\r\n", $body);

        return $this->base64UrlEncode($raw);
    }

    public function extractGeneratedMessageId(string $rawBase64Url): ?string
    {
        $decoded = base64_decode(strtr($rawBase64Url, '-_', '+/'), true);

        if (! is_string($decoded)) {
            return null;
        }

        if (preg_match('/^Message-ID:\s*(.+)$/mi', $decoded, $matches) === 1) {
            return $this->normalizeMessageId(trim($matches[1]));
        }

        return null;
    }

    private function sanitizeAddress(string $email): string
    {
        return str_replace(["\r", "\n", ',', ';'], '', trim($email));
    }

    private function formatFromAddress(string $fromEmail): string
    {
        $trimmed = $this->sanitizeAddress($fromEmail);

        if ($trimmed === '') {
            return $trimmed;
        }

        if (str_contains($trimmed, '<') && str_contains($trimmed, '>')) {
            return $trimmed;
        }

        $displayName = trim((string) config('inbound_email.reply.from_name', 'Radium Box'));
        if ($displayName === '') {
            return $trimmed;
        }

        $escapedName = str_replace(['"', '\\'], '', $displayName);

        return '"'.$escapedName.'" <'.$trimmed.'>';
    }

    private function normalizeReferences(string $references): string
    {
        $parts = preg_split('/\s+/', trim($references)) ?: [];

        return implode(' ', array_map(fn (string $part): string => $this->normalizeMessageId($part), array_filter($parts)));
    }

    private function sanitizeAttachmentFilename(string $filename): string
    {
        $filename = str_replace(["\r", "\n", '"'], '', trim($filename));

        return $filename !== '' ? $filename : 'attachment';
    }

    private function normalizeMessageId(string $messageId): string
    {
        $trimmed = trim($messageId);

        if ($trimmed === '') {
            return $trimmed;
        }

        if (! str_starts_with($trimmed, '<')) {
            $trimmed = '<'.$trimmed;
        }

        if (! str_ends_with($trimmed, '>')) {
            $trimmed .= '>';
        }

        return $trimmed;
    }

    private function encodeHeader(string $value): string
    {
        $value = str_replace(["\r", "\n"], '', $value);

        if (preg_match('/^[\x20-\x7E]*$/', $value) === 1) {
            return $value;
        }

        return '=?UTF-8?B?'.base64_encode($value).'?=';
    }

    private function quotedPrintable(string $value): string
    {
        $encoded = quoted_printable_encode($value);

        return str_replace(["\r\n", "\n"], ["\r\n", "\r\n"], $encoded);
    }

    private function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
