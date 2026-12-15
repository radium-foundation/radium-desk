<?php

use App\Enums\OperationalAlertType;
use Database\Seeders\RolePermissionSeeder;

return [

    /*
    |--------------------------------------------------------------------------
    | Low-stock alerts (serialized SKUs)
    | Flat low_stock_threshold is retained for compatibility. Dispatch uses
    | 7-day cover (lookback average daily sale qty × cover days), Delhi only,
    | unless the product has a manual reorder_level.
    |--------------------------------------------------------------------------
    */
    'low_stock_threshold' => (int) env('OPERATIONAL_ALERT_LOW_STOCK_THRESHOLD', 10),

    'low_stock_branch_codes' => array_values(array_filter(array_map(
        static fn (string $code): string => strtoupper(trim($code)),
        explode(',', (string) env('OPERATIONAL_ALERT_LOW_STOCK_BRANCH_CODES', 'DELHI-RETAIL')),
    ))),

    'low_stock_cover_days' => (int) env('OPERATIONAL_ALERT_LOW_STOCK_COVER_DAYS', 7),

    'low_stock_lookback_days' => (int) env('OPERATIONAL_ALERT_LOW_STOCK_LOOKBACK_DAYS', 30),

    /*
    |--------------------------------------------------------------------------
    | ACPL / Startek OEM wallet low-balance threshold (INR)
    |--------------------------------------------------------------------------
    */
    'acpl_wallet_low_threshold' => (float) env('OPERATIONAL_ALERT_ACPL_WALLET_THRESHOLD', 5000),

    /*
    |--------------------------------------------------------------------------
    | Cooldown windows (hours) per alert family
    |--------------------------------------------------------------------------
    */
    'cooldown_hours' => [
        OperationalAlertType::LowStock->value => 24,
        OperationalAlertType::ShiprocketException->value => 12,
        OperationalAlertType::Acpl->value => 12,
        OperationalAlertType::CashEntry->value => 6,
        OperationalAlertType::ChannelIngestRejected->value => 24,
    ],

    /*
    |--------------------------------------------------------------------------
    | Role slugs (Spatie) — audit map for operational in-app alerts.
    | Desk does not seed literal "inventory", "dispatch", "finance" roles;
    | hardware_team ≈ inventory/dispatch, operations_admin ≈ operations lead,
    | admin / superadmin ≈ finance + fallback.
    |--------------------------------------------------------------------------
    */
    'roles' => [
        OperationalAlertType::LowStock->value => [
            RolePermissionSeeder::ROLE_HARDWARE_TEAM,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ],
        OperationalAlertType::ShiprocketException->value => [
            RolePermissionSeeder::ROLE_HARDWARE_TEAM,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ],
        OperationalAlertType::Acpl->value => [
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ],
        OperationalAlertType::CashEntry->value => [
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ],
        OperationalAlertType::ChannelIngestRejected->value => [
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_SUPERADMIN,
        ],
    ],

    'fallback_roles' => [
        RolePermissionSeeder::ROLE_ADMIN,
        RolePermissionSeeder::ROLE_SUPERADMIN,
    ],

    /*
    |--------------------------------------------------------------------------
    | Never target general support / agent-facing roles for ops alerts
    |--------------------------------------------------------------------------
    */
    'excluded_roles' => [
        RolePermissionSeeder::ROLE_AGENT,
        RolePermissionSeeder::ROLE_SUPPORT_SPECIALIST,
        RolePermissionSeeder::ROLE_CUSTOMER_COORDINATOR,
        RolePermissionSeeder::ROLE_ESCALATION_SPECIALIST,
    ],

];
