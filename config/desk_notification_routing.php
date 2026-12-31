<?php

use App\Enums\OperationalAlertType;

return [

    /*
    |--------------------------------------------------------------------------
    | High-signal desk notification routing (active users matched by email)
    |--------------------------------------------------------------------------
    */
    'refund_manual_review_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(
            ',',
            (string) env(
                'DESK_NOTIFY_REFUND_MANUAL_REVIEW_EMAILS',
                env('WORKFORCE_LEAVE_APPROVER_EMAIL', 'shipra@radiumbox.com'),
            ),
        ),
    ))),

    'late_login_blocked_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(
            ',',
            (string) env(
                'DESK_NOTIFY_LATE_LOGIN_BLOCKED_EMAILS',
                env('WORKFORCE_LEAVE_APPROVER_EMAIL', 'shipra@radiumbox.com'),
            ),
        ),
    ))),

    'low_stock_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(
            ',',
            (string) env(
                'DESK_NOTIFY_LOW_STOCK_EMAILS',
                'dileep@radiumbox.com,avinash@radiumbox.com,superadmin@radium.local',
            ),
        ),
    ))),

    'shiprocket_rto_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(
            ',',
            (string) env(
                'DESK_NOTIFY_SHIPROCKET_RTO_EMAILS',
                'avinash@radiumbox.com,dileep@radiumbox.com,sumit@radiumbox.com',
            ),
        ),
    ))),

    'shiprocket_exception_emails' => array_values(array_filter(array_map(
        static fn (string $email): string => strtolower(trim($email)),
        explode(
            ',',
            (string) env(
                'DESK_NOTIFY_SHIPROCKET_EXCEPTION_EMAILS',
                env(
                    'DESK_NOTIFY_SHIPROCKET_RTO_EMAILS',
                    'avinash@radiumbox.com,dileep@radiumbox.com,sumit@radiumbox.com',
                ),
            ),
        ),
    ))),

    'operational_alerts' => [
        OperationalAlertType::LowStock->value => 'desk_notification_routing.low_stock_emails',
        OperationalAlertType::ShiprocketException->value => 'desk_notification_routing.shiprocket_exception_emails',
    ],

    'acpl_sync_failed' => [
        'failure_threshold' => max(1, (int) env('DESK_NOTIFY_ACPL_SYNC_FAILURE_THRESHOLD', 3)),
        'window_minutes' => max(1, (int) env('DESK_NOTIFY_ACPL_SYNC_FAILURE_WINDOW_MINUTES', 15)),
        'cooldown_minutes' => max(1, (int) env('DESK_NOTIFY_ACPL_SYNC_FAILURE_COOLDOWN_MINUTES', 60)),
    ],

    'ivr_persistent_bell_enabled' => filter_var(
        env('DESK_NOTIFY_IVR_PERSISTENT_BELL', false),
        FILTER_VALIDATE_BOOLEAN,
    ),

];
