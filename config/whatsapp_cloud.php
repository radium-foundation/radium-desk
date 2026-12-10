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
    'outbound_provider' => env('WHATSAPP_OUTBOUND_PROVIDER', 'interakt'),
    'offline_auto_reply_enabled' => filter_var(env('META_WHATSAPP_OFFLINE_AUTO_REPLY_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
    'offline_auto_reply_cooldown_hours' => max(1, (int) env('META_WHATSAPP_OFFLINE_AUTO_REPLY_COOLDOWN_HOURS', 12)),
    'offline_auto_reply_message' => env(
        'META_WHATSAPP_OFFLINE_AUTO_REPLY_MESSAGE',
        'Thank you for contacting RadiumBox Support. Our team is currently offline and will reply as soon as an agent comes online. Please share your Order ID or device Serial Number so we can assist you faster.',
    ),
    'quick_replies' => [
        'Could you please share your Order ID (e.g. RD-12345)?',
        'Please share your device Serial Number from the back of the scanner.',
        'You can download the RD Service driver here: https://www.radiumbox.in/downloads',
        'Thanks — I\'m checking with our technical team and will update you shortly.',
        'Glad we could help. Reply here anytime if you need further assistance.',
    ],
];