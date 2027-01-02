<?php

namespace App\Http\Controllers;

use App\Http\Support\InboxListPartialRenderer;
use App\Http\Support\InboxReplyTranslateComposer;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppThreadNote;
use App\Services\Inbox\InboxLiveBroadcastService;
use App\Services\Realtime\RealtimeRuntimeConfig;
use App\Services\RemarkService;
use App\Services\ShortLinks\ShortLinkService;
use App\Services\ServiceCaseAssignmentService;
use App\Services\Storage\CloudflareR2Client;
use App\Services\WhatsAppCloud\WhatsAppCloudClient;
use App\Services\WhatsAppCloud\WhatsAppCloudInboxService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use App\Support\AppDateFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Throwable;

class WhatsAppCloudInboxController extends Controller
{
    public function __construct(
        private readonly WhatsAppCloudInboxService $inboxService,
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
        private readonly CloudflareR2Client $r2Client,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly ServiceCaseAssignmentService $serviceCaseAssignmentService,
        private readonly RemarkService $remarkService,
        private readonly InboxLiveBroadcastService $inboxLiveBroadcast,
        private readonly InboxListPartialRenderer $listPartialRenderer,
        private readonly RealtimeRuntimeConfig $realtimeRuntime,
        private readonly InboxReplyTranslateComposer $inboxReplyTranslateComposer,
        private readonly ShortLinkService $shortLinkService,
    ) {}

    public function index(Request $request): View|HttpResponse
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

        $activeWaId = $request->string('wa_id')->trim()->toString();
        $globalSearch = $search !== '';
        $needsReply = $this->resolveNeedsReplyFilter($request, $search, $activeWaId, $tab);
        $ownerFilter = $request->string('owner')->trim()->toString();

        if ($this->wantsInboxListPartial($request)) {
            return $this->whatsappInboxListPartialResponse(
                $request,
                $search,
                $tab,
                $needsReply,
                $ownerFilter,
                $activeWaId,
            );
        }

        if ($this->wantsInboxPartial($request)) {
            return $this->whatsappThreadPaneResponse(
                $request,
                $search,
                $tab,
                $needsReply,
                $ownerFilter,
                $activeWaId,
            );
        }

        $threadPayload = $this->inboxService->threads(
            search: $search !== '' ? $search : null,
            tab: $tab,
            needsReplyOnly: $globalSearch ? false : $needsReply,
            preferredWaId: $activeWaId !== '' ? $activeWaId : null,
            inferTabFromPreferredWaId: $activeWaId !== '' && ! $request->has('tab'),
            viewer: $request->user(),
            ownerFilter: $ownerFilter !== '' ? $ownerFilter : null,
        );

        $activeThread = null;
        $activeMessages = [];

        if ($activeWaId !== '') {
            $activeThread = $this->inboxService->threadMessages($activeWaId);
            $activeMessages = $activeThread['messages'];
        }

        $realtime = $this->realtimeRuntime->forDashboardBlade();

        return view('whatsapp-cloud.inbox', [
            'search' => $search,
            'globalSearch' => $globalSearch,
            'tab' => $threadPayload['active_tab'],
            'tabCounts' => $threadPayload['tab_counts'],
            'needsReply' => $needsReply,
            'needsReplyCount' => (int) ($threadPayload['needs_reply_count'] ?? 0),
            'ownerFilter' => $ownerFilter !== '' ? $ownerFilter : 'all',
            'assignableOwners' => $this->inboxService->assignableInboxOwners(),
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
            'echoBroadcaster' => $realtime['echoBroadcaster'],
            'echoKey' => $realtime['echoKey'],
            'echoHost' => $realtime['echoHost'],
            'echoPort' => $realtime['echoPort'],
            'echoScheme' => $realtime['echoScheme'],
            ...$this->inboxReplyTranslateComposer->viewDataForMessageList($activeMessages),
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

        $body = $validated['body'];
        $normalizedWaId = $this->phoneNormalizer->normalizeWaId($waId);
        $userId = (int) ($request->user()?->id ?? 0);
        $dedupeKey = 'wa:agent_reply_dedupe:'.$userId.':'.$normalizedWaId.':'.md5(trim($body));
        if (! Cache::add($dedupeKey, true, 15)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'ok' => true,
                    'thread' => $this->inboxService->threadMessages($waId),
                ]);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
                ->with('status', 'Message sent.');
        }

        try {
            $body = $this->shortLinkService->shortenUrlsInText($body, 'whatsapp_agent_reply');
        } catch (Throwable $shortenException) {
            Log::warning('whatsapp_agent_reply_shorten_failed', [
                'wa_id' => $waId,
                'message' => $shortenException->getMessage(),
            ]);
        }

