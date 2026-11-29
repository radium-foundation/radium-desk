<?php

namespace App\Support\Auth;

/**
 * Validates client-supplied relative redirect paths for post-login recovery.
 *
 * Accepts only same-origin relative paths (path + optional query). Rejects
 * off-site, protocol-relative, script, and auth-loop targets.
 */
final class SafeLocalRedirectPath
{
    private const BLOCKED_PATHS = [
        '/login',
        '/logout',
    ];

    public static function validate(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        if ($trimmed === '') {
            return null;
        }

        $decoded = rawurldecode($trimmed);

        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $decoded) === 1) {
            return null;
        }

        if (! str_starts_with($decoded, '/') || str_starts_with($decoded, '//')) {
            return null;
        }

        if (preg_match('#^\s*(https?:|javascript:|data:|vbscript:)#i', $decoded) === 1) {
            return null;
        }

        if (str_contains($decoded, '://')) {
            return null;
        }

        $path = strtok($decoded, '?');

        if ($path === false || $path === '') {
            return null;
        }

        $path = '/'.ltrim($path, '/');

        if (self::isBlockedPath($path)) {
            return null;
        }

        $query = '';
        $queryStart = strpos($decoded, '?');

        if ($queryStart !== false) {
            $query = substr($decoded, $queryStart);

            if ($query === false || $query === '?' || preg_match('/[\x00-\x1F\x7F\\\\]/', $query) === 1) {
                return null;
            }
        }

        return $path.$query;
    }

    private static function isBlockedPath(string $path): bool
    {
        $normalized = '/'.trim(strtolower(rtrim($path, '/')), '/');

        if ($normalized === '/') {
            return false;
        }

        foreach (self::BLOCKED_PATHS as $blocked) {
            if ($normalized === $blocked || str_starts_with($normalized, $blocked.'/')) {
                return true;
            }
        }

        return false;
    }
}
