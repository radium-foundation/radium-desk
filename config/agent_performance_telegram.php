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

    'group_chat_id' => env('AGENT_PERFORMANCE_TELEGRAM_GROUP_CHAT_ID'),

    // Private owner DM for daily (18:30) and weekly (Mon 10:05) only.
    // The team-group leaderboard is unchanged. Monthly and FY DMs stay full.
    'owner_compact_mode' => (bool) env('AGENT_PERFORMANCE_TELEGRAM_OWNER_COMPACT_MODE', true),

];
