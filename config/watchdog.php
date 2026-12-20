<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Owner business watchdog (Phase 1)
    |--------------------------------------------------------------------------
    |
    | Silent unless urgent. Off until OWNER_WATCHDOG_ENABLED=true.
    | --dry-run still evaluates and prints, and never sends Telegram.
    |
    */

    'enabled' => (bool) env('OWNER_WATCHDOG_ENABLED', false),

    'timezone' => 'Asia/Kolkata',

    'baseline_days' => 90,

    'drop_threshold_ratio' => 0.30,

    'min_baseline_for_drop' => 4.0,

    'recovery_ratio' => 0.50,

    'surge_multiplier' => 2.5,

    'surge_extra_floors' => [
        '00:00-08:00' => 12,
        '08:00-10:00' => 15,
        '10:00-12:00' => 15,
        '12:00-14:00' => 15,
        '14:00-17:00' => 15,
        '17:00-20:00' => 15,
    ],

    'product_surge_multiplier' => 3.0,

    'product_surge_min_orders' => 15,

    'site_health_consecutive_failures' => 2,

    'http_timeout_seconds' => 8,

    'telegram_line_width' => 27,

    'monitored_sites' => [
        [
            'name' => 'radiumbox.com',
            'url' => 'https://radiumbox.com/rd-service/online-register-biometric-device',
        ],
        [
            'name' => 'rdservice.in',
            'url' => 'https://rdservice.in/',
        ],
        [
            'name' => 'rdservice.net',
            'url' => 'https://rdservice.net/',
        ],
    ],

];
