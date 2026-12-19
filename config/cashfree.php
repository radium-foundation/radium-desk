<?php

return [
    'client_secret' => env('CASHFREE_CLIENT_SECRET'),
    'verify_signature' => filter_var(env('CASHFREE_VERIFY_SIGNATURE', false), FILTER_VALIDATE_BOOLEAN),
    'system_user_email' => env('CASHFREE_SYSTEM_USER_EMAIL', 'superadmin@radium.local'),

    /*
    |--------------------------------------------------------------------------
    | Cashfree Payments API (read-only)
    |--------------------------------------------------------------------------
    |
    | Used by one-time missed-webhook heal / external reconciliation. Separate
    | from CASHFREE_CLIENT_SECRET (webhook HMAC only). GET order + payments only.
    |
    */
    'api' => [
        'app_id' => env('CASHFREE_APP_ID'),
        'secret' => env('CASHFREE_API_SECRET'),
        'base_url' => env('CASHFREE_API_BASE_URL', 'https://api.cashfree.com/pg'),
        'version' => env('CASHFREE_API_VERSION', '2026-01-01'),
        'connect_timeout_seconds' => max(1, (int) env('CASHFREE_API_CONNECT_TIMEOUT_SECONDS', 5)),
        'timeout_seconds' => max(1, (int) env('CASHFREE_API_TIMEOUT_SECONDS', 15)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Payment persistence contention retries
    |--------------------------------------------------------------------------
    |
    | Retries MySQL deadlock (1213) and lock-wait timeout (1205) while creating
    | Desk orders from PAYMENT_SUCCESS webhooks. Duplicate protection still runs
    | on every attempt via cashfree_payment_id / processed sibling checks.
    |
    */
    'persist_retry' => [
        'max_attempts' => max(1, (int) env('CASHFREE_PERSIST_RETRY_MAX_ATTEMPTS', 3)),
        'sleep_milliseconds' => max(0, (int) env('CASHFREE_PERSIST_RETRY_SLEEP_MS', 100)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Deferred dashboard_broadcast (emergency CPU mitigation)
    |--------------------------------------------------------------------------
    |
    | When false, Cashfree deferred triples still enqueue/run automation_monitor
    | and radiumbox_enrichment, but dashboard_broadcast is not written and any
    | leftover pending row is a no-op. Operator / assignment broadcasts are
    | unaffected. Set true to restore Cashfree live-row fan-out.
    |
    */
    'deferred_dashboard_broadcast_enabled' => filter_var(
        env('CASHFREE_DEFERRED_DASHBOARD_BROADCAST_ENABLED', false),
        FILTER_VALIDATE_BOOLEAN
    ),

    /*
    |--------------------------------------------------------------------------
    | Automatic missing-order recovery
    |--------------------------------------------------------------------------
    |
    | Periodically replays only integrity-classified "recoverable" failed
    | PAYMENT_SUCCESS webhooks. Ira/admin are notified only when recovery fails.
    |
    */
    'auto_recover' => [
        'enabled' => filter_var(env('CASHFREE_AUTO_RECOVER_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'schedule_interval_minutes' => max(1, (int) env('CASHFREE_AUTO_RECOVER_INTERVAL_MINUTES', 10)),
        'max_per_run' => max(1, (int) env('CASHFREE_AUTO_RECOVER_MAX_PER_RUN', 20)),
        'business_hours_start' => max(0, min(23, (int) env('CASHFREE_AUTO_RECOVER_BUSINESS_HOURS_START', 8))),
        'business_hours_end' => max(1, min(24, (int) env('CASHFREE_AUTO_RECOVER_BUSINESS_HOURS_END', 19))),
        'off_hours_minute' => max(0, min(59, (int) env('CASHFREE_AUTO_RECOVER_OFF_HOURS_MINUTE', 7))),
        'timezone' => env('CASHFREE_AUTO_RECOVER_TIMEZONE', 'Asia/Kolkata'),
    ],

    /*
    |--------------------------------------------------------------------------
    | One-time missed-webhook batch heal
    |--------------------------------------------------------------------------
    |
    | `allowlist` = Aug 7 2026 cohort (permanent until that heal is retired).
    | `gap_allowlist` = removable one-time 403 webhook-gap targets (Aug 10 2026).
    | `extra_allowlist` = temporary operator list from the environment. Empty by
    | default. Those IDs are not healed unless `--order=` names them. Clear the
    | env value after the targeted heal completes.
    | Clear `gap_allowlist` after that recovery completes.
    |
    */
    'missed_batch_heal' => [
        'batch_id' => 'aug7-2026-missed-webhook',
        'gap_batch_id' => 'aug10-2026-403-webhook-gap',
        'extra_batch_id' => (static function (): string {
            $batchId = trim((string) env('CASHFREE_MISSED_BATCH_HEAL_EXTRA_BATCH_ID', 'manual-missed-webhook-heal'));

            return $batchId !== '' ? $batchId : 'manual-missed-webhook-heal';
        })(),
        'extra_allowlist' => (static function (): array {
            $tokens = explode(',', (string) env('CASHFREE_MISSED_BATCH_HEAL_EXTRA_ALLOWLIST', ''));
            $ids = [];

            foreach ($tokens as $token) {
                $id = strtoupper(trim($token));

                if ($id === '') {
                    continue;
                }

                $ids[$id] = $id;
            }

            return array_values($ids);
        })(),
        'lock_seconds' => max(30, (int) env('CASHFREE_MISSED_BATCH_HEAL_LOCK_SECONDS', 120)),
        'allowlist' => [
            'RD3478381',
            'RD3478382',
            'RD3478386',
            'RD3478387',
            'RD3478388',
            'RD3478391',
            'RD3478397',
        ],
        // Temporary: 403 LiteSpeed outage ~10:30–10:48 IST 2026-08-10.
        // Remove this list after targeted heal execute completes.
        'gap_allowlist' => [
            'RD3483194',
            'RD3483195',
            'RD3483198',
            'RD3483199',
            'RD3483200',
            'RD3483203',
            'RD3483205',
            'RD3483210',
            'RD3483211',
            'RD3483228',
            'RD3483229',
            'RD3483231',
            'RD3483238',
            'RD3483240',
            'RD3483241',
            'RD3483242',
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Silent dropped Cashfree webhook watchdog (P16 / RadiumDesk-P-04-14)
    |--------------------------------------------------------------------------
    |
    | Paid commerce orders with no Desk order. Default off. The existing
    | watchdog:send-critical-alerts command delivers the alert when enabled.
    |
    */
    'watchdog_commerce_missing_order' => [
        'enabled' => filter_var(
            env('CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'channels' => (static function (): array {
            $tokens = explode(',', (string) env('CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_CHANNELS', 'rdservice_in'));
            $channels = [];

            foreach ($tokens as $token) {
                $channel = strtolower(trim($token));

                if ($channel === '') {
                    continue;
                }

                $channels[$channel] = $channel;
            }

            return array_values($channels);
        })(),
        'min_age_minutes' => max(10, (int) env('CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_MIN_AGE_MINUTES', 10)),
        'lookback_hours' => max(1, (int) env('CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_LOOKBACK_HOURS', 48)),
        'sample_limit' => min(5, max(1, (int) env('CASHFREE_WATCHDOG_COMMERCE_MISSING_ORDER_SAMPLE_LIMIT', 5))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Silent dropped Cashfree webhook auto-heal (P16 / RadiumDesk-P-04-14)
    |--------------------------------------------------------------------------
    |
    | Scheduled recovery for paid commerce orders whose webhook never arrived.
    | Default off. Age window cannot race a live webhook (10 minutes) and cannot
    | walk historical backlog (24 hours). At most 5 orders per run.
    |
    */
    'auto_heal_missing_webhooks' => [
        'enabled' => filter_var(
            env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'notify_telegram' => filter_var(
            env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_NOTIFY_TELEGRAM', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'channels' => (static function (): array {
            $tokens = explode(',', (string) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_CHANNELS', 'rdservice_in'));
            $channels = [];

            foreach ($tokens as $token) {
                $channel = strtolower(trim($token));

                if ($channel === '') {
                    continue;
                }

                $channels[$channel] = $channel;
            }

            return array_values($channels);
        })(),
        'min_age_minutes' => max(10, (int) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_MIN_AGE_MINUTES', 10)),
        'max_age_hours' => min(24, max(1, (int) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_MAX_AGE_HOURS', 24))),
        'max_per_run' => min(5, max(1, (int) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_MAX_PER_RUN', 5))),
        'max_attempts' => max(1, (int) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_MAX_ATTEMPTS', 3)),
        'schedule_interval_minutes' => max(1, (int) env('CASHFREE_AUTO_HEAL_MISSING_WEBHOOK_INTERVAL_MINUTES', 15)),
    ],

    /*
    |--------------------------------------------------------------------------
    | Legacy import Cashfree payment reconciliation (P-04-10-198)
    |--------------------------------------------------------------------------
    |
    | Post-import queue: verify Cashfree before Desk payment authority is set.
    | Does not bulk-scan pre-existing legacy populations (118 AMBIGUOUS / 15 NO_CF).
    |
    */
    'legacy_payment_reconciliation' => [
        'enabled' => filter_var(
            env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'execution_enabled' => filter_var(
            env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_EXECUTION_ENABLED', false),
            FILTER_VALIDATE_BOOLEAN,
        ),
        'schedule_interval_minutes' => max(1, (int) env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_INTERVAL_MINUTES', 5)),
        'schedule_max_per_run' => max(1, (int) env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_MAX_PER_RUN', 10)),
        'max_attempts' => max(1, (int) env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_MAX_ATTEMPTS', 12)),
        'retry_base_minutes' => max(1, (int) env('CASHFREE_LEGACY_PAYMENT_RECONCILIATION_RETRY_BASE_MINUTES', 15)),
    ],
];
