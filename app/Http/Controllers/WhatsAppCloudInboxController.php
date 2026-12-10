<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Support\AppDateFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Throwable;

class WhatsAppCloudInboxController extends Controller
{
    public function __construct(
        private readonly WhatsAppCloudInboxService $inboxService,
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
        private readonly CloudflareR2Client $r2Client,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
    ) {}

    public function index(Request $request): View
    {
        $this->assertEnabled();

        $search = trim($request->string('q')->toString());
        if ($search === '') {
            $search = trim($request->string('search')->toString());
        }

        $tab = $request->string('tab')->toString();
        if (! in_array($tab, ['customers', 'unknown', 'auto', 'spam'], true)) {
            $tab = 'customers';
        }

        $needsReply = $request->boolean('needs_reply');
        $activeWaId = $request->string('wa_id')->trim()->toString();

        $threadPayload = $this->inboxService->threads(
            search: $search !== '' ? $search : null,
            tab: $tab,
            needsReplyOnly: $needsReply,
            preferredWaId: $activeWaId !== '' ? $activeWaId : null,
            inferTabFromPreferredWaId: $activeWaId !== '' && ! $request->has('tab'),
        );

        $activeThread = null;
        $activeMessages = [];

        if ($activeWaId !== '') {
            $activeThread = $this->inboxService->threadMessages($activeWaId);
            $activeMessages = $activeThread['messages'];
        }

        return view('whatsapp-cloud.inbox', [
            'search' => $search,
            'tab' => $threadPayload['active_tab'],
            'tabCounts' => $threadPayload['tab_counts'],
            'needsReply' => $needsReply,
            'threads' => $threadPayload['threads'],
            'activeWaId' => $activeWaId !== '' ? $activeWaId : null,
            'activeThread' => $activeThread,
            'activeMessages' => $activeMessages,
            'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
            'quickReplies' => config('whatsapp_cloud.quick_replies', []),
            'waTemplates' => $this->inboxService->approvedTemplates(),
            'templateContext' => is_array($activeThread)
                ? $this->inboxService->normalizeTemplateContext($activeThread['template_context'] ?? [])
                : $this->inboxService->normalizeTemplateContext([]),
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

        try {
            $this->whatsAppCloudClient->sendText(
                $waId,
                $validated['body'],
                sentByUserId: $request->user()?->id,
            );
        } catch (Throwable $exception) {
            return $this->respondToWhatsAppCloudSendFailure(
                $request,
                $waId,
                $exception,
                errorKey: 'body',
            );
        }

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

    public function sendMedia(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:jpg,jpeg,png,webp,pdf'],
            'caption' => ['nullable', 'string', 'max:1024'],
        ]);

        if (! $this->inboxService->within24HourReplyWindow($waId)) {
            $message = 'The 24-hour free reply window has expired for this contact. Template messages will be available in a later release.';

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $message,
                    'errors' => ['file' => [$message]],
                ], 422);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
                ->withErrors(['file' => $message]);
        }

        $file = $validated['file'];
        $mime = (string) $file->getMimeType();
        $mediaType = str_starts_with($mime, 'image/') ? 'image' : 'document';
        $bytes = $file->get();
        $filename = (string) $file->getClientOriginalName();

        try {
            $this->whatsAppCloudClient->sendMedia(
                $waId,
                $mediaType,
                $bytes,
                $mime,
                $filename,
                isset($validated['caption']) ? (string) $validated['caption'] : null,
                sentByUserId: $request->user()?->id,
            );
        } catch (Throwable $exception) {
            return $this->respondToWhatsAppCloudSendFailure(
                $request,
                $waId,
                $exception,
                errorKey: 'file',
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => $this->inboxService->threadMessages($waId),
            ]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
            ->with('status', 'Media sent.');
    }

