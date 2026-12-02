<?php

namespace App\Services\Interakt;

use InvalidArgumentException;

/**
 * Optional Interakt document header.
 *
 * Official template payload (document header):
 * template.headerValues = [https media URL]
 * template.fileName = displayed PDF name
 *
 * @see https://www.interakt.shop/resource-center/how-to-send-whatsapp-templates-using-apis-webhooks/
 */
final class InteraktDocumentHeader
{
    public function __construct(
        public readonly string $url,
        public readonly string $fileName,
    ) {}

    /**
     * @param  array<string, mixed>  $context
     */
    public static function fromContext(array $context): self
    {
        $header = $context['document_header'] ?? null;

        if (! is_array($header)) {
            throw new InvalidArgumentException('Document header is missing.');
        }

        $url = trim((string) ($header['url'] ?? ''));
        $fileName = trim((string) ($header['file_name'] ?? ''));

        if (! self::isProviderHttpsUrl($url)) {
            throw new InvalidArgumentException('Document header URL must be a provider-reachable HTTPS URL.');
        }

        if (! self::isSafePdfFileName($fileName)) {
            throw new InvalidArgumentException('Document header filename must be a PDF basename.');
        }

        return new self($url, $fileName);
    }

    public static function isSafePdfFileName(string $fileName): bool
    {
        return preg_match('/\A[A-Za-z0-9][A-Za-z0-9._-]{0,120}\.pdf\z/i', $fileName) === 1
            && ! str_contains($fileName, '..');
    }

    public static function isProviderHttpsUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > 2048 || preg_match('/\s/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);

        if (! is_array($parts)) {
            return false;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if ($scheme !== 'https' || $host === '' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            return false;
        }

        if (str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            return false;
        }

        if (filter_var($host, FILTER_VALIDATE_IP)
            && filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');

        if (str_contains($path, '..')
            || str_contains(strtolower($path), 'storage/app')
            || preg_match('#/statutory-invoices/\d+\.pdf#i', $path) === 1) {
            return false;
        }

        return true;
    }
}