        try {
            $this->whatsAppCloudClient->sendText(
                $waId,
                $body,
                sentByUserId: $request->user()?->id,
                preserveWaId: true,
            );
            $this->inboxService->assignOnReply($request->user(), $waId);
            $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('outbound', $waId);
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
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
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
                preserveWaId: true,
            );
            $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('outbound', $waId);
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
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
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
                preserveWaId: true,
            );
            $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('outbound', $waId);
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
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
            ->with('status', 'Template sent.');
    }

    public function archive(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $this->inboxService->dismissNeedsReplyForWa($waId, (int) $request->user()->id);
        $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('state', $waId);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => null]))
            ->with('status', 'Archived from Needs Reply.');
    }

    public function unarchive(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $this->inboxService->restoreNeedsReplyForWa($waId);
        $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('state', $waId);

        if ($request->expectsJson()) {
            return response()->json(['ok' => true]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
            ->with('status', 'Restored to Needs Reply.');
    }

    public function assignOwner(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $validated = $request->validate([
            'assigned_to_user_id' => ['nullable', 'integer', Rule::exists('users', 'id')->where(
                fn ($query) => $query->where('is_active', true)->whereNull('deleted_at'),
            )],
        ]);

        $customerPhone = $this->phoneNormalizer->customerPhoneFromWaId($waId);
        $incident = $this->inboxService->resolveActiveOperationalIncidentForWa($waId, $customerPhone);
        if ($incident === null) {
            $message = 'No linked active service case for this conversation.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message, 'errors' => ['assigned_to_user_id' => [$message]]], 422);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
                ->withErrors(['owner' => $message]);
        }

        try {
            if ($this->inboxService->isProtectedAdminReadyQueueIncident($incident)) {
                throw ValidationException::withMessages([
                    'assigned_to_user_id' => WhatsAppCloudInboxService::ADMIN_READY_QUEUE_OWNERSHIP_MESSAGE,
                ]);
            }

            if (($validated['assigned_to_user_id'] ?? null) === null) {
                $this->serviceCaseAssignmentService->clearAssigneeForPendingSmartAssignment(
                    $incident,
                    $request->user(),
                    ['reason' => 'whatsapp_inbox_unassign'],
                );
            } else {
                $assignee = User::query()->findOrFail((int) $validated['assigned_to_user_id']);
                $this->inboxService->assertInboxAssignableOwner($assignee);
                $this->serviceCaseAssignmentService->reassign($incident, $assignee, $request->user());
            }
        } catch (ValidationException $exception) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $exception->getMessage(),
                    'errors' => $exception->errors(),
                ], 422);
            }

            return redirect()
                ->route('whatsapp-cloud.inbox', ['wa_id' => $waId])
                ->withErrors($exception->errors());
        }

        $this->inboxService->forgetNeedsReplyCountsCache();
        $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('state', $waId);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => $this->inboxService->threadMessages($waId),
            ]);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
            ->with('status', 'Owner updated.');
    }

    public function storeNote(Request $request, string $waId): JsonResponse|RedirectResponse
    {
        $this->assertEnabled();

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:8000'],
        ]);

        $customerPhone = $this->phoneNormalizer->customerPhoneFromWaId($waId);
        $incident = $this->inboxService->resolveActiveOperationalIncidentForWa($waId, $customerPhone);

        WhatsAppThreadNote::query()->create([
            'wa_id' => $waId,
            'author_user_id' => (int) $request->user()->id,
            'service_case_id' => $incident?->id,
            'body' => $validated['body'],
        ]);

        if ($incident !== null) {
            $this->remarkService->createForRemarkable(
                remarkable: $incident,
                actor: $request->user(),
                body: $validated['body'],
                request: $request,
            );
        }

        $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('note', $waId);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'thread' => $this->inboxService->threadMessages($waId),
            ], $incident === null ? 201 : 200);
        }

        return redirect()
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, ['wa_id' => $waId]))
            ->with('status', 'Note saved.');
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

        $this->inboxLiveBroadcast->notifyWhatsAppInboxChange('state', $waId);

        return redirect()
            ->route('whatsapp-cloud.inbox', $this->whatsAppInboxRedirectParams($request, [
                'wa_id' => $waId,
                'tab' => $markAsSpam ? 'spam' : $this->inboxService->tabForWaId($waId),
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

    private function wantsInboxPartial(Request $request): bool
    {
        return $request->header('X-Inbox-Partial') === '1' || $request->boolean('partial');
    }

    private function wantsInboxListPartial(Request $request): bool
    {
        return $request->header('X-Inbox-List-Partial') === '1';
    }

    private function whatsappInboxListPartialResponse(
        Request $request,
        string $search,
        string $tab,
        bool $needsReply,
        string $ownerFilter,
        string $activeWaId,
    ): JsonResponse {
        $globalSearch = $search !== '';
        $threadPayload = $this->inboxService->threads(
            search: $search !== '' ? $search : null,
            tab: $tab,
            needsReplyOnly: $globalSearch ? false : $needsReply,
            preferredWaId: $activeWaId !== '' ? $activeWaId : null,
            inferTabFromPreferredWaId: false,
            viewer: $request->user(),
            ownerFilter: $ownerFilter !== '' ? $ownerFilter : null,
        );

        $formatInboxTime = InboxListPartialRenderer::formatInboxTime();
        $inboxQuery = $this->whatsappInboxQueryBuilder($search, $tab, $needsReply, $ownerFilter, $activeWaId);

        $messagesContext = InboxListPartialRenderer::messagesPartialContext($request, $activeWaId);
        $activeMessagesHtml = null;
        if ($messagesContext['include'] && $activeWaId !== '') {
            $activeThread = $this->inboxService->threadMessages($activeWaId);
            $activeMessagesHtml = view('whatsapp-cloud.partials.messages-container', [
                'activeWaId' => $activeWaId,
                'activeMessages' => $activeThread['messages'] ?? [],
                'crossChannelMarkers' => $activeThread['cross_channel_markers'] ?? [],
                'internalNoteMarkers' => $activeThread['internal_note_markers'] ?? [],
                'formatInboxTime' => $formatInboxTime,
            ])->render();
        }

        return $this->listPartialRenderer->jsonPartial($request, static fn (): array => [
            'needs_reply_count' => (int) ($threadPayload['needs_reply_count'] ?? 0),
            'list_html' => view('whatsapp-cloud.partials.thread-list', [
                'threads' => $threadPayload['threads'],
                'activeWaId' => $activeWaId !== '' ? $activeWaId : null,
                'inboxQuery' => $inboxQuery,
                'formatInboxTime' => $formatInboxTime,
                'globalSearch' => $globalSearch,
            ])->render(),
            'active_messages_html' => $activeMessagesHtml,
        ]);
    }

    /**
     * @return \Closure(array<string, mixed>=): array<string, mixed>
     */
    private function whatsappInboxQueryBuilder(
        string $search,
        string $tab,
        bool $needsReply,
        string $ownerFilter,
        ?string $activeWaId,
    ): \Closure {
        return static function (array $extra = []) use ($search, $tab, $needsReply, $ownerFilter, $activeWaId): array {
            $effectiveTab = (string) ($extra['tab'] ?? $tab);
            $params = array_merge([
                'q' => $search !== '' ? $search : null,
                'tab' => $effectiveTab,
                'owner' => $ownerFilter !== '' && $ownerFilter !== 'all' ? $ownerFilter : null,
                'wa_id' => $activeWaId,
            ], $extra);

            if (! array_key_exists('needs_reply', $params)) {
                if ($needsReply && ! in_array($effectiveTab, ['auto', 'spam'], true)) {
                    $params['needs_reply'] = '1';
                } elseif (! $needsReply && in_array($effectiveTab, ['customers', 'unknown'], true)) {
                    $params['needs_reply'] = '0';
                }
            }

            return array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '');
        };
    }

    private function whatsappThreadPaneResponse(
        Request $request,
        string $search,
        string $tab,
        bool $needsReply,
        string $ownerFilter,
        string $activeWaId,
    ): HttpResponse {
        $activeThread = null;
        $activeMessages = [];

        if ($activeWaId !== '') {
            $activeThread = $this->inboxService->threadMessages($activeWaId);
            $activeMessages = $activeThread['messages'];
        }

        return response()->view('whatsapp-cloud.partials.thread-pane', [
            'search' => $search,
            'needsReply' => $needsReply,
            'tab' => $request->string('tab')->toString() ?: 'customers',
            'ownerFilter' => $ownerFilter !== '' ? $ownerFilter : 'all',
            'activeWaId' => $activeWaId !== '' ? $activeWaId : null,
            'activeThread' => $activeThread,
            'activeMessages' => $activeMessages,
            'assignableOwners' => $this->inboxService->assignableInboxOwners(),
            'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
            'quickReplies' => config('whatsapp_cloud.quick_replies', []),
            'waTemplates' => $this->inboxService->approvedTemplates(),
            'templateContext' => is_array($activeThread)
                ? $this->inboxService->normalizeTemplateContext($activeThread['template_context'] ?? [])
                : $this->inboxService->normalizeTemplateContext([]),
            ...$this->inboxReplyTranslateComposer->viewDataForMessageList($activeMessages),
        ]);
    }

    private function resolveNeedsReplyFilter(Request $request, string $search, string $activeWaId, string $tab): bool
    {
        unset($search, $activeWaId);

        if ($request->has('needs_reply')) {
            return $request->boolean('needs_reply');
        }

        if (in_array($tab, ['auto', 'spam'], true)) {
            return false;
        }

        return true;
    }

    /**
     * @return array<string, mixed>
     */
    private function whatsAppInboxRedirectParams(Request $request, array $overrides = []): array
    {
        $tab = (string) ($overrides['tab'] ?? $request->string('tab')->toString());
        if ($tab === '') {
            $tab = 'customers';
        }

        $params = [
            'wa_id' => array_key_exists('wa_id', $overrides)
                ? $overrides['wa_id']
                : ($request->string('wa_id')->trim()->toString() ?: null),
            'tab' => $tab,
            'owner' => $request->string('owner')->trim()->toString() ?: null,
            'q' => trim($request->string('q')->toString()) ?: null,
        ];

        if ($request->has('needs_reply')) {
            $params['needs_reply'] = $request->boolean('needs_reply') ? '1' : '0';
        } elseif (! in_array($tab, ['auto', 'spam'], true)) {
            $params['needs_reply'] = '1';
        }

        $params = array_merge($params, $overrides);

        return array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '');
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
