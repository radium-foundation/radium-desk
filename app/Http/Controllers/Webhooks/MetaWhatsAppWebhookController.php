<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\WhatsAppCloud\MetaWhatsAppSignatureVerifier;
use App\Services\WhatsAppCloud\WhatsAppCloudWebhookProcessor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetaWhatsAppWebhookController extends Controller
{
    public function __construct(
        private readonly MetaWhatsAppSignatureVerifier $signatureVerifier,
        private readonly WhatsAppCloudWebhookProcessor $processor,
    ) {}

    public function verify(Request $request): Response|JsonResponse
    {
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $expected = (string) config('whatsapp_cloud.verify_token');

        if ($mode !== 'subscribe' || $challenge === '' || $expected === '' || ! hash_equals($expected, $token)) {
            return response('Forbidden', 403);
        }

        return response($challenge, 200)->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function handle(Request $request): JsonResponse
    {
        if (! config('whatsapp_cloud.enabled')) {
            return response()->json(['status' => 'disabled']);
        }

        if (! $this->signatureVerifier->verify($request)) {
            return response()->json(['error' => 'invalid_signature'], 403);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();
        $this->processor->process($payload);

        return response()->json(['ok' => true]);
    }
}