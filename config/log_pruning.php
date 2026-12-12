<?php

return [
    'enabled' => (bool) env('DESK_LOG_PRUNING_ENABLED', true),

    'chunk_size' => (int) env('DESK_LOG_PRUNE_CHUNK_SIZE', 2000),
    'sleep_ms' => (int) env('DESK_LOG_PRUNE_SLEEP_MS', 100),
    'max_chunks_per_table' => (int) env('DESK_LOG_PRUNE_MAX_CHUNKS', 250),

    'retention_days' => [
        'interakt_webhook_logs' => (int) env('DESK_PRUNE_INTERAKT_WEBHOOK_LOGS_DAYS', 30),
        'cashfree_webhook_logs' => (int) env('DESK_PRUNE_CASHFREE_WEBHOOK_LOGS_DAYS', 60),
        'bonvoice_webhook_logs' => (int) env('DESK_PRUNE_BONVOICE_WEBHOOK_LOGS_DAYS', 60),
        'outbox_events' => (int) env('DESK_PRUNE_OUTBOX_EVENTS_DAYS', 30),
        'notifications' => (int) env('DESK_PRUNE_NOTIFICATIONS_DAYS', 60),
        'notifications_read' => (int) env('DESK_PRUNE_NOTIFICATIONS_READ_DAYS', 30),
        'notifications_unread' => (int) env('DESK_PRUNE_NOTIFICATIONS_UNREAD_DAYS', 90),
        'audit_logs' => (int) env('DESK_PRUNE_AUDIT_LOGS_DAYS', 180),
    ],
];