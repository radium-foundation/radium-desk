<?php

return [

    /*
    |--------------------------------------------------------------------------
    | AI Provider
    |--------------------------------------------------------------------------
    |
    | Determines which AI provider implementation is used. Supported values:
    | null, openai, anthropic, gemini, local (future providers).
    |
    */

    'provider' => env('AI_PROVIDER', 'null'),

    'translation' => [
        'enabled' => (bool) env('INBOX_TRANSLATE_ENABLED', true),
        'provider' => env('INBOX_TRANSLATE_PROVIDER', 'auto'),
        'gemini_api_key' => env('GEMINI_API_KEY'),
        'gemini_model' => env('INBOX_TRANSLATE_GEMINI_MODEL', 'gemini-2.5-flash-lite'),
        'openai_api_key' => env('OPENAI_API_KEY'),
        'openai_model' => env('INBOX_TRANSLATE_OPENAI_MODEL', 'gpt-4o-mini'),
        'timeout_seconds' => (int) env('INBOX_TRANSLATE_TIMEOUT', 10),
    ],

];
