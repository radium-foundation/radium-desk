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

    /*
    |--------------------------------------------------------------------------
    | Phase 2 — channel silence + reply pendency
    |--------------------------------------------------------------------------
    |
    | Still gated by OWNER_WATCHDOG_ENABLED. WhatsApp Red-Emergency mirror stays
    | off unless OWNER_WATCHDOG_WHATSAPP_MIRROR_ENABLED=true (default false).
    |
    */

    'whatsapp_mirror_enabled' => (bool) env('OWNER_WATCHDOG_WHATSAPP_MIRROR_ENABLED', false),

    'business_days' => [1, 2, 3, 4, 5, 6],

    'business_hours_start' => env('OWNER_WATCHDOG_BUSINESS_HOURS_START', '10:00'),

    'silence_business_hours_end' => env('OWNER_WATCHDOG_SILENCE_HOURS_END', '19:00'),

    'pendency_business_hours_end' => env('OWNER_WATCHDOG_PENDENCY_HOURS_END', '19:30'),

    'silence_baseline_days' => (int) env('OWNER_WATCHDOG_SILENCE_BASELINE_DAYS', 90),

    'silence_channels' => [
        'bonvoice' => [
            'window_minutes' => (int) env('OWNER_WATCHDOG_BONVOICE_SILENCE_MINUTES', 90),
            'baseline_floor' => (float) env('OWNER_WATCHDOG_BONVOICE_SILENCE_BASELINE', 3),
        ],
        'whatsapp' => [
            'window_minutes' => (int) env('OWNER_WATCHDOG_WHATSAPP_SILENCE_MINUTES', 90),
            'baseline_floor' => (float) env('OWNER_WATCHDOG_WHATSAPP_SILENCE_BASELINE', 5),
        ],
        'email' => [
            'window_minutes' => (int) env('OWNER_WATCHDOG_EMAIL_SILENCE_MINUTES', 120),
            'baseline_floor' => (float) env('OWNER_WATCHDOG_EMAIL_SILENCE_BASELINE', 3),
        ],
    ],

    'wa_pending_sla_minutes' => (int) env('OWNER_WATCHDOG_WA_PENDING_SLA_MINUTES', 30),

    'wa_pending_lookback_hours' => (int) env('OWNER_WATCHDOG_WA_PENDING_LOOKBACK_HOURS', 48),

    'wa_pending_warn_floor' => (int) env('OWNER_WATCHDOG_WA_PENDING_WARN_FLOOR', 15),

    'wa_pending_red_floor' => (int) env('OWNER_WATCHDOG_WA_PENDING_RED_FLOOR', 25),

    'email_pending_sla_minutes' => (int) env('OWNER_WATCHDOG_EMAIL_PENDING_SLA_MINUTES', 60),

    'email_pending_lookback_hours' => (int) env('OWNER_WATCHDOG_EMAIL_PENDING_LOOKBACK_HOURS', 48),

    'email_pending_warn_floor' => (int) env('OWNER_WATCHDOG_EMAIL_PENDING_WARN_FLOOR', 15),

    'email_pending_red_floor' => (int) env('OWNER_WATCHDOG_EMAIL_PENDING_RED_FLOOR', 25),

    'pendency_recovery_below' => (int) env('OWNER_WATCHDOG_PENDENCY_RECOVERY_BELOW', 10),

    'pendency_cooldown_minutes' => (int) env('OWNER_WATCHDOG_PENDENCY_COOLDOWN_MINUTES', 60),

    'pendency_worsen_ratio' => (float) env('OWNER_WATCHDOG_PENDENCY_WORSEN_RATIO', 0.50),

    'pendency_staff_names' => array_values(array_filter(array_map(
        static fn (string $name): string => trim($name),
        explode(',', (string) env(
            'OWNER_WATCHDOG_PENDENCY_STAFF_NAMES',
            'Dileep,Abhinav,Shubhanshi,Jyotsana',
        )),
    ), static fn (string $name): bool => $name !== '')),

    'pendency_staff_session_window_minutes' => (int) env(
        'OWNER_WATCHDOG_PENDENCY_STAFF_SESSION_WINDOW_MINUTES',
        30,
    ),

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
