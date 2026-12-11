<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cash book receipt & approval thresholds (INR)
    |--------------------------------------------------------------------------
    */

    'cash_book_receipt_required_threshold' => (float) env('CASH_BOOK_RECEIPT_REQUIRED_THRESHOLD', 500),

    'cash_book_approval_threshold' => (float) env('CASH_BOOK_APPROVAL_THRESHOLD', 2000),

    /*
    |--------------------------------------------------------------------------
    | Users who may view company-wide cash totals (in addition to Super Admin)
    |--------------------------------------------------------------------------
    */

    'company_totals_user_ids' => array_values(array_filter(array_map(
        static fn (string $id): int => (int) trim($id),
        explode(',', (string) env('FINANCE_COMPANY_TOTALS_USER_IDS', '')),
    ), static fn (int $id): bool => $id > 0)),

    'company_totals_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('FINANCE_COMPANY_TOTALS_EMAILS', 'shipra@radiumbox.com')),
    ))),

];