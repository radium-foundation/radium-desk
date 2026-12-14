<?php

return [
    'enabled' => filter_var(env('STARTEK_ACPL_ENABLED', false), FILTER_VALIDATE_BOOL),

    'activation_enabled' => filter_var(env('STARTEK_ACPL_ACTIVATION_ENABLED', false), FILTER_VALIDATE_BOOL),

    'renewal_enabled' => filter_var(env('STARTEK_ACPL_RENEWAL_ENABLED', false), FILTER_VALIDATE_BOOL),

    'base_url' => rtrim((string) env('STARTEK_ACPL_BASE_URL', 'https://www.acpl.in.net'), '/'),

    'username' => (string) env('STARTEK_ACPL_USERNAME', ''),

    'password' => (string) env('STARTEK_ACPL_PASSWORD', ''),

    'timeout_seconds' => (int) env('STARTEK_ACPL_TIMEOUT_SECONDS', 20),

    'wallet_cache_minutes' => (int) env('STARTEK_ACPL_WALLET_CACHE_MINUTES', 15),
];
