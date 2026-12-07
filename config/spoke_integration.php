<?php

/*
| Spoke sites authenticate to Desk with the same Bearer token Desk already
| sends to /api/integrations/v1/* on radiumbox.com, rdservice.in, and
| rdservice.net. The ingest endpoint fails closed when none are configured.
*/

$tokens = [
    env('DESK_ORDER_API_TOKEN'),
    env('RDSERVICE_IN_DESK_TOKEN'),
    env('RADIUMBOX_STOREFRONT_DESK_TOKEN'),
    env('RDSERVICE_NET_DESK_TOKEN'),
];

$normalized = [];

foreach ($tokens as $token) {
    if (! is_string($token)) {
        continue;
    }

    $token = trim($token);

    if ($token !== '') {
        $normalized[$token] = $token;
    }
}

return [
    'tokens' => array_values($normalized),
];
