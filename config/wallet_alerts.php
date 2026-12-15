<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Low wallet replenishment alerts
    |--------------------------------------------------------------------------
    |
    | Hourly during IST business hours. Recipients are resolved by email.
    | An empty list falls back to the workforce leave approver (Shipra).
    |
    */

    'enabled' => filter_var(env('WALLET_LOW_BALANCE_ALERTS_ENABLED', true), FILTER_VALIDATE_BOOL),

    'startek_threshold' => (float) env('WALLET_ALERT_STARTEK_MIN_INR', 20000),

    'shiprocket_threshold' => (float) env('WALLET_ALERT_SHIPROCKET_MIN_INR', 500),

    'cooldown_hours' => (int) env('WALLET_ALERT_COOLDOWN_HOURS', 12),

    'recipient_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(',', (string) env('WALLET_ALERT_RECIPIENT_EMAILS', '')),
    ))),

];
