<?php

namespace App\Support\Finance;

final class FinanceReturnTo
{
    public static function isSafe(?string $value): bool
    {
        if (! is_string($value)) {
            return false;
        }

        $value = trim($value);
        if ($value === '' || strlen($value) > 500) {
            return false;
        }

        if (! str_starts_with($value, '/finance/')) {
            return false;
        }

        if (str_starts_with($value, '//') || str_contains($value, '\\') || str_contains($value, '://') || str_contains($value, '..')) {
            return false;
        }

        if (preg_match('/[\s\x00-\x1F]/', $value) === 1) {
            return false;
        }

        return preg_match('#\A/finance/[A-Za-z0-9._~/-]*(\?[A-Za-z0-9._~%=&+:,@/-]*)?\z#', $value) === 1;
    }
}
