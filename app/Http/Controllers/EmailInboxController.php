<?php

namespace App\Http\Controllers;

use App\Http\Support\InboxListPartialRenderer;
use App\Http\Support\InboxReplyTranslateComposer;
use App\Models\IncomingEmailMessage;
use App\Models\User;
use App\Models\ZeptomailOutboundEmail;
use App\Services\Inbox\InboxLiveBroadcastService;
use App\Services\IncomingEmail\EmailInboxMessageHtmlService;
use App\Services\IncomingEmail\EmailInboxService;
use App\Services\IncomingEmail\EmailInboxZeptomailBodyResolver;
use App\Services\IncomingEmail\IncomingEmailLiveContentService;
use App\Services\OutgoingEmail\OutgoingEmailInboxSignatureService;
use App\Services\OutgoingEmail\OutgoingEmailReplyService;
use App\Services\OutgoingEmail\OutgoingEmailTemplatePreviewService;
use App\Services\Realtime\RealtimeRuntimeConfig;
use App\Support\AppDateFormatter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use InvalidArgumentException;
use Symfony\Component\HttpFoundation\Response as HttpResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

class EmailInboxController extends Controller
{
    public function __construct(
        private readonly EmailInboxService $inboxService,
        private readonly OutgoingEmailReplyService $replyService,
        private readonly OutgoingEmailTemplatePreviewService $templatePreviewService,
        private readonly IncomingEmailLiveContentService $liveContentService,
        private readonly RealtimeRuntimeConfig $realtimeRuntime,
        private readonly OutgoingEmailInboxSignatureService $inboxSignatureService,
        private readonly InboxLiveBroadcastService $inboxLiveBroadcast,
        private readonly InboxListPartialRenderer $listPartialRenderer,
        private readonly InboxReplyTranslateComposer $inboxReplyTranslateComposer,
    ) {}

