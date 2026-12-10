<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppCloudMessage;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Support\AppDateFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class WhatsAppCloudInboxController extends Controller
{
    public function __construct(
        private readonly WhatsAppCloudInboxService $inboxService,
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
        private readonly CloudflareR2Client $r2Client,
    ) {}

    public function index(Request $request): View
    {
        $this->assertEnabled();

        $search = $request->string('search')->trim()->toString();
        $activeWaId = $request->string('wa_id')->trim()->toString();

        $threads = $this->inboxService->threads($search !== '' ? $search : null);

        $activeThread = null;
        $activeMessages = [];

        if ($activeWaId !== '') {
            $activeThread = $this->inboxService->threadMessages($activeWaId);
            $activeMessages = $activeThread['messages'];
        }

        return view('whatsapp-cloud.inbox', [
            'search' => $search,
            'threads' => $threads,
            'activeWaId' => $activeWaId !== '' ? $activeWaId : null,
            'activeThread' => $activeThread,
            'activeMessages' => $activeMessages,
            'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
        ]);
    }

    public function messages(Request $request, string $waId): JsonResponse
    {
        $this->assertEnabled();

        $payload = $this->inboxService->threadMessages($waId);

        return response()->json($payload);
    }

    public function reply(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:4096'],
        ]);

        if (! $this->inboxService->within24HourReplyWindow($waId)) {
            $message = 'The 24-hour free reply window has expired for this contact. Template messages will be available in a later release.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['body' => [$message]],
                ], 422);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
                ->withErrors(['body' => $message]);
        }

        $this->whatsAppCloudClient->sendText($waId, $validated['body']);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => $this->inboxService->threadMessages($waId),
            ]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
            ->with('status', 'Message sent.');
    }

    public function media(WhatsAppCloudMessage $message): RedirectResponse
    {
        $this->assertEnabled();

        if ($message->media_status !== 'synced' || ! filled($message->media_r2_key)) {
            abort(404);
        }

        $url = $this->r2Client->presignedGetUrl((string) $message->media_r2_key, 900);

        return redirect()->away($url, 302, [
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function assertEnabled(): void
    {
        if (! config('whatsapp_cloud.enabled')) {
            abort(404);
        }
    }
}