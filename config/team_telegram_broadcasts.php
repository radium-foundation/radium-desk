<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Team leave and birthday Telegram broadcasts
    |--------------------------------------------------------------------------
    |
    | Both switches default off. The common group destination is the existing
    | agent performance group chat id. Nothing is sent until the matching
    | flag is enabled outside this file.
    |
    */

    'leave_enabled' => (bool) env('TEAM_LEAVE_TELEGRAM_ENABLED', false),

    'birthday_enabled' => (bool) env('TEAM_BIRTHDAY_TELEGRAM_ENABLED', false),

    /*
    | Shift-start no-login alert. Off until enabled. The exclusion list is a
    | comma-separated set of emails for this alert only.
    */
    'no_login_enabled' => (bool) env('TEAM_NO_LOGIN_TELEGRAM_ENABLED', false),

    // Team-group post for the no-login alert. The command and Auto Leave mark
    // stay on no_login_enabled. Private employee and owner DMs are a later phase.
    'no_login_group_enabled' => (bool) env('TEAM_TELEGRAM_NO_LOGIN_GROUP_ENABLED', false),

    'no_login_excluded_emails' => (string) env('TEAM_NO_LOGIN_TELEGRAM_EXCLUDED_EMAILS', ''),

];
