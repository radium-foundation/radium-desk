<?php

namespace App\Services\Oem\Startek;

final class StartekLogRedactor
{
    /**
     * @param  array<string, mixed>|list<mixed>  $context
     * @return array<string, mixed>|list<mixed>
     */
    public static function redactContext(array $context): array
    {
        $out = [];

        foreach ($context as $key => $value) {
            $out[$key] = self::redactValue($key, $value);
        }

        return $out;
    }

    public static function redactString(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        $redacted = self::redactPatterns($value);
        $redacted = preg_replace('/ASP\.NET_SessionId=[^;\s]+/i', 'ASP.NET_SessionId=[REDACTED]', $redacted) ?? $redacted;
        $redacted = preg_replace('/lblUserID=[^\s]+/i', 'lblUserID=[REDACTED]', $redacted) ?? $redacted;
        $redacted = preg_replace('/txtUsername=[^&\s]+/i', 'txtUsername=[REDACTED]', $redacted) ?? $redacted;
        $redacted = preg_replace('/txtPassword=[^&\s]+/i', 'txtPassword=[REDACTED]', $redacted) ?? $redacted;

        return $redacted;
    }

    private static function redactValue(string|int $key, mixed $value): mixed
    {
        if (is_string($value)) {
            return self::redactString($value);
        }

        if (is_array($value)) {
            return self::redactContext($value);
        }

        $lower = strtolower((string) $key);
        if (in_array($lower, ['password', 'username', 'txtusername', 'txtpassword'], true)) {
            return '[REDACTED]';
        }

        return $value;
    }

    private static function redactPatterns(string $value): string
    {
        $patterns = [
            '/name="__VIEWSTATE"[^>]*value="[^"]*"/i' => 'name="__VIEWSTATE" value="[REDACTED]"',
            '/name="__EVENTVALIDATION"[^>]*value="[^"]*"/i' => 'name="__EVENTVALIDATION" value="[REDACTED]"',
            '/id="lblUserID"[^>]*>[^<]+</i' => 'id="lblUserID">[REDACTED]<',
            '/Account number[^<]*<\/dt>\s*<dd[^>]*>[^<]+</i' => 'Account number</dt><dd>[REDACTED]<',
            '/IFSC[^<]*<\/dt>\s*<dd[^>]*>[^<]+</i' => 'IFSC</dt><dd>[REDACTED]<',
        ];

        foreach ($patterns as $pattern => $replacement) {
            $value = preg_replace($pattern, $replacement, $value) ?? $value;
        }

        return $value;
    }
}