    public function index(Request $request): View|HttpResponse
    {
        $this->assertAccess();

        $search = trim($request->string('q')->toString());
        $tab = $request->string('tab')->toString();
        if (! in_array($tab, ['customers', 'others', 'auto', 'sent', 'spam'], true)) {
            $tab = 'customers';
        }

        $globalSearch = $search !== '';
        $needsReply = $request->has('needs_reply')
            ? $request->boolean('needs_reply')
            : ! in_array($tab, ['auto', 'sent', 'spam'], true);

        $ownerFilter = $request->string('owner')->toString();
        if ($ownerFilter === '') {
            $ownerFilter = 'all';
        }

        $activeThreadId = $request->string('thread_id')->trim()->toString();
        $searchExpanded = $search !== '' || $request->boolean('search');

        if ($this->wantsInboxListPartial($request)) {
            return $this->emailInboxListPartialResponse(
                $request,
                $search,
                $tab,
                $needsReply,
                $ownerFilter,
                $activeThreadId,
            );
        }

        if ($this->wantsInboxPartial($request)) {
            return $this->emailThreadPaneResponse($request, $activeThreadId);
        }

        $deferThreadHydration = $this->wantsDeferredEmailInboxShell($request);

        if ($deferThreadHydration) {
            $realtime = $this->realtimeRuntime->forDashboardBlade();

            return $this->withEmailInboxCacheHeaders(response()->view('email-inbox.index', [
                'search' => $search,
                'globalSearch' => $globalSearch,
                'searchExpanded' => $searchExpanded,
                'tab' => $tab,
                'tabCounts' => ['customers' => 0, 'others' => 0, 'auto' => 0, 'sent' => 0, 'spam' => 0],
                'needsReply' => $needsReply,
                'needsReplyTotal' => null,
                'ownerFilter' => $ownerFilter,
                'threads' => [],
                'activeThreadId' => $activeThreadId !== '' ? $activeThreadId : null,
                'activeThread' => null,
                'deferThreadHydration' => true,
                'showThreadPaneSkeleton' => $activeThreadId !== '',
                'assignableOwners' => $this->inboxService->assignableInboxOwners(),
                'templates' => $this->templatePreviewService->availableTemplates($request->user()),
                'replyMailbox' => config('inbound_email.reply.mailboxes.0', 'mail@radiumbox.com'),
                'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
                'liveSignature' => 'pending',
                'echoBroadcaster' => $realtime['echoBroadcaster'],
                'echoKey' => $realtime['echoKey'],
                'echoHost' => $realtime['echoHost'],
                'echoPort' => $realtime['echoPort'],
                'echoScheme' => $realtime['echoScheme'],
                ...$this->signatureComposerViewData($request->user()),
            ]));
        }

        $payload = $this->inboxService->threads(
            search: $search !== '' ? $search : null,
            tab: $tab,
            needsReplyOnly: $globalSearch ? false : $needsReply,
            ownerFilter: $ownerFilter,
            preferredThreadId: $activeThreadId !== '' ? $activeThreadId : null,
            viewer: $request->user(),
        );

        $activeThread = null;
        if ($activeThreadId !== '') {
            $activeThread = $this->inboxService->threadDetail($activeThreadId, $request->user());
        }

        $realtime = $this->realtimeRuntime->forDashboardBlade();

        return $this->withEmailInboxCacheHeaders(response()->view('email-inbox.index', [
            'search' => $search,
            'globalSearch' => $globalSearch,
            'searchExpanded' => $searchExpanded,
            'tab' => $payload['active_tab'],
            'tabCounts' => $payload['tab_counts'],
            'needsReply' => $needsReply,
            'needsReplyTotal' => $payload['needs_reply_total'],
            'ownerFilter' => $ownerFilter,
            'threads' => $payload['threads'],
            'activeThreadId' => $activeThreadId !== '' ? $activeThreadId : null,
            'activeThread' => $activeThread,
            'deferThreadHydration' => false,
            'showThreadPaneSkeleton' => false,
            'assignableOwners' => $this->inboxService->assignableInboxOwners(),
            'templates' => $this->templatePreviewService->availableTemplates($request->user()),
            'replyMailbox' => config('inbound_email.reply.mailboxes.0', 'mail@radiumbox.com'),
            'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
            'liveSignature' => $this->inboxService->inboxLiveSignature(),
            'echoBroadcaster' => $realtime['echoBroadcaster'],
            'echoKey' => $realtime['echoKey'],
            'echoHost' => $realtime['echoHost'],
            'echoPort' => $realtime['echoPort'],
            'echoScheme' => $realtime['echoScheme'],
            ...$this->signatureComposerViewData($request->user()),
            ...$this->inboxReplyTranslateComposer->viewDataForMessageList(
                is_array($activeThread) ? ($activeThread['messages'] ?? []) : [],
            ),
        ]));
    }

    public function liveSignature(): JsonResponse
    {
        $this->assertAccess();

        return response()->json([
            'signature' => $this->inboxService->inboxLiveSignature(),
        ]);
    }

    public function zeptomailBody(ZeptomailOutboundEmail $zeptomailOutboundEmail): JsonResponse
    {
        $this->assertAccess();

        return response()->json(app(EmailInboxZeptomailBodyResolver::class)->resolve($zeptomailOutboundEmail));
    }

