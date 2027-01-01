<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Agent performance Telegram
    |--------------------------------------------------------------------------
    |
    | All switches default off. Nothing is sent until a master flag and the
    | matching audience flag are both enabled outside this file.
    |
    */

    'enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_ENABLED', false),

    'superadmin_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_SUPERADMIN_ENABLED', false),

    'group_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_ENABLED', false),

    // When the group receives a period, the owner DM for that same period is skipped.
    // Each period has its own team-group switch (all default off).
    'group_daily_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_DAILY_ENABLED', false),

    'group_weekly_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_WEEKLY_ENABLED', false),

    'group_monthly_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_MONTHLY_ENABLED', false),

    'group_fy_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_FY_ENABLED', false),

    'group_chat_id' => env('AGENT_PERFORMANCE_TELEGRAM_GROUP_CHAT_ID'),

    // Private owner DM. false is the full all-staff report for daily and weekly.
    // Monthly and FY stay full regardless of this switch.
    'owner_compact_mode' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_OWNER_COMPACT_MODE', true),

];
