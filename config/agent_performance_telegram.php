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
    // Daily leaderboard in the team group. Weekly, monthly, and FY follow group_enabled.
    'group_daily_enabled' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_GROUP_DAILY_ENABLED', false),

    'group_chat_id' => env('AGENT_PERFORMANCE_TELEGRAM_GROUP_CHAT_ID'),

    // Private owner DM. false is the full all-staff report for daily and weekly.
    // Monthly and FY stay full regardless of this switch.
    'owner_compact_mode' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_OWNER_COMPACT_MODE', false),

];
