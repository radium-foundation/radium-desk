<?php

namespace App\Http\Controllers\Inbox;

use App\Http\Controllers\Controller;
use App\Services\Inbox\SecondaryContactLinkService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SecondaryContactLinkController extends Controller
{
    public function linkWhatsApp(
        Request $request,
        string $waId,
        SecondaryContactLinkService $linkService,
        WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ): JsonResponse {
        $validated = $request->validate([
            'order_code' => ['required', 'string', 'max:64'],
        ]);

        $waId = $phoneNormalizer->normalizeWaId($waId);
        $linkService->linkWhatsAppContact($waId, $validated['order_code'], $request->user()?->id);

        return response()->json(['ok' => true]);
    }

    public function unlinkWhatsApp(
        Request $request,
        string $waId,
        SecondaryContactLinkService $linkService,
        WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ): JsonResponse {
        $waId = $phoneNormalizer->normalizeWaId($waId);
        $userId = (int) $request->user()?->id;
        $linkService->unlinkWhatsAppContact($waId, $userId);

        return response()->json(['ok' => true]);
    }

    public function linkEmail(Request $request, SecondaryContactLinkService $linkService): JsonResponse
    {
        $validated = $request->validate([
            'sender_email' => ['required', 'string', 'max:191'],
            'order_code' => ['required', 'string', 'max:64'],
        ]);

        $linkService->linkEmailContact(
            $validated['sender_email'],
            $validated['order_code'],
            $request->user()?->id,
        );

        return response()->json(['ok' => true]);
    }

    public function unlinkEmail(Request $request, SecondaryContactLinkService $linkService): JsonResponse
    {
        $validated = $request->validate([
            'sender_email' => ['required', 'string', 'max:191'],
        ]);

        $userId = (int) $request->user()?->id;
        $linkService->unlinkEmailContact($validated['sender_email'], $userId);

        return response()->json(['ok' => true]);
    }
}