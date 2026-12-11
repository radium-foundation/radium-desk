<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Services\ZeptoMail\ZeptomailWebhookAuthVerifier;
use App\Services\ZeptoMail\ZeptomailWebhookProcessorService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ZeptomailWebhookController extends Controller
{
    public function __construct(
        private readonly ZeptomailWebhookAuthVerifier $authVerifier,
        private readonly ZeptomailWebhookProcessorService $processor,
    ) {}

    public function handle(Request $request): JsonResponse
    {
        $authStatus = $this->authVerifier->verify($request);
        if ($authStatus !== 200) {
            return response()->json(['status' => 'error'], $authStatus);
        }

        /** @var array<string, mixed> $payload */
        $payload = $request->json()->all();
        $this->processor->process($payload);

        return response()->json(['status' => 'ok'], 200);
    }
}