    public function replyPreview(Request $request, IncomingEmailMessage $incomingEmailMessage): JsonResponse
    {
        $this->assertAccess();

        $validated = $request->validate([
            'template_key' => ['required', 'string', 'max:64'],
        ]);

        try {
            $preview = $this->replyService->previewTemplateForInbox(
                $request->user(),
                $incomingEmailMessage,
                (string) $validated['template_key'],
            );
        } catch (InvalidArgumentException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        return response()->json($preview);
    }

    public function reply(Request $request, IncomingEmailMessage $incomingEmailMessage): JsonResponse
    {
        $this->assertAccess();

        $maxCount = max(1, (int) config('inbound_email.inbox.max_attachments', 3));
        $maxMegabytes = max(1, (int) config('inbound_email.inbox.max_attachment_mb', 10));
        $maxKilobytes = $maxMegabytes * 1024;
        $allowedExtension = function (string $attribute, mixed $value, \Closure $fail): void {
            if (! $value instanceof UploadedFile) {
                return;
            }

            $extension = strtolower($value->getClientOriginalExtension());
            if (! in_array($extension, ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'csv', 'zip'], true)) {
                $fail('This file type is not allowed.');
            }
        };

        try {
            $validated = $request->validate([
                'subject' => ['required', 'string', 'max:998'],
                'body_html' => ['required', 'string'],
                'template_key' => ['nullable', 'string', 'max:64'],
                'attachment' => ['nullable', 'file', 'max:'.$maxKilobytes, $allowedExtension],
                'attachments' => ['nullable', 'array', 'max:'.$maxCount],
                'attachments.*' => ['file', 'max:'.$maxKilobytes, $allowedExtension],
            ], [
                'attachments.max' => 'You can attach at most '.$maxCount.' files.',
                'attachments.*.max' => 'Attachments must be '.$maxMegabytes.' MB or less combined.',
                'attachment.max' => 'Attachments must be '.$maxMegabytes.' MB or less combined.',
            ]);

            $files = $this->inboxReplyUploads($request);
            if (count($files) > $maxCount) {
                throw ValidationException::withMessages([
                    'attachments' => 'You can attach at most '.$maxCount.' files.',
                ]);
            }

            $totalBytes = 0;
            foreach ($files as $file) {
                $totalBytes += (int) $file->getSize();
            }
            if ($totalBytes > ($maxKilobytes * 1024)) {
                throw ValidationException::withMessages([
                    'attachments' => 'Attachments must be '.$maxMegabytes.' MB or less combined.',
                ]);
            }
        } catch (ValidationException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
                'errors' => $exception->errors(),
            ], 422);
        }

        $threadId = $this->inboxService->effectiveThreadId($incomingEmailMessage);
        $thread = $this->inboxService->threadDetail($threadId, $request->user());
        if (! in_array($thread['bucket'], ['customers', 'others'], true)) {
            abort(422, 'Replies are only allowed in Customers and Others tabs.');
        }

        $outgoing = $this->replyService->sendForInbox(
            $request->user(),
            $incomingEmailMessage,
            (string) $validated['subject'],
            (string) $validated['body_html'],
            isset($validated['template_key']) ? (string) $validated['template_key'] : null,
            $files,
        );

        $this->inboxService->assignOnReplyIfUnassigned($request->user(), $threadId);
        if ($outgoing->sent_at !== null) {
            $this->inboxService->recordOutbound($threadId, $outgoing->sent_at);
        }

        $this->inboxLiveBroadcast->notifyEmailInboxChange('outbound', $threadId);

        return response()->json([
            'ok' => true,
            'thread' => $this->inboxService->threadDetail($threadId, $request->user()),
        ]);
    }

    public function note(Request $request, string $threadId): JsonResponse
    {
        $this->assertAccess();

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:8000'],
        ]);

        $this->inboxService->saveNote($request->user(), $threadId, (string) $validated['body']);

        return response()->json([
            'ok' => true,
            'thread' => $this->inboxService->threadDetail($threadId, $request->user()),
        ]);
    }

    public function assignOwner(Request $request, string $threadId): JsonResponse
    {
        $this->assertAccess();

        $validated = $request->validate([
            'assigned_to_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);

        $this->inboxService->assignOwner(
            $request->user(),
            $threadId,
            $validated['assigned_to_user_id'] ?? null,
        );

        $this->inboxLiveBroadcast->notifyEmailInboxChange('state', $threadId);

        return response()->json([
            'ok' => true,
            'thread' => $this->inboxService->threadDetail($threadId, $request->user()),
        ]);
    }

    public function archive(Request $request, string $threadId): JsonResponse
    {
        $this->assertAccess();

        $this->inboxService->archiveNeedsReply($threadId, (int) $request->user()->id);

        $this->inboxLiveBroadcast->notifyEmailInboxChange('state', $threadId);

        return response()->json([
            'ok' => true,
            'redirect' => route('email-inbox.index', array_filter([
                'needs_reply' => '1',
                'owner' => $request->string('owner')->toString() ?: null,
                'tab' => $request->string('tab')->toString() ?: 'customers',
            ])),
        ]);
    }

    public function unarchive(Request $request, string $threadId): JsonResponse
    {
        $this->assertAccess();

        $this->inboxService->unarchiveNeedsReply($threadId);

        $this->inboxLiveBroadcast->notifyEmailInboxChange('state', $threadId);

        return response()->json([
            'ok' => true,
            'thread' => $this->inboxService->threadDetail($threadId, $request->user()),
        ]);
    }

    public function bucket(Request $request, string $threadId): JsonResponse
    {
        $this->assertAccess();

        $validated = $request->validate([
            'bucket' => ['required', 'in:auto,spam,customers,others'],
            'persist_sender_rule' => ['sometimes', 'boolean'],
            'rule_match_type' => ['nullable', 'in:email,domain'],
        ]);

        $this->inboxService->setBucketOverride(
            $request->user(),
            $threadId,
            (string) $validated['bucket'],
            (bool) ($validated['persist_sender_rule'] ?? false),
            isset($validated['rule_match_type']) ? (string) $validated['rule_match_type'] : null,
        );

        $this->inboxLiveBroadcast->notifyEmailInboxChange('state', $threadId);

        return response()->json(['ok' => true]);
    }

    public function messageHtml(IncomingEmailMessage $incomingEmailMessage): JsonResponse
    {
        $this->assertAccess();

        return response()->json([
            'html' => app(EmailInboxMessageHtmlService::class)
                ->sanitizedHtml($incomingEmailMessage),
        ]);
    }

    public function downloadAttachment(
        IncomingEmailMessage $incomingEmailMessage,
        string $attachment,
    ): Response {
        $this->assertAccess();

        if ($attachment === '' || $attachment === '__ID__') {
            throw new HttpException(404);
        }

        try {
            $payload = $this->liveContentService->downloadAttachment($incomingEmailMessage, $attachment);
        } catch (\Throwable) {
            throw new HttpException(404, 'Attachment is not available for download.');
        }

        $filename = str_replace('"', '', $payload['filename']);
        $inline = request()->boolean('inline');
        $disposition = $inline ? 'inline' : 'attachment';

        $headers = [
            'Content-Type' => $payload['mime_type'],
            'Content-Disposition' => $disposition.'; filename="'.$filename.'"',
        ];

        if ($inline) {
            $headers['Cache-Control'] = 'private, max-age=300';
        }

        return response($payload['binary'], 200, $headers);
    }

    private function assertAccess(): void
    {
        if (! $this->inboxService->userCanAccessInbox(auth()->user())) {
            abort(404);
        }
    }

    private function wantsInboxPartial(Request $request): bool
    {
        return $request->header('X-Inbox-Partial') === '1' || $request->boolean('partial');
    }

    private function wantsInboxListPartial(Request $request): bool
    {
        return $request->header('X-Inbox-List-Partial') === '1'
            || $request->boolean('list_partial');
    }

    private function wantsDeferredEmailInboxShell(Request $request): bool
    {
        if ($request->boolean('sync')) {
            return false;
        }

        return $request->boolean('defer');
    }

    private function emailInboxListPartialResponse(
        Request $request,
        string $search,
        string $tab,
        bool $needsReply,
        string $ownerFilter,
        string $activeThreadId,
    ): JsonResponse {
        $globalSearch = $search !== '';
        $payload = $this->inboxService->threads(
            search: $search !== '' ? $search : null,
            tab: $tab,
            needsReplyOnly: $globalSearch ? false : $needsReply,
            ownerFilter: $ownerFilter,
            preferredThreadId: $activeThreadId !== '' ? $activeThreadId : null,
            viewer: $request->user(),
        );

        $formatInboxTime = InboxListPartialRenderer::formatInboxTime();
        $inboxQuery = $this->emailInboxQueryBuilder($search, $tab, $needsReply, $ownerFilter, $activeThreadId, $request->boolean('search'));

        $messagesContext = InboxListPartialRenderer::messagesPartialContext($request, $activeThreadId);
        $activeMessagesHtml = null;
        if ($messagesContext['include']) {
            $activeThread = $this->inboxService->threadDetail($activeThreadId, $request->user());
            if ($activeThread !== null) {
                $activeMessagesHtml = view('email-inbox.partials.messages-container', [
                    'activeThread' => $activeThread,
                    'formatInboxTime' => $formatInboxTime,
                ])->render();
            }
        }

        return $this->withEmailInboxCacheHeaders($this->listPartialRenderer->jsonPartial($request, static fn (): array => [
            'needs_reply_count' => (int) ($payload['needs_reply_total'] ?? 0),
            'list_html' => view('email-inbox.partials.thread-list', [
                'threads' => $payload['threads'],
                'activeThreadId' => $activeThreadId !== '' ? $activeThreadId : null,
                'inboxQuery' => $inboxQuery,
                'formatInboxTime' => $formatInboxTime,
                'globalSearch' => $globalSearch,
            ])->render(),
            'active_messages_html' => $activeMessagesHtml,
        ]));
    }

    /**
     * @template T of HttpResponse|JsonResponse
     *
     * @param  T  $response
     * @return T
     */
    private function withEmailInboxCacheHeaders(HttpResponse|JsonResponse $response): HttpResponse|JsonResponse
    {
        $response->headers->set(
            'Vary',
            'X-Inbox-List-Partial, X-Inbox-Partial, X-Requested-With, Accept',
        );
        $response->headers->set('Cache-Control', 'private, no-store, no-cache, must-revalidate');

        return $response;
    }

    /**
     * @return \Closure(array<string, mixed>=): array<string, mixed>
     */
    private function emailInboxQueryBuilder(
        string $search,
        string $tab,
        bool $needsReply,
        string $ownerFilter,
        ?string $activeThreadId,
        bool $searchExpanded,
    ): \Closure {
        return static function (array $extra = []) use ($search, $tab, $needsReply, $ownerFilter, $activeThreadId, $searchExpanded): array {
            $effectiveTab = (string) ($extra['tab'] ?? $tab);
            $params = array_merge([
                'q' => $search !== '' ? $search : null,
                'search' => $searchExpanded ? '1' : null,
                'tab' => $effectiveTab,
                'owner' => ($ownerFilter ?? 'all') !== 'all' ? $ownerFilter : null,
                'thread_id' => $activeThreadId,
            ], $extra);

            if (! array_key_exists('needs_reply', $params)) {
                if ($needsReply && ! in_array($effectiveTab, ['auto', 'sent', 'spam'], true)) {
                    $params['needs_reply'] = '1';
                } elseif (! $needsReply && in_array($effectiveTab, ['customers', 'others'], true)) {
                    $params['needs_reply'] = '0';
                }
            }

            unset($params['list_partial'], $params['partial'], $params['defer'], $params['sync']);

            return array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '');
        };
    }

    private function emailThreadPaneResponse(Request $request, string $activeThreadId): HttpResponse
    {
        $activeThread = null;
        if ($activeThreadId !== '') {
            $activeThread = $this->inboxService->threadDetail($activeThreadId, $request->user());
        }

        return response()->view('email-inbox.partials.thread-pane', [
            'activeThread' => $activeThread,
            'activeThreadId' => $activeThreadId !== '' ? $activeThreadId : null,
            'assignableOwners' => $this->inboxService->assignableInboxOwners(),
            'templates' => $this->templatePreviewService->availableTemplates($request->user()),
            'replyMailbox' => config('inbound_email.reply.mailboxes.0', 'mail@radiumbox.com'),
            'formatInboxTime' => static fn ($at): string => AppDateFormatter::format($at, 'd M, h:i A'),
            ...$this->signatureComposerViewData($request->user()),
            ...$this->inboxReplyTranslateComposer->viewDataForMessageList(
                is_array($activeThread) ? ($activeThread['messages'] ?? []) : [],
            ),
        ]);
    }

    /**
     * @return list<UploadedFile>
     */
    private function inboxReplyUploads(Request $request): array
    {
        $files = [];

        foreach (['attachments', 'attachment'] as $key) {
            $uploaded = $request->file($key);
            if ($uploaded instanceof UploadedFile) {
                $files[] = $uploaded;

                continue;
            }

            if (! is_array($uploaded)) {
                continue;
            }

            foreach ($uploaded as $file) {
                if ($file instanceof UploadedFile) {
                    $files[] = $file;
                }
            }
        }

        return $files;
    }

    /**
     * @return array{inboxSignatureEnabled: bool, inboxSignaturePreview: string}
     */
    private function signatureComposerViewData(?User $user): array
    {
        return [
            'inboxSignatureEnabled' => $this->inboxSignatureService->enabled(),
            'inboxSignaturePreview' => $user !== null
                ? $this->inboxSignatureService->composerPreviewLine($user)
                : '',
        ];
    }
}
