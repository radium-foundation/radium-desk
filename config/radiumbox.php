<?php

return [
    'enabled' => filter_var(env('RADIUMBOX_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'base_url' => rtrim((string) env('RADIUMBOX_BASE_URL', ''), '/'),

    /*
     * Retired. Production must stay false so Desk never calls
     * admin.radiumbox.com. Tests that still exercise the old client opt in.
     */
    'admin_fallback_enabled' => filter_var(env('RADIUMBOX_ADMIN_FALLBACK_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'timeout_seconds' => (int) env('RADIUMBOX_TIMEOUT_SECONDS', 5),

    'connect_timeout_seconds' => (int) env('RADIUMBOX_CONNECT_TIMEOUT_SECONDS', 3),

    'recovery' => [
        'enabled' => filter_var(env('RADIUMBOX_RECOVERY_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'stale_pending_minutes' => (int) env('RADIUMBOX_STALE_PENDING_MINUTES', 30),
        'schedule_limit' => (int) env('RADIUMBOX_RECOVERY_SCHEDULE_LIMIT', 50),
        'max_recovery_attempts' => (int) env('RADIUMBOX_MAX_RECOVERY_ATTEMPTS', 10),
        'schedule_interval_minutes' => (int) env('RADIUMBOX_RECOVERY_INTERVAL_MINUTES', 15),
    ],

    'auto_sync' => [
        'enabled' => filter_var(env('RADIUMBOX_AUTO_SYNC_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'min_interval_minutes' => (int) env('RADIUMBOX_AUTO_SYNC_MIN_INTERVAL_MINUTES', 30),
    ],

    /*
    | Short-lived cache for background (queue) order lookups. Dedupes recovery /
    | duplicate-job HTTP within the TTL. Set 0 to disable. Retriable failures
    | are never cached.
    */
    'background_lookup_cache_seconds' => (int) env('RADIUMBOX_BACKGROUND_LOOKUP_CACHE_SECONDS', 300),

    /*
    | Desk → radiumbox.com wallet refund credit. Uses the storefront integration
    | token/base URL from config/order_lookup.php (radiumbox_com spoke).
    */
    'wallet_refund_credit_enabled' => filter_var(env('RADIUMBOX_WALLET_REFUND_CREDIT_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'wallet_refund' => [
        'resolve_spoke_order_id' => filter_var(
            env('RADIUMBOX_WALLET_REFUND_RESOLVE_SPOKE_ORDER_ID', true),
            FILTER_VALIDATE_BOOLEAN,
        ),
    ],

    /*
    | Desk → radiumbox.com storefront catalog price sync. Uses the storefront
    | integration token/base URL from config/order_lookup.php (radiumbox_com spoke).
    | Default off until explicitly enabled in each environment.
    */
    'catalog_price_sync' => [
        'enabled' => filter_var(env('RADIUMBOX_CATALOG_PRICE_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Desk → radiumbox.com availability snapshots for owner-approved channel_sku_maps.
    | Requires Box catalog-availability ingest endpoint. Default off.
    | After enabling, restart queue workers (config:cache) so jobs see the flag.
    */
    'availability_sync' => [
        'enabled' => filter_var(env('RADIUMBOX_AVAILABILITY_SYNC_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    ],

    /*
    | Desk → radiumbox.com wallet refund reversal. Requires radiumbox.com to
    | deploy a matching integration endpoint first. Default off.
    */
    'wallet_refund_reversal_enabled' => filter_var(env('RADIUMBOX_WALLET_REFUND_REVERSAL_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    'payment_confirm' => [
        'enabled' => filter_var(env('RADIUMBOX_PAYMENT_CONFIRM_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        /*
         * legacy_cashfree_via_box — Box calls Cashfree (violates sole authority; default until Box ships v1 receiver).
         * desk_authoritative_v1 — Desk sends signed payment event; Box must not call Cashfree.
         */
        'contract' => (string) env('RADIUMBOX_PAYMENT_CONFIRM_CONTRACT', 'legacy_cashfree_via_box'),
        'connect_timeout_seconds' => (int) env('RADIUMBOX_PAYMENT_CONFIRM_CONNECT_TIMEOUT_SECONDS', 3),
        'timeout_seconds' => (int) env('RADIUMBOX_PAYMENT_CONFIRM_TIMEOUT_SECONDS', 15),
        'outbox_enabled' => filter_var(env('RADIUMBOX_PAYMENT_CONFIRM_OUTBOX_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'drain_on_enqueue' => filter_var(env('RADIUMBOX_PAYMENT_CONFIRM_DRAIN_ON_ENQUEUE', true), FILTER_VALIDATE_BOOLEAN),
        'authoritative' => [
            'path' => (string) env('RADIUMBOX_PAYMENT_AUTHORITATIVE_PATH', '/api/integrations/v1/desk/payment-events'),
            'signing_secret' => env('RADIUMBOX_PAYMENT_AUTHORITATIVE_SIGNING_SECRET'),
        ],
    ],

    'handoff_reconciliation' => [
        'enabled' => filter_var(env('RADIUMBOX_HANDOFF_RECONCILIATION_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'sla_minutes' => (int) env('RADIUMBOX_HANDOFF_RECONCILIATION_SLA_MINUTES', 15),
        'schedule_limit' => (int) env('RADIUMBOX_HANDOFF_RECONCILIATION_LIMIT', 25),
        'schedule_interval_minutes' => (int) env('RADIUMBOX_HANDOFF_RECONCILIATION_INTERVAL_MINUTES', 15),
    ],

    /*
    | Desk → RadiumBox statutory invoice receipt (P-31-78). Default disabled until Owner activation.
    */
    'statutory_receipt_publish' => [
        'enabled' => filter_var(env('RADIUMBOX_STATUTORY_RECEIPT_PUBLISH_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'schedule_on_issue' => filter_var(env('RADIUMBOX_STATUTORY_RECEIPT_SCHEDULE_ON_ISSUE', true), FILTER_VALIDATE_BOOLEAN),
        'allowed_invoice_ids' => \App\Services\RadiumBox\RadiumBoxStatutoryReceiptPublicationPolicy::parseAllowedInvoiceIdsFromEnv(
            env('RADIUMBOX_STATUTORY_RECEIPT_PUBLISH_ALLOWED_INVOICE_IDS'),
        ),
        'connect_timeout_seconds' => (int) env('RADIUMBOX_STATUTORY_RECEIPT_CONNECT_TIMEOUT_SECONDS', 3),
        'timeout_seconds' => (int) env('RADIUMBOX_STATUTORY_RECEIPT_TIMEOUT_SECONDS', 15),
    ],
];
