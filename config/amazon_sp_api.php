<?php

return [

    /*
    | Amazon Selling Partner API (India settlements). Default off so production
    | can deploy before KVM8 .env credentials are added. Never log client_secret,
    | refresh_token, or access_token.
    */
    'enabled' => (bool) env('AMAZON_SP_API_ENABLED', false),

    'client_id' => env('AMAZON_SP_API_CLIENT_ID', ''),

    'client_secret' => env('AMAZON_SP_API_CLIENT_SECRET', ''),

    'refresh_token' => env('AMAZON_SP_API_REFRESH_TOKEN', ''),

    'marketplace_id' => env('AMAZON_SP_API_MARKETPLACE_ID', 'A21TJRUUN4KGV'),

    'endpoint' => rtrim((string) env('AMAZON_SP_API_ENDPOINT', 'https://sellingpartnerapi-eu.amazon.com'), '/'),

    'lwa_token_url' => env('AMAZON_SP_API_LWA_TOKEN_URL', 'https://api.amazon.com/auth/o2/token'),

    'timeout_seconds' => (int) env('AMAZON_SP_API_TIMEOUT_SECONDS', 30),

    'default_sync_days' => (int) env('AMAZON_SP_API_SYNC_DAYS', 90),

    'leak_threshold_days' => (int) env('AMAZON_SP_API_LEAK_THRESHOLD_DAYS', 45),

];
