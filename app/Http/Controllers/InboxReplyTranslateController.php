<?php

namespace App\Http\Controllers;

use App\Services\IncomingEmail\EmailInboxService;
use App\Services\Inbox\InboxReplyTranslationException;
use App\Services\Inbox\InboxReplyTranslationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class InboxReplyTranslateController extends Controller
{
    public function __construct(
        private readonly InboxReplyTranslationService $translationService,
        private readonly EmailInboxService $emailInboxService,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $this->assertInboxAccess();

        if (! (bool) config('ai.translation.enabled', true)) {
            return response()->json([
                'message' => 'Translation is disabled.',
            ], 422);
        }

        if (! $this->translationService->isConfigured()) {
            return response()->json([
                'message' => 'Translation is not configured on this server.',
            ], 503);
        }

        $validated = $request->validate([
            'text' => ['required', 'string', 'max:4000'],
            'target_language' => [
                'required',
                'string',
                Rule::in(array_keys(InboxReplyTranslationService::TARGET_LANGUAGE_LABELS)),
            ],
            'mode' => ['nullable', 'string', Rule::in(['reply', 'inbound'])],
        ]);

        try {
            $result = $this->translationService->translate(
                $validated['text'],
                $validated['target_language'],
                $validated['mode'] ?? 'reply',
            );
        } catch (InboxReplyTranslationException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 503);
        }

        return response()->json($result);
    }

    private function assertInboxAccess(): void
    {
        $user = auth()->user();
        $emailInbox = $this->emailInboxService->userCanAccessInbox($user);
        $whatsAppInbox = (bool) config('whatsapp_cloud.enabled')
            && $user !== null
            && $user->is_active
            && ! $user->trashed();

        if (! $emailInbox && ! $whatsAppInbox) {
            abort(403);
        }
    }
}