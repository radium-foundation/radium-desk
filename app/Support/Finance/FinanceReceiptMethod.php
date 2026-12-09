<?php

namespace App\Support\Finance;

final class FinanceReceiptMethod
{
    public const HDFC_M = 'HDFC M';

    public const HDFC_D = 'HDFC D';

    public const INDUSIND = 'IndusInd';

    public const CASH = 'Cash';

    public const UPI = 'UPI';

    /**
     * Still accepted so existing Finance receipts and tests that post the
     * previous free-text method keep recording. It is not offered in the dropdown.
     */
    public const LEGACY_BANK_TRANSFER = 'Bank Transfer';

    /**
     * @return list<string>
     */
    public static function options(): array
    {
        return [
            self::HDFC_M,
            self::HDFC_D,
            self::INDUSIND,
            self::CASH,
            self::UPI,
        ];
    }

    /**
     * @return list<string>
     */
    public static function accepted(): array
    {
        return [...self::options(), self::LEGACY_BANK_TRANSFER];
    }

    /**
     * @return array{bank_name: ?string, bank_branch: ?string}
     */
    public static function bankDefaults(string $method): array
    {
        return match ($method) {
            self::HDFC_M => ['bank_name' => 'HDFC', 'bank_branch' => 'Mumbai'],
            self::HDFC_D => ['bank_name' => 'HDFC', 'bank_branch' => 'Delhi'],
            self::INDUSIND => ['bank_name' => 'IndusInd', 'bank_branch' => null],
            self::CASH, self::UPI => ['bank_name' => null, 'bank_branch' => null],
            default => ['bank_name' => null, 'bank_branch' => null],
        };
    }
}
