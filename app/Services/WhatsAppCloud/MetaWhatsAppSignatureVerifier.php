<?php

namespace App\Services\WhatsAppCloud;

use Illuminate\Http\Request;

class MetaWhatsAppSignatureVerifier
{
    public function verify(Request $request): bool
    {
        $secret = (string) config('whatsapp_cloud.app_secret');
        if ($secret === '') {
            return true;
        }

        $header = (string) $request->header('X-Hub-Signature-256', '');
        if ($header === '' || ! str_starts_with($header, 'sha256=')) {
            return false;
        }

        $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $secret);
        $provided = $header;

        return hash_equals($expected, $provided);
    }
}