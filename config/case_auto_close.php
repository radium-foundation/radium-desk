<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Agent-miss auto-close engine
    |--------------------------------------------------------------------------
    |
    | Default OFF. The scheduler registers the command, but the command no-ops
    | until this flag is explicitly enabled. Do not enable it from .env here.
    |
    */
    'engine_enabled' => (bool) env('CASE_AUTO_CLOSE_ENGINE_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Legacy backlog cleanup apply gate
    |--------------------------------------------------------------------------
    |
    | --apply is required as well. Default OFF, so a flagged command still
    | cannot close cases until this is turned on in code or config.
    |
    */
    'legacy_cleanup_apply_enabled' => (bool) env('CASE_LEGACY_BACKLOG_CLEANUP_APPLY_ENABLED', false),

    'batch_limit' => 100,

    'examine_limit' => 500,
];
