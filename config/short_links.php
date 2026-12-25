<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Self-hosted ra8 short links
    |--------------------------------------------------------------------------
    |
    | Keep enabled=false until the Short-io CSV is imported and DNS for the
    | short domain points at Desk. While disabled, shorten() returns the
    | original URL so WhatsApp / email / Customer 360 flows stay unchanged.
    |
    */

    'enabled' => (bool) env('SHORT_LINK_ENABLED', false),

    'domain' => env('SHORT_LINK_DOMAIN', 'ra8.in'),

    'scheme' => env('SHORT_LINK_SCHEME', 'https'),

    'root_redirect_url' => env('SHORT_LINK_ROOT_REDIRECT_URL', 'https://radiumbox.com'),

];
