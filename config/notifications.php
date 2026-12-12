<?php

return [
    'minimal_in_app_mode' => env('NOTIFICATIONS_MINIMAL_IN_APP_MODE', true),

    'low_stock_threshold' => (int) env('NOTIFICATIONS_LOW_STOCK_THRESHOLD', 5),

    'shiprocket_admin_threshold' => (float) env('NOTIFICATIONS_SHIPROCKET_ADMIN_THRESHOLD', 1000),

    'shiprocket_superadmin_threshold' => (float) env('NOTIFICATIONS_SHIPROCKET_SUPERADMIN_THRESHOLD', 500),

    'acpl_shipra_threshold' => (float) env('NOTIFICATIONS_ACPL_SHIPRA_THRESHOLD', 10000),

    'acpl_superadmin_threshold' => (float) env('NOTIFICATIONS_ACPL_SUPERADMIN_THRESHOLD', 5000),
];