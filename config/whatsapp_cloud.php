<?php

return [
    'enabled' => filter_var(env('META_WHATSAPP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'graph_version' => env('META_WHATSAPP_GRAPH_VERSION', 'v25.0'),
    'phone_number_id' => env('META_WHATSAPP_PHONE_NUMBER_ID'),
    'waba_id' => env('META_WHATSAPP_WABA_ID'),
    'access_token' => env('META_WHATSAPP_ACCESS_TOKEN'),
    'app_secret' => env('META_WHATSAPP_APP_SECRET'),
    'verify_token' => env('META_WHATSAPP_WEBHOOK_VERIFY_TOKEN'),
    'media_queue' => env('META_WHATSAPP_MEDIA_QUEUE', 'maintenance'),
    'max_media_bytes' => max(1, (int) env('META_WHATSAPP_MAX_MEDIA_BYTES', 26214400)),
    'video_retention_days' => max(1, (int) env('META_WHATSAPP_VIDEO_RETENTION_DAYS', 75)),
];