    public function sendTemplate(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $validated = $request->validate([
            'template_name' => ['required', 'string', 'max:191'],
            'parameters' => ['nullable', 'array'],
            'parameters.*' => ['string', 'max:512'],
        ]);

        $template = $this->inboxService->configuredTemplate($validated['template_name']);
        if ($template === null) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'The selected template is not configured.',
                    'errors' => ['template_name' => ['The selected template is not configured.']],
                ], 422);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
                ->withErrors(['template_name' => 'The selected template is not configured.']);
        }

        $parameters = array_values(array_map(
            fn (mixed $value): string => $this->inboxService->normalizeTemplateContextValue($value),
            $validated['parameters'] ?? [],
        ));

        try {
            $this->whatsAppCloudClient->sendTemplate(
                $waId,
                (string) $template['name'],
                (string) ($template['language'] ?? 'en'),
                $parameters,
                sentByUserId: $request->user()?->id,
            );
        } catch (Throwable $exception) {
            return $this->respondToWhatsAppCloudSendFailure(
                $request,
                $waId,
                $exception,
                errorKey: 'template_name',
            );
        }

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => $this->inboxService->threadMessages($waId),
            ]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
            ->with('status', 'Template sent.');
    }

    public function toggleSpam(Request $request, string $waId): RedirectResponse
    {
        $this->assertEnabled();

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $customerPhone = $this->phoneNormalizer->customerPhoneFromWaId($waId);

        $existing = WhatsAppCloudContact::query()->where('wa_id', $waId)->first();
        $markAsSpam = $existing === null || ! $existing->is_spam;

        WhatsAppCloudContact::query()->updateOrCreate(
            ['wa_id' => $waId],
            [
                'customer_phone' => $customerPhone,
                'is_spam' => $markAsSpam,
                'marked_spam_by' => $markAsSpam ? $request->user()?->id : null,
                'marked_spam_at' => $markAsSpam ? now() : null,
            ],
        );

        $status = $markAsSpam
            ? 'Contact marked as spam.'
            : 'Contact restored from spam.';

        return redirect()
            ->route('whatsapp-cloud.inbox', array_filter([
                'wa_id' => $waId,
                'tab' => $markAsSpam ? 'spam' : $this->inboxService->tabForWaId($waId),
                'q' => trim($request->string('q')->toString()) ?: null,
                'needs_reply' => $request->boolean('needs_reply') ? '1' : null,
            ]))
            ->with('status', $status);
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

    private function respondToWhatsAppCloudSendFailure(
        Request $request,
        string $waId,
        Throwable $exception,
        string $errorKey,
    ): JsonResponse|RedirectResponse {
        $friendlyMessage = $this->friendlyWhatsAppCloudErrorMessage($exception);

        Log::warning('WhatsApp Cloud inbox outbound send failed', [
            'wa_id' => $waId,
            'user_id' => $request->user()?->id,
            'error' => $friendlyMessage,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $friendlyMessage,
                'errors' => [$errorKey => [$friendlyMessage]],
            ], 422);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
            ->withErrors([$errorKey => $friendlyMessage])
            ->withInput();
    }

    private function friendlyWhatsAppCloudErrorMessage(Throwable $exception): string
    {
        $raw = trim($exception->getMessage());
        if ($raw === '') {
            return 'Could not send the message. Please try again.';
        }

        if (preg_match('/HTTP \d{3}\s+(\{.*\})\s*$/s', $raw, $matches) === 1) {
            $json = json_decode($matches[1], true);
            if (is_array($json)) {
                $metaMessage = $json['error']['message'] ?? $json['message'] ?? null;
                if (is_string($metaMessage) && $metaMessage !== '') {
                    return $metaMessage;
                }
            }
        }

        $accessToken = (string) config('whatsapp_cloud.access_token');
        if ($accessToken !== '' && str_contains($raw, $accessToken)) {
            return 'Could not send the message. Please verify WhatsApp Cloud credentials and try again.';
        }

        $sanitized = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $raw) ?? $raw;
        $sanitized = preg_replace('/access_token[=:]\s*\S+/i', 'access_token=[redacted]', $sanitized) ?? $sanitized;

        if (preg_match('/^Meta WhatsApp .* failed: HTTP (\d{3})/', $sanitized, $statusMatch) === 1) {
            return sprintf(
                'WhatsApp could not send your message (Meta error %s). Please try again.',
                $statusMatch[1],
            );
        }

        return Str::limit($sanitized, 500);
    }
}