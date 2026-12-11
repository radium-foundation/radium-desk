<?php

namespace App\Services\ZeptoMail;

use Illuminate\Http\Request;

final class ZeptomailWebhookAuthVerifier
{
    public function configuredSecret(): ?string
    {
        $secret = config('inbound_email.zeptomail.webhook_secret');

        return is_string($secret) && $secret !== '' ? $secret : null;
    }

    public function verify(Request $request): int
    {
        $secret = $this->configuredSecret();
        if ($secret === null) {
            return 503;
        }

        $header = (string) $request->header('X-ZeptoMail-Webhook-Secret', '');
        $query = (string) $request->query('token', '');
        $provided = $header !== '' ? $header : $query;

        if ($provided === '' || ! hash_equals($secret, $provided)) {
            return 401;
        }

        return 200;
    }
}