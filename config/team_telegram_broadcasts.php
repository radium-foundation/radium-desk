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

];
