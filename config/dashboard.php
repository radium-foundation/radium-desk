<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Dashboard Live Update Mode
    |--------------------------------------------------------------------------
    |
    | poll   — 30-second HTTP polling only (legacy behaviour)
    | reverb — Laravel Reverb WebSocket updates only
    | auto   — Reverb with automatic fallback to polling on disconnect
    |
    */

    'live_mode' => env('DASHBOARD_LIVE_MODE', 'auto'),

    /*
    |--------------------------------------------------------------------------
    | Polling Interval (milliseconds)
    |--------------------------------------------------------------------------
    |
    | Used when live_mode is "poll", or as a fallback when Reverb disconnects
    | in "auto" mode.
    |
    */

    'poll_interval_ms' => (int) env('DASHBOARD_POLL_INTERVAL_MS', 30000),

    /*
    |--------------------------------------------------------------------------
    | Service Cases Page Sizes
    |--------------------------------------------------------------------------
    |
    | Initial rows on dashboard render (e.g. 35). Each "Load More" click
    | appends service_cases_load_more_size rows (e.g. 25). Live refresh
    | requests use the current loaded count.
    |
    */

    'service_cases_page_size' => (int) env('DASHBOARD_SERVICE_CASES_PAGE_SIZE', 35),

    'service_cases_load_more_size' => (int) env('DASHBOARD_SERVICE_CASES_LOAD_MORE_SIZE', 25),

    /*
    |--------------------------------------------------------------------------
    | Operations Workspace Soft Switch (Phase 1)
    |--------------------------------------------------------------------------
    |
    | When true, queue/KPI links that stay on /dashboard soft-switch the
    | service-cases panel via AJAX + History API instead of a full reload.
    | Set false to restore legacy full-page navigation (rollback).
    |
    */

    'operations_workspace_soft_switch' => (bool) env('DASHBOARD_OPERATIONS_WORKSPACE_SOFT_SWITCH', true),

    /*
    |--------------------------------------------------------------------------
    | Operations Workspace Phase 2 — Embedded Listings
    |--------------------------------------------------------------------------
    |
    | When true, Total Active Cases and Refunds KPIs soft-switch into embedded
    | listing panels on the Dashboard. Set false to restore full navigation to
    | /incidents and /refunds (Phase 1 soft-switch for case queues remains).
    |
    */

    'operations_workspace_phase2_embed' => (bool) env('DASHBOARD_OPERATIONS_WORKSPACE_PHASE2_EMBED', true),

    /*
    |--------------------------------------------------------------------------
    | Operations Workspace Phase 3 — Native Dashboard Layouts
    |--------------------------------------------------------------------------
    |
    | When true, Active Cases and Refunds use native Dashboard Operations
    | Workspace chrome (same visual language as Ready Queue). Set false to
    | restore Phase 2 legacy listing markup inside the embed host.
    |
    */

    'operations_workspace_phase3_native' => (bool) env('DASHBOARD_OPERATIONS_WORKSPACE_PHASE3_NATIVE', true),

    /*
    |--------------------------------------------------------------------------
    | Operator Dashboard Snapshot Cache
    |--------------------------------------------------------------------------
    |
    | Cross-request cache for the active-incident hydrate used by KPI strip,
    | filter counts, and service-case rows. Shared cache stores a plain-array
    | projection (never Eloquent models). TTL is clamped to 15–30 seconds.
    |
    */

    'snapshot_cache_enabled' => (bool) env('DASHBOARD_SNAPSHOT_CACHE_ENABLED', true),

    'snapshot_cache_ttl_seconds' => (int) env('DASHBOARD_SNAPSHOT_CACHE_TTL_SECONDS', 30),

    /*
    |--------------------------------------------------------------------------
    | Live refresh KPI / queue chip cache (F5 burst protection)
    |--------------------------------------------------------------------------
    |
    | Shared global filter-chip counts and operational open/waiting KPIs during
    | GET /dashboard/live polls. TTL is clamped to 10–15 seconds. Keys include
    | viewer and assignee so scoped "My Work" counts never leak across users.
    |
    */

    'live_refresh_kpi_cache_seconds' => (int) env('DASHBOARD_LIVE_REFRESH_KPI_CACHE_SECONDS', 12),

    /*
    |--------------------------------------------------------------------------
    | Slow-Changing Dashboard Scalars Cache
    |--------------------------------------------------------------------------
    |
    | Caches Order / User / AuditLog table COUNTs used by admin KPI stats.
    | TTL is clamped to 15–60 seconds. Invalidation is TTL-based.
    |
    */

    'slow_scalars_cache_ttl_seconds' => (int) env('DASHBOARD_SLOW_SCALARS_CACHE_TTL_SECONDS', 30),

    'audit_log_count_last_known_ttl_seconds' => (int) env('DASHBOARD_AUDIT_LOG_COUNT_LAST_KNOWN_TTL_SECONDS', 86400),

    'audit_log_count_refresh_lock_seconds' => (int) env('DASHBOARD_AUDIT_LOG_COUNT_REFRESH_LOCK_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Hardware dashboard async counts cache
    |--------------------------------------------------------------------------
    |
    | Versioned TTL for hardware workspace filter/scope counts. Mutations bump
    | filterCountsVersion(), so idle polling can reuse a count for a few minutes.
    | 240 seconds sits inside the 3–5 minute window. Override with
    | DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS.
    |
    */

    'hardware_counts_ttl_seconds' => (int) env('DASHBOARD_HARDWARE_COUNTS_TTL_SECONDS', 240),

    'hardware_counts_last_known_ttl_seconds' => (int) env('DASHBOARD_HARDWARE_COUNTS_LAST_KNOWN_TTL_SECONDS', 86400),

    'hardware_chip_refresh_lock_seconds' => (int) env('DASHBOARD_HARDWARE_CHIP_REFRESH_LOCK_SECONDS', 120),

    /*
    | Ordered Needs Action identifier list. Short TTL, with a last-known copy
    | used when the short key expires and no fulfilment change has invalidated it.
    | Unset env keeps the 90 second default. No production .env edit is required.
    */
    'hardware_needs_action_ids_ttl_seconds' => (int) env('DASHBOARD_HARDWARE_NEEDS_ACTION_IDS_TTL_SECONDS', 90),

    /*
    |--------------------------------------------------------------------------
    | Hardware stuck orders KPI snapshot (stale-while-revalidate)
    |--------------------------------------------------------------------------
    */

    'hardware_stuck_snapshot_ttl_seconds' => (int) env('DASHBOARD_HARDWARE_STUCK_SNAPSHOT_TTL_SECONDS', 30),

    'hardware_stuck_last_known_ttl_seconds' => (int) env('DASHBOARD_HARDWARE_STUCK_LAST_KNOWN_TTL_SECONDS', 86400),

    'hardware_stuck_refresh_lock_seconds' => (int) env('DASHBOARD_HARDWARE_STUCK_REFRESH_LOCK_SECONDS', 120),

    /*
    |--------------------------------------------------------------------------
    | Hardware dashboard row loading
    |--------------------------------------------------------------------------
    |
    | Visible page size is the whitelisted hw_per_page query param (25, 50,
    | or 100; default 25). Skeleton rows on the deferred shell use
    | hardware_skeleton_row_count (not real data).
    |
    */

    'hardware_rows_first_chunk' => max(1, (int) env('DASHBOARD_HARDWARE_ROWS_FIRST_CHUNK', 4)),
    'hardware_rows_chunk_size' => max(1, (int) env('DASHBOARD_HARDWARE_ROWS_CHUNK_SIZE', 3)),
    'hardware_rows_page_cache_max' => max(2, (int) env('DASHBOARD_HARDWARE_ROWS_PAGE_CACHE_MAX', 6)),

    'hardware_rows_initial_per_page' => max(1, (int) env('DASHBOARD_HARDWARE_ROWS_INITIAL_PER_PAGE', 10)),
    'hardware_rows_per_page' => max(1, (int) env('DASHBOARD_HARDWARE_ROWS_PER_PAGE', 40)),
    'hardware_skeleton_row_count' => max(1, (int) env('DASHBOARD_HARDWARE_SKELETON_ROW_COUNT', 10)),
    'hardware_search_debounce_ms' => max(0, (int) env('DASHBOARD_HARDWARE_SEARCH_DEBOUNCE_MS', 300)),

    /*
    | Per-user ceiling for GET /dashboard/hardware/rows. Progressive refresh is
    | two sequential calls, and realtime refresh is at most once per 5s, so 20/min
    | would throttle a normal open workspace. Overlapping calls wait up to 2 seconds
    | for the in-flight request instead of failing immediately. This cap stops a tight loop.
    */
    'hardware_rows_rate_limit_per_minute' => max(1, (int) env('DASHBOARD_HARDWARE_ROWS_RATE_LIMIT_PER_MINUTE', 40)),
    'hardware_rows_inflight_ttl_seconds' => max(5, (int) env('DASHBOARD_HARDWARE_ROWS_INFLIGHT_TTL_SECONDS', 30)),

    'universal_search_debounce_ms' => max(0, (int) env('DASHBOARD_UNIVERSAL_SEARCH_DEBOUNCE_MS', 350)),
    'universal_search_min_length' => max(1, (int) env('DASHBOARD_UNIVERSAL_SEARCH_MIN_LENGTH', 5)),

    /*
    |--------------------------------------------------------------------------
    | Last-captured KPI snapshot
    |--------------------------------------------------------------------------
    |
    | Per-user cache of the last computed KPI strip. Hardware workspace first
    | paint reads this instead of showing an em dash. Clamped to 15–30 minutes.
    |
    */

    'kpi_last_captured_ttl_seconds' => max(900, min(1800, (int) env('DASHBOARD_KPI_LAST_CAPTURED_TTL_SECONDS', 1200))),

    /*
    | Seconds after capture during which dashboard tab switches reuse the KPI
    | snapshot instead of recomputing MySQL aggregates (clamped 15–300).
    */
    'kpi_fresh_window_seconds' => max(15, min(300, (int) env('DASHBOARD_KPI_FRESH_WINDOW_SECONDS', 60))),

    /*
    |--------------------------------------------------------------------------
    | Hardware workspace Ably / Reverb hint
    |--------------------------------------------------------------------------
    |
    | Default on. Set false to stop HardwareWorkspaceUpdated. Fulfilment writes
    | do not depend on this broadcast. Polling clients ignore the event.
    |
    */

    'hardware_workspace_broadcast_enabled' => filter_var(
        env('REALTIME_HARDWARE_WORKSPACE_BROADCAST_ENABLED', true),
        FILTER_VALIDATE_BOOLEAN,
    ),

];
