<?php

return [
    'enabled' => (bool) env('HARDWARE_SHIPMENT_TRACKING_SYNC_ENABLED', true),

    'batch_size' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_BATCH_SIZE', 50)),

    'awb_cooldown_hours' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_AWB_COOLDOWN_HOURS', 6)),

    'stale_hours' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_STALE_HOURS', 48)),

    'batch_lock_seconds' => max(30, (int) env('HARDWARE_SHIPMENT_TRACKING_BATCH_LOCK_SECONDS', 300)),

    'batch_lock_key' => 'hardware.shipment_tracking.batch',

    'on_demand_cooldown_minutes' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_ON_DEMAND_COOLDOWN_MINUTES', 15)),

    'on_demand_rate_limit_per_minute' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_ON_DEMAND_RATE_LIMIT', 12)),

    'schedule_interval_hours' => max(1, (int) env('HARDWARE_SHIPMENT_TRACKING_SCHEDULE_INTERVAL_HOURS', 2)),
];
