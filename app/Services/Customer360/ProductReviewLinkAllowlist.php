<?php

namespace App\Services\Customer360;

final class ProductReviewLinkAllowlist
{
    public function allows(string $url): bool
    {
        $url = trim($url);
        if ($url === '' || preg_match('/[\s\\\\]/', $url) === 1 || str_contains($url, '..')) {
            return false;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return false;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }

        if (strtolower((string) ($parts['host'] ?? '')) !== 'radiumbox.com') {
            return false;
        }

        $path = (string) ($parts['path'] ?? '');

        return str_starts_with($path, '/review/order/') && strlen($path) > strlen('/review/order/');
    }
}
