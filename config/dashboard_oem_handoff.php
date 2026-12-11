<?php

return [
    /**
     * Master gate for dashboard OEM handoff sessions (serial + optional Mantra result return).
     */
    'enabled' => filter_var(env('DASHBOARD_OEM_HANDOFF_ENABLED', false), FILTER_VALIDATE_BOOL),

    /**
     * When false (default), extension may prefill Mantra only; DOM result capture is rejected server-side.
     */
    'mantra_result_capture_enabled' => filter_var(
        env('DASHBOARD_OEM_HANDOFF_MANTRA_CAPTURE', false),
        FILTER_VALIDATE_BOOL,
    ),

    /**
     * When false (default), Morpho extension prefill only; DOM result capture is rejected server-side.
     */
    'morpho_result_capture_enabled' => filter_var(
        env('DASHBOARD_OEM_HANDOFF_MORPHO_CAPTURE', false),
        FILTER_VALIDATE_BOOL,
    ),

    /**
     * When false (default), Startek ACPL desk-live lookup capture is rejected server-side.
     */
    'startek_result_capture_enabled' => filter_var(
        env('DASHBOARD_OEM_HANDOFF_STARTEK_CAPTURE', false),
        FILTER_VALIDATE_BOOL,
    ),

    'session_ttl_seconds' => (int) env('DASHBOARD_OEM_HANDOFF_SESSION_TTL_SECONDS', 600),

    'start_rate_limit_per_minute' => (int) env('DASHBOARD_OEM_HANDOFF_START_RATE_LIMIT', 20),

    /**
     * Hours after session expiry (or review) before eligible rows may be pruned.
     */
    'prune_grace_hours_after_expiry' => (int) env('DASHBOARD_OEM_HANDOFF_PRUNE_GRACE_HOURS', 24),

    /**
     * Scheduler gate for session retention cleanup (independent of handoff feature flag).
     */
    'prune_enabled' => filter_var(env('DASHBOARD_OEM_HANDOFF_PRUNE_ENABLED', false), FILTER_VALIDATE_BOOL),

    /**
     * When false (default), confirming an OEM capture does not write subscription expiry to service references.
     */
    'expiry_persist_enabled' => filter_var(
        env('DASHBOARD_OEM_HANDOFF_EXPIRY_PERSIST', false),
        FILTER_VALIDATE_BOOL,
    ),

    /**
     * When false (default), confirming OEM capture does not allocate AW-DD-MM-YY-NN suggestions.
     */
    'service_reference_suggestion_enabled' => filter_var(
        env('DASHBOARD_OEM_HANDOFF_SERVICE_REFERENCE_SUGGEST', false),
        FILTER_VALIDATE_BOOL,
    ),
];
