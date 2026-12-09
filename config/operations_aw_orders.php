<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AW- order daily Telegram summary (superadmin only)
    |--------------------------------------------------------------------------
    |
    | Previous IST calendar day AW- service-reference order counts. The 8 AM Ira
    | briefing includes this count. The artisan command stays for a manual send,
    | defaults off, and is not on the scheduler. Disabled runs write no receipt.
    |
    */

    'daily_telegram' => [
        'enabled' => (bool) env('AW_ORDER_DAILY_TELEGRAM_ENABLED', false),
        'schedule_time' => env('AW_ORDER_DAILY_TELEGRAM_TIME', '08:00'),
        'report_timezone' => env('AW_ORDER_DAILY_TELEGRAM_TIMEZONE', 'Asia/Kolkata'),
    ],

];
