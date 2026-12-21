<?php

namespace App\Services\IncomingEmail;

use App\Enums\IncomingEmailClassification;
use App\Enums\IncomingEmailMessageStatus;
use App\Models\EmailContactLink;
use App\Models\EmailInboxNote;
use App\Models\EmailInboxSenderRule;
use App\Models\EmailInboxThreadState;
use App\Services\Inbox\CustomerLastInteractedAgentResolver;
use App\Services\Inbox\SecondaryContactLinkService;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Models\Incident;
use App\Models\IncomingEmailMessage;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WhatsAppCloudMessage;
use App\Models\ZeptomailOutboundEmail;
use App\Support\Customer360\Customer360IncidentResolver;
use App\Services\Operations\BusinessHoursSlaCalculator;
use App\Services\Operations\WorkCalendarService;
use App\Services\WhatsAppCloud\WhatsAppCloudPhoneNormalizer;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class EmailInboxService
{
    private const TABS = ['customers', 'others', 'auto', 'sent', 'spam'];

    /** @var list<string> */
    private const INDEX_MESSAGE_COLUMNS = [
        'id',
        'thread_id',
        'from_email',
        'from_name',
        'subject',
        'preview',
        'received_at',
        'attachment_count',
        'headers',
        'to_emails',
        'labels',
        'status',
        'ignore_reason',
        'classification',
        'order_id',
        'incident_id',
        'provider',
        'provider_message_id',
        'mailbox',
        'raw_payload',
    ];

    private const INBOX_SLA_DELAYED_MINUTES = 10;

    private const NEEDS_REPLY_CACHE_KEY = 'email_inbox_needs_reply_counts';

    private const NEEDS_REPLY_CACHE_SECONDS = 45;

    private const THREAD_INDEX_VERSION_KEY = 'email_inbox:index_version';

    private const THREAD_INDEX_CACHE_SECONDS = 120;

    private const ZEPTOMAIL_INBOX_ROWS_LIMIT = 250;

    public function __construct(
        private readonly IncomingEmailFilterService $filterService,
        private readonly BusinessHoursSlaCalculator $businessHoursSlaCalculator,
        private readonly WorkCalendarService $workCalendarService,
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly Customer360IncidentResolver $customer360IncidentResolver,
        private readonly IncomingEmailLiveContentService $liveContentService,
        private readonly CustomerLastInteractedAgentResolver $customerLastInteractedAgentResolver,
        private readonly InboxAcknowledgmentDetector $inboxAcknowledgmentDetector,
        private readonly EmailInboxMessageHtmlService $messageHtmlService,
        private readonly IncomingEmailRecipientResolver $recipientResolver,
    ) {}

    public function inboxActive(): bool
    {
        return (bool) config('inbound_email.enabled');
    }

    /**
     * Desk Email Inbox access (parity with WhatsApp Cloud Inbox routes): any active authenticated user
     * when the inbox feature flag is on. Does not require legacy {@see RolePermissionSeeder::PERMISSION_EMAIL_REPLY}.
     */
    public function userCanAccessInbox(?User $user): bool
    {
        if (! $this->inboxActive()) {
            return false;
        }

        return $user !== null && $user->is_active && ! $user->trashed();
    }

    /**
     * @return array{
     *     threads: list<array<string, mixed>>,
     *     tab_counts: array{customers: int, others: int, auto: int, sent: int, spam: int},
     *     needs_reply_total: int,
     *     active_tab: string,
     * }
     */
    public function threads(
        ?string $search = null,
        string $tab = 'customers',
        bool $needsReplyOnly = true,
        string $ownerFilter = 'all',
        int $limit = 50,
        ?string $preferredThreadId = null,
        ?User $viewer = null,
    ): array {
        $tab = in_array($tab, self::TABS, true) ? $tab : 'customers';
        $search = $search !== null ? trim($search) : '';
        $limit = max(1, min(100, $limit));
        $parsedOwner = $this->parseOwnerFilter($ownerFilter);

        $threads = $this->buildThreadIndex();
        if ($threads === []) {
            return [
                'threads' => [],
                'tab_counts' => ['customers' => 0, 'others' => 0, 'auto' => 0, 'sent' => 0, 'spam' => 0],
                'needs_reply_total' => 0,
                'active_tab' => $tab,
            ];
        }

        $tabCounts = ['customers' => 0, 'others' => 0, 'auto' => 0, 'sent' => 0, 'spam' => 0];
        $needsReplyTotal = 0;
        foreach ($threads as $thread) {
            $bucket = $thread['bucket'];
            if (isset($tabCounts[$bucket])) {
                $tabCounts[$bucket]++;
            }
            if ($thread['needs_reply'] && in_array($bucket, ['customers', 'others'], true)) {
                $needsReplyTotal++;
            }
        }

        if ($preferredThreadId !== null && $preferredThreadId !== '') {
            $preferredBucket = collect($threads)->firstWhere('thread_id', $preferredThreadId)['bucket'] ?? $tab;
            $tab = $preferredBucket;
        }

        $ignoreNeedsReplyFilter = in_array($tab, ['auto', 'sent', 'spam'], true);
        $globalSearch = $search !== '';
        $unifiedNeedsReply = $needsReplyOnly && ! $ignoreNeedsReplyFilter && ! $globalSearch;

        $baseFilter = function (array $thread) use ($parsedOwner, $search, $viewer, $globalSearch): bool {
            if (! $globalSearch && ! $this->threadMatchesOwnerFilter($thread['owner'], $parsedOwner, $viewer)) {
                return false;
            }
            if ($search !== '' && ! $this->threadMatchesSearch($thread, $search)) {
                return false;
            }

            return true;
        };

        if ($globalSearch) {
            $filtered = collect($threads)
                ->filter(fn (array $thread): bool => $this->threadMatchesSearch($thread, $search))
                ->sortByDesc('sort_at')
                ->take($limit)
                ->values();

            $listRows = $filtered->map(fn (array $thread): array => $this->threadRowWithSlaPresentation($thread, $viewer))->all();
        } elseif ($unifiedNeedsReply) {
            $needsReplyThreads = collect($threads)
                ->filter(function (array $thread) use ($baseFilter): bool {
                    if (! in_array($thread['bucket'], ['customers', 'others'], true) || ! $thread['needs_reply']) {
                        return false;
                    }

                    return $baseFilter($thread);
                });

            $customerThreads = $needsReplyThreads
                ->filter(fn (array $thread): bool => $thread['bucket'] === 'customers')
                ->sortByDesc('sort_at')
                ->values();
            $otherThreads = $needsReplyThreads
                ->filter(fn (array $thread): bool => $thread['bucket'] === 'others')
                ->sortByDesc('sort_at')
                ->values();

            $ordered = $customerThreads->concat($otherThreads)->take($limit)->values();
            $othersDividerCount = $otherThreads->count();
            $insertDividerAt = $customerThreads->isNotEmpty() && $otherThreads->isNotEmpty()
                ? $customerThreads->count()
                : null;

            $listRows = $ordered->values()->map(function (array $thread, int $index) use ($viewer, $insertDividerAt, $othersDividerCount): array {
                $row = $this->threadRowWithSlaPresentation($thread, $viewer);

                if ($insertDividerAt !== null && $index === $insertDividerAt) {
                    $row['section_divider'] = 'Others · '.$othersDividerCount;
                }

                return $row;
            })->all();
        } else {
            $filtered = collect($threads)
                ->filter(function (array $thread) use ($tab, $needsReplyOnly, $ignoreNeedsReplyFilter, $baseFilter): bool {
                    if ($thread['bucket'] !== $tab) {
                        return false;
                    }
                    if ($needsReplyOnly && ! $ignoreNeedsReplyFilter && ! $thread['needs_reply']) {
                        return false;
                    }

                    return $baseFilter($thread);
                })
                ->sortByDesc('sort_at')
                ->take($limit)
                ->values();

            $listRows = $filtered->map(fn (array $thread): array => $this->threadRowWithSlaPresentation($thread, $viewer))->all();
        }

        return [
            'threads' => $listRows,
            'tab_counts' => $tabCounts,
            'needs_reply_total' => $needsReplyTotal,
            'active_tab' => $tab,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function threadDetail(string $threadId, ?User $viewer = null): array
    {
        $zeptomailId = ZeptomailOutboundEmail::idFromInboxThreadId($threadId);
        if ($zeptomailId !== null) {
            return $this->zeptomailThreadDetail($zeptomailId);
        }

        $index = collect($this->buildThreadIndex())->firstWhere('thread_id', $threadId);
        if ($index === null) {
            abort(404);
        }

        $incoming = IncomingEmailMessage::query()
            ->where(function (Builder $query) use ($threadId): void {
                $query->where('thread_id', $threadId);
                if (str_starts_with($threadId, 'msg:')) {
                    $id = (int) substr($threadId, 4);
                    if ($id > 0) {
                        $query->orWhere('id', $id);
                    }
                }
            })
            ->orderBy('received_at')
            ->get();

        $outgoing = OutgoingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->whereNotNull('sent_at')
            ->with('sentBy:id,name')
            ->orderBy('sent_at')
            ->get();

        $notes = EmailInboxNote::query()
            ->where('thread_id', $threadId)
            ->with('user:id,name')
            ->orderBy('created_at')
            ->get();

        $incomingForStream = $incoming->filter(
            fn (IncomingEmailMessage $m): bool => ! $this->incomingIsDuplicateOfOutgoing($m, $outgoing),
        );

        $stream = collect()
            ->merge($incomingForStream->map(fn (IncomingEmailMessage $m): array => $this->streamItemFromIncoming($m)))
            ->merge($outgoing->map(fn (OutgoingEmailMessage $m): array => $this->streamItemFromOutgoing($m)))
            ->merge($notes->map(fn (EmailInboxNote $n): array => $this->streamItemFromNote($n)))
            ->sortBy('sort_at')
            ->values()
            ->all();

        $replyTarget = $this->latestExternalInboundMessage($incoming);
        $replyRecipients = $replyTarget !== null
            ? $this->recipientResolver->resolve($replyTarget)
            : $this->emptyRecipientPresentation();

        $desk = $this->deskContext($incoming);
        $state = EmailInboxThreadState::query()->where('thread_id', $threadId)->first();
        $fromEmail = strtolower(trim((string) ($index['from_email'] ?? '')));

        return array_merge($index, $replyRecipients, [
            'messages' => $stream,
            'reply_incoming_message_id' => $replyTarget?->id,
            'bucket' => $index['bucket'],
            'desk' => $desk,
            'whatsapp' => $this->whatsappCrossChannel($desk),
            'customer_360_url' => $this->customer360Url($desk),
            'is_archived_from_needs_reply' => $state?->needs_reply_dismissed_at !== null,
            'secondary_link' => $this->secondaryLinkMetaForEmailSender($fromEmail),
        ]);
    }

    public function saveNote(User $user, string $threadId, string $body): EmailInboxNote
    {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Note body is required.']);
        }

        $note = EmailInboxNote::query()->create([
            'thread_id' => $threadId,
            'user_id' => $user->id,
            'body' => $body,
        ]);

        $this->forgetNeedsReplyCache();

        return $note;
    }

    public function setBucketOverride(
        User $user,
        string $threadId,
        string $bucket,
        bool $persistSenderRule = false,
        ?string $ruleMatchType = null,
    ): EmailInboxThreadState {
        if (! in_array($bucket, ['customers', 'others', 'auto', 'spam'], true)) {
            throw ValidationException::withMessages(['bucket' => 'Invalid bucket.']);
        }

        $state = $this->touchThreadState($threadId);
        $state->update(['bucket_override' => $bucket]);

        if ($persistSenderRule && in_array($bucket, ['auto', 'spam'], true)) {
            $this->persistSenderRuleFromThread($user, $threadId, $bucket, $ruleMatchType);
        }

        $this->forgetNeedsReplyCache();

        return $state->fresh();
    }

    public function assignOwner(User $actor, string $threadId, ?int $assigneeUserId): EmailInboxThreadState
    {
        if ($assigneeUserId !== null) {
            $assignee = User::query()->findOrFail($assigneeUserId);
            $this->assertInboxAssignableOwner($assignee);
        }

        $state = $this->touchThreadState($threadId);
        $state->update(['assigned_to_user_id' => $assigneeUserId]);
        $this->forgetNeedsReplyCache();

        return $state->fresh();
    }

    public function assignOnReplyIfUnassigned(User $user, string $threadId): void
    {
        if (! $this->isInboxSupportOwner($user)) {
            return;
        }

        $state = EmailInboxThreadState::query()->where('thread_id', $threadId)->first();
        if ($state !== null && $state->assigned_to_user_id !== null) {
            return;
        }

        $this->touchThreadState($threadId)->update(['assigned_to_user_id' => $user->id]);
        $this->forgetNeedsReplyCache();
    }

    public function recordOutbound(string $threadId, Carbon $sentAt): void
    {
        $state = $this->touchThreadState($threadId);
        $state->update(['last_outbound_at' => $sentAt]);
        $this->forgetNeedsReplyCache();
    }

  /**
     * @return list<array{id: int, name: string, initials: string}>
     */
    public function assignableInboxOwners(): array
    {
        $adminRoles = [
            RolePermissionSeeder::ROLE_SUPERADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ];

        return User::query()
            ->where('is_active', true)
            ->whereNull('deleted_at')
            ->whereHas('roles', static function (Builder $query): void {
                $query->whereIn('name', RolePermissionSeeder::SUPPORT_TEAM_ROLES);
            })
            ->whereDoesntHave('roles', static function (Builder $query) use ($adminRoles): void {
                $query->whereIn('name', $adminRoles);
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(static fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => (string) $user->name,
                'first_name' => Str::before(trim((string) $user->name), ' ') ?: trim((string) $user->name),
                'initials' => $user->initials(),
            ])
            ->values()
            ->all();
    }

    public function assertInboxAssignableOwner(User $assignee): void
    {
        if (! $this->isInboxSupportOwner($assignee)) {
            throw ValidationException::withMessages([
                'assigned_to_user_id' => 'Email inbox ownership can only be assigned to a support agent.',
            ]);
        }
    }

    public function isInboxSupportOwner(?User $user): bool
    {
        if ($user === null || $user->trashed() || ! $user->is_active) {
            return false;
        }

        if ($user->hasAnyRole([
            RolePermissionSeeder::ROLE_SUPERADMIN,
            RolePermissionSeeder::ROLE_ADMIN,
            RolePermissionSeeder::ROLE_OPERATIONS_ADMIN,
        ])) {
            return false;
        }

        return $user->hasAnyRole(RolePermissionSeeder::SUPPORT_TEAM_ROLES);
    }

    /**
     * @return array{total: int, customers: int, others: int}
     */
    public function needsReplyCounts(): array
    {
        if (! $this->inboxActive() || $this->inboxNotBefore() === null) {
            return ['total' => 0, 'customers' => 0, 'others' => 0];
        }

        return Cache::remember(
            self::NEEDS_REPLY_CACHE_KEY,
            self::NEEDS_REPLY_CACHE_SECONDS,
            fn (): array => $this->computeNeedsReplyCounts(),
        );
    }

    public function sidebarShowsNeedsReplyDot(): bool
    {
        return (int) ($this->needsReplyCounts()['total'] ?? 0) > 0;
    }

    public function unrepliedThreadCountForCustomerEmail(?string $customerEmail): int
    {
        $normalized = strtolower(trim((string) $customerEmail));
        if ($normalized === '' || ! $this->inboxActive() || $this->inboxNotBefore() === null) {
            return 0;
        }

        $threadIdsQuery = IncomingEmailMessage::query()->select('thread_id');
        $this->applyInboxNotBefore($threadIdsQuery);
        $threadIds = $threadIdsQuery
            ->whereRaw('LOWER(from_email) = ?', [$normalized])
            ->whereNotNull('thread_id')
            ->distinct()
            ->pluck('thread_id')
            ->map(static fn (mixed $threadId): string => (string) $threadId)
            ->filter(static fn (string $threadId): bool => $threadId !== '')
            ->unique()
            ->values()
            ->all();

        if ($threadIds === []) {
            return 0;
        }

        $lastInboundQuery = IncomingEmailMessage::query()
            ->selectRaw('thread_id, MAX(received_at) as last_inbound_at')
            ->whereIn('thread_id', $threadIds);
        $this->applyInboxNotBefore($lastInboundQuery);
        $lastInboundByThread = $lastInboundQuery
            ->groupBy('thread_id')
            ->pluck('last_inbound_at', 'thread_id');

        $states = EmailInboxThreadState::query()
            ->whereIn('thread_id', $threadIds)
            ->get()
            ->keyBy('thread_id');
        $latestOutboundByThread = $this->latestOutboundSentAtByThread($threadIds);

        $count = 0;
        foreach ($threadIds as $threadId) {
            $lastInboundAt = $lastInboundByThread->get($threadId);
            if ($lastInboundAt === null) {
                continue;
            }

            $needsReply = $this->needsReply(
                'customers',
                $lastInboundAt,
                $latestOutboundByThread[$threadId] ?? null,
                $states->get($threadId)?->needs_reply_dismissed_at,
            );

            if ($needsReply) {
                $count++;
            }
        }

        return $count;
    }

  /**
     * @return array{needs_attention: int, url: string, severity: string, hover: array{needs_reply: list<array{label: string, count: int}>}}|null
     */
    public function dashboardWidget(): ?array
    {
        if (! $this->inboxActive() || $this->inboxNotBefore() === null) {
            return null;
        }

        $counts = $this->needsReplyCounts();
        $total = (int) ($counts['total'] ?? 0);

        return [
            'needs_attention' => $total,
            'url' => route('email-inbox.index', ['needs_reply' => 1]),
            'severity' => $total > 0 ? 'amber' : 'blue',
            'hover' => [
                'needs_reply' => [
                    ['label' => 'Customers', 'count' => (int) ($counts['customers'] ?? 0)],
                    ['label' => 'Others', 'count' => (int) ($counts['others'] ?? 0)],
                ],
            ],
        ];
    }

    public function forgetNeedsReplyCache(): void
    {
        Cache::forget(self::NEEDS_REPLY_CACHE_KEY);
        $this->bumpThreadIndexVersion();
    }

    public function bumpThreadIndexVersion(): void
    {
        if (! Cache::has(self::THREAD_INDEX_VERSION_KEY)) {
            Cache::put(self::THREAD_INDEX_VERSION_KEY, 1);
        }

        Cache::increment(self::THREAD_INDEX_VERSION_KEY);
    }

    public function inboxCutoff(): ?Carbon
    {
        return $this->inboxNotBefore();
    }

    public function inboxLiveSignature(): string
    {
        if (! $this->inboxActive() || $this->inboxNotBefore() === null) {
            return '';
        }

        $query = IncomingEmailMessage::query()->orderByDesc('received_at')->orderByDesc('id');
        $this->applyInboxNotBefore($query);
        $latest = $query->first(['id', 'received_at', 'thread_id']);

        if ($latest === null) {
            return 'empty';
        }

        $receivedAt = $latest->received_at instanceof Carbon
            ? $latest->received_at->toIso8601String()
            : (string) $latest->received_at;

        $latestZeptomail = $this->zeptomailInboxQuery()
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->first(['id', 'sent_at', 'event_status']);

        return sha1(implode('|', [
            (string) $latest->id,
            $receivedAt,
            (string) $latest->thread_id,
            (string) $this->needsReplyCounts()['total'],
            $latestZeptomail
                ? implode('|', [
                    (string) $latestZeptomail->id,
                    $latestZeptomail->sent_at?->toIso8601String() ?? '',
                    (string) $latestZeptomail->event_status,
                ])
                : '',
        ]));
    }

    public function effectiveThreadId(IncomingEmailMessage $message): string
    {
        $threadId = trim((string) $message->thread_id);
        if ($threadId !== '' && ! str_starts_with($threadId, 'msg:')) {
            return $threadId;
        }

        $raw = $message->raw_payload;
        if (is_array($raw)) {
            $gmailThread = $raw['gmail_thread_id'] ?? null;
            if (is_string($gmailThread) && trim($gmailThread) !== '') {
                return trim($gmailThread);
            }
        }

        return $threadId !== '' ? $threadId : 'msg:'.$message->id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildThreadIndex(): array
    {
        $version = (int) Cache::get(self::THREAD_INDEX_VERSION_KEY, 1);

        $cached = Cache::remember(
            'email_inbox:thread_index:v'.$version.':recipients',
            self::THREAD_INDEX_CACHE_SECONDS,
            fn (): array => $this->freezeThreadIndexTimestampsForCache($this->buildThreadIndexUncached()),
        );

        return $this->hydrateThreadIndexTimestamps($cached);
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     * @return list<array<string, mixed>>
     */
    private function freezeThreadIndexTimestampsForCache(array $threads): array
    {
        return array_map(function (array $thread): array {
            foreach (['sort_at', 'last_inbound_at', 'last_outbound_at'] as $key) {
                if (! array_key_exists($key, $thread)) {
                    continue;
                }
                $thread[$key] = $this->freezeInboxTimestampForCache($thread[$key]);
            }

            return $thread;
        }, $threads);
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     * @return list<array<string, mixed>>
     */
    private function hydrateThreadIndexTimestamps(array $threads): array
    {
        return array_map(function (array $thread): array {
            foreach (['sort_at', 'last_inbound_at', 'last_outbound_at'] as $key) {
                if (! array_key_exists($key, $thread)) {
                    continue;
                }
                $thread[$key] = $this->hydrateInboxTimestamp($thread[$key]);
            }

            return $thread;
        }, $threads);
    }

    private function freezeInboxTimestampForCache(mixed $value): ?string
    {
        $hydrated = $this->hydrateInboxTimestamp($value);
        if ($hydrated === null) {
            return null;
        }

        return $hydrated->toIso8601String();
    }

    private function hydrateInboxTimestamp(mixed $value): ?Carbon
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof Carbon) {
            return $value;
        }

        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value);
        }

        if (is_object($value)) {
            return null;
        }

        if (! is_string($value) && ! is_int($value) && ! is_float($value)) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function buildThreadIndexUncached(): array
    {
        $incomingQuery = IncomingEmailMessage::query()->orderByDesc('received_at');
        $this->applyInboxNotBefore($incomingQuery);
        $incoming = $incomingQuery->get(self::INDEX_MESSAGE_COLUMNS);
        $this->stripHeavyBodiesFromIncomingCollection($incoming);

        $groups = $incoming->isEmpty()
            ? collect()
            : $this->mergeMessageGroupsByThreadKey(
                $incoming->groupBy(fn (IncomingEmailMessage $m): string => $this->effectiveThreadId($m)),
            );

        foreach ($this->outboundOnlyThreadIdsForIndex($groups->keys()->all()) as $orphanThreadId) {
            if (! $groups->has($orphanThreadId)) {
                $groups->put($orphanThreadId, collect());
            }
        }

        $threads = [];
        if ($groups->isEmpty()) {
            return $this->dedupeThreadIndexRows(array_merge($threads, $this->zeptomailInboxRows()));
        }

        $threadIds = $groups->keys()->all();
        $states = EmailInboxThreadState::query()
            ->whereIn('thread_id', $threadIds)
            ->get()
            ->keyBy('thread_id');

        $latestOutboundByThread = $this->latestOutboundSentAtByThread($threadIds);
        $latestOutboundSubjectByThread = $this->latestOutboundSubjectsByThread($threadIds);

        $senderRules = EmailInboxSenderRule::query()->get();
        $customerEmails = $this->customerEmailLookup($incoming);
        $preload = $this->buildThreadIndexPreload($groups, $incoming, $states, $customerEmails);
        foreach ($groups as $threadId => $messages) {
            /** @var Collection<int, IncomingEmailMessage> $messages */
            $externalInbound = $this->externalInboundMessages($messages);
            $latestExternalInbound = $this->latestExternalInboundMessage($messages);
            $lastInboundAt = $this->latestTimestamp($externalInbound->pluck('received_at'));
            $outboundOnly = $externalInbound->isEmpty();
            $lastOutboundAt = $latestOutboundByThread[$threadId] ?? null;

            $state = $states->get($threadId);
            $bucket = $this->classifyThread(
                $threadId,
                $messages,
                $state,
                $senderRules,
                $customerEmails,
                $outboundOnly,
            );

            $owner = $this->resolveOwnerFromPreload($state, $messages, $preload);
            $needsReply = $this->needsReply(
                $bucket,
                $lastInboundAt,
                $lastOutboundAt,
                $state?->needs_reply_dismissed_at,
            );

            $desk = $this->deskContextFromPreload($messages, $preload);
            $promoKind = $this->threadBulkPromoKind($messages);
            $preview = $this->threadListPreview($latestExternalInbound, $promoKind);
            $recipients = $latestExternalInbound !== null
                ? $this->recipientResolver->resolve($latestExternalInbound)
                : $this->emptyRecipientPresentation();

            $threads[] = array_merge([
                'thread_id' => $threadId,
                'bucket' => $bucket,
                'subject' => (string) ($latestExternalInbound?->subject ?? $latestOutboundSubjectByThread[$threadId] ?? ''),
                'from_name' => (string) ($latestExternalInbound?->from_name ?? ''),
                'from_email' => strtolower((string) ($latestExternalInbound?->from_email ?? '')),
                'display_title' => $this->displayTitle($messages, $desk),
                'display_subtitle' => $this->displaySubtitle($messages, $desk),
                'preview' => $preview,
                'latest_inbound_preview' => $preview,
                'last_outbound_at' => $lastOutboundAt,
                'has_attachments' => $messages->contains(fn (IncomingEmailMessage $m): bool => (int) $m->attachment_count > 0),
                'sort_at' => $this->threadSortTimestamp($lastInboundAt, $lastOutboundAt, $messages),
                'last_inbound_at' => $lastInboundAt,
                'needs_reply' => $needsReply,
                'owner' => $owner,
                'owner_name' => $owner['name'] ?? null,
                'owner_initials' => $owner['initials'] ?? 'UA',
                'desk' => $desk,
                'whatsapp' => null,
                'customer_360_url' => null,
                'is_other_bucket' => $bucket === 'others',
                'bulk_promo_kind' => $promoKind,
            ], $recipients);
        }

        return $this->dedupeThreadIndexRows(array_merge($threads, $this->zeptomailInboxRows()));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function zeptomailInboxRows(): array
    {
        if ($this->inboxNotBefore() === null) {
            return [];
        }

        return $this->zeptomailInboxQuery()
            ->with('order:id,order_id,customer_name,customer_email,customer_phone')
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->limit(self::ZEPTOMAIL_INBOX_ROWS_LIMIT)
            ->get()
            ->map(function (ZeptomailOutboundEmail $mail): array {
                $order = $mail->order;
                $desk = [
                    'order_id' => $order?->order_id,
                    'order_pk' => $order?->id ?? $mail->order_id,
                    'incident_id' => $mail->incident_id,
                    'customer_name' => $order?->customer_name,
                    'customer_phone' => $order?->customer_phone,
                ];
                $sortAt = $mail->sent_at ?? $mail->created_at ?? now();
                ['title' => $displayTitle, 'subtitle' => $displaySubtitle] = $this->zeptomailThreadLabels($mail, $desk);

                return [
                    'thread_id' => ZeptomailOutboundEmail::inboxThreadId((int) $mail->id),
                    'bucket' => 'sent',
                    'subject' => (string) ($mail->subject ?? ''),
                    'from_name' => (string) ($mail->from_name ?? ''),
                    'from_email' => strtolower((string) $mail->from_email),
                    'to_email' => strtolower((string) $mail->to_email),
                    'display_title' => $displayTitle,
                    'display_subtitle' => $displaySubtitle,
                    'preview' => (string) ($mail->subject ?? ''),
                    'has_attachments' => false,
                    'sort_at' => $sortAt,
                    'last_inbound_at' => null,
                    'needs_reply' => false,
                    'owner' => ['name' => null, 'initials' => 'UA', 'user_id' => null],
                    'owner_name' => null,
                    'owner_initials' => 'UA',
                    'desk' => $desk,
                    'whatsapp' => null,
                    'customer_360_url' => null,
                    'is_zeptomail' => true,
                    'zeptomail_status_label' => $mail->statusLabel(),
                    'zeptomail_status' => $mail->event_status,
                ];
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function zeptomailThreadDetail(int $id): array
    {
        $mail = $this->zeptomailInboxQuery()
            ->with('order:id,order_id,customer_name,customer_email,customer_phone')
            ->find($id);

        if ($mail === null) {
            abort(404);
        }

        $order = $mail->order;
        $desk = [
            'order_id' => $order?->order_id,
            'order_pk' => $order?->id ?? $mail->order_id,
            'incident_id' => $mail->incident_id,
            'customer_name' => $order?->customer_name,
            'customer_phone' => $order?->customer_phone,
        ];
        $zeptomailLabels = $this->zeptomailThreadLabels($mail, $desk);

        return [
            'thread_id' => ZeptomailOutboundEmail::inboxThreadId((int) $mail->id),
            'bucket' => 'sent',
            'is_zeptomail' => true,
            'subject' => (string) ($mail->subject ?? ''),
            'from_name' => (string) ($mail->from_name ?? ''),
            'from_email' => strtolower((string) $mail->from_email),
            'to_email' => strtolower((string) $mail->to_email),
            'to_name' => $mail->to_name,
            'display_title' => $zeptomailLabels['title'],
            'display_subtitle' => $zeptomailLabels['subtitle'],
            'preview' => (string) ($mail->subject ?? ''),
            'sort_at' => $mail->sent_at ?? $mail->created_at ?? now(),
            'last_inbound_at' => null,
            'needs_reply' => false,
            'owner' => ['name' => null, 'initials' => 'UA', 'user_id' => null],
            'desk' => $desk,
            'whatsapp' => $this->whatsappCrossChannel($desk),
            'customer_360_url' => $this->customer360Url($desk),
            'messages' => [],
            'reply_incoming_message_id' => null,
            'zeptomail' => [
                'id' => (int) $mail->id,
                'status' => $mail->event_status,
                'status_label' => $mail->statusLabel(),
                'bounce_reason' => $mail->bounce_reason,
                'timeline' => [
                    ['label' => 'Sent', 'at' => $mail->sent_at],
                    ['label' => 'Delivered', 'at' => $mail->delivered_at],
                    ['label' => 'Opened', 'at' => $mail->opened_at],
                    ['label' => 'Bounced', 'at' => $mail->bounced_at],
                ],
            ],
        ];
    }

    private function zeptomailInboxQuery(): Builder
    {
        $query = ZeptomailOutboundEmail::query();
        $cutoff = $this->inboxNotBefore();
        if ($cutoff !== null) {
            $query->where('sent_at', '>=', $cutoff);
        }

        return $query;
    }

    /**
     * @param  array{order_id?: ?string, customer_name?: ?string}  $desk
     * @return array{title: string, subtitle: ?string}
     */
    private function zeptomailThreadLabels(ZeptomailOutboundEmail $mail, array $desk): array
    {
        $toEmail = strtolower(trim((string) $mail->to_email));
        $orderId = is_string($desk['order_id'] ?? null) && trim((string) $desk['order_id']) !== ''
            ? trim((string) $desk['order_id'])
            : null;
        $customerName = trim((string) ($desk['customer_name'] ?? ''));

        if ($customerName !== '') {
            return [
                'title' => $customerName,
                'subtitle' => $orderId !== null ? $orderId.' · '.$toEmail : $toEmail,
            ];
        }

        $toName = trim((string) ($mail->to_name ?? ''));
        $title = $toName !== '' ? $toName : $toEmail;
        $subtitle = null;
        if ($orderId !== null) {
            $subtitle = $orderId.' · '.$toEmail;
        } elseif ($title !== $toEmail) {
            $subtitle = $toEmail;
        }

        return ['title' => $title, 'subtitle' => $subtitle];
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @param  Collection<int, EmailInboxSenderRule>  $senderRules
     * @param  array<string, true>  $customerEmails
     */
    private function classifyThread(
        string $threadId,
        Collection $messages,
        ?EmailInboxThreadState $state,
        Collection $senderRules,
        array $customerEmails,
        bool $outboundOnly,
    ): string {
        $override = $state?->bucket_override;
        if (is_string($override) && in_array($override, self::TABS, true)) {
            return $override;
        }

        $representative = $this->latestExternalInboundMessage($messages);
        $fromEmail = strtolower(trim((string) ($representative?->from_email ?? '')));
        $domain = $this->emailDomain($fromEmail);

        $ruleBucket = $this->matchingSenderRuleBucket($fromEmail, $domain, $senderRules);
        if ($ruleBucket !== null) {
            return $ruleBucket === 'spam' ? 'spam' : 'auto';
        }

        foreach ($messages as $message) {
            if ($this->isSpamLikeMessage($message)) {
                return 'spam';
            }
        }

        if ($outboundOnly) {
            return 'sent';
        }

        if ($this->threadBulkPromoKind($messages) !== null) {
            return 'auto';
        }

        if ($this->isAutoLikeThread($messages, $fromEmail, $domain)) {
            return 'auto';
        }

        if ($this->isCustomerThread($messages, $fromEmail, $customerEmails)) {
            return 'customers';
        }

        if ($fromEmail !== '' && $this->secondaryEmailLinkForSender($fromEmail)?->linked_order_id !== null) {
            return 'customers';
        }

        return 'others';
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function isSpamLikeMessage(IncomingEmailMessage $message): bool
    {
        $labelReason = $this->filterService->ignoredLabelReason($message->labels ?? []);
        if (in_array($labelReason, ['spam', 'trash'], true)) {
            return true;
        }

        if ($message->status === IncomingEmailMessageStatus::Ignored) {
            $reason = strtolower((string) $message->ignore_reason);
            if (in_array($reason, ['spam', 'trash'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function isAutoLikeThread(Collection $messages, string $fromEmail, ?string $domain): bool
    {
        if ($this->hasHumanExternalInbound($messages)) {
            return false;
        }

        $autoDomains = array_map('strtolower', config('inbound_email.inbox.default_auto_domains', []));
        if ($domain !== null && in_array($domain, $autoDomains, true)) {
            return true;
        }

        if ($this->isAutomatedSenderLocalPart($fromEmail)) {
            return true;
        }

        $autoIgnoreReasons = [
            'known_system_email',
            'auto_responder',
            'bounce_or_delivery_subsystem',
            'newsletter_or_marketing',
        ];

        foreach ($this->externalInboundMessages($messages) as $message) {
            if ($message->status !== IncomingEmailMessageStatus::Ignored) {
                continue;
            }
            $reason = strtolower((string) $message->ignore_reason);
            if (in_array($reason, $autoIgnoreReasons, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function hasHumanExternalInbound(Collection $messages): bool
    {
        $autoDomains = array_map('strtolower', config('inbound_email.inbox.default_auto_domains', []));

        foreach ($this->externalInboundMessages($messages) as $message) {
            if ($message->status === IncomingEmailMessageStatus::Ignored) {
                continue;
            }

            $fromEmail = strtolower(trim((string) $message->from_email));
            $messageDomain = $this->emailDomain($fromEmail);
            if ($messageDomain !== null && in_array($messageDomain, $autoDomains, true)) {
                continue;
            }

            if ($this->isAutomatedSenderLocalPart($fromEmail)) {
                continue;
            }

            return true;
        }

        return false;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @param  array<string, true>  $customerEmails
     */
    private function isCustomerThread(Collection $messages, string $fromEmail, array $customerEmails): bool
    {
        foreach ($messages as $message) {
            if ($message->order_id !== null || $message->incident_id !== null) {
                return true;
            }
        }

        if ($fromEmail !== '' && isset($customerEmails[$fromEmail])) {
            return true;
        }

        return $fromEmail !== '' && $this->secondaryEmailLinkForSender($fromEmail)?->linked_order_id !== null;
    }

    /**
     * @param  Collection<int, EmailInboxSenderRule>  $rules
     */
    private function matchingSenderRuleBucket(string $fromEmail, ?string $domain, Collection $rules): ?string
    {
        foreach ($rules as $rule) {
            if ($rule->match_type === 'email' && strtolower($rule->match_value) === $fromEmail) {
                return $rule->target_bucket;
            }
        }
        if ($domain !== null) {
            foreach ($rules as $rule) {
                if ($rule->match_type === 'domain' && strtolower($rule->match_value) === $domain) {
                    return $rule->target_bucket;
                }
            }
        }

        return null;
    }

    private function needsReply(string $bucket, mixed $lastInboundAt, mixed $lastOutboundAt, mixed $dismissedAt = null): bool
    {
        if (! in_array($bucket, ['customers', 'others'], true)) {
            return false;
        }

        if ($lastInboundAt === null) {
            return false;
        }

        $inbound = $lastInboundAt instanceof Carbon ? $lastInboundAt : Carbon::parse($lastInboundAt);

        if ($dismissedAt !== null) {
            $dismissed = $dismissedAt instanceof Carbon ? $dismissedAt : Carbon::parse($dismissedAt);
            if (! $inbound->greaterThan($dismissed)) {
                return false;
            }
        }

        if ($lastOutboundAt === null) {
            return true;
        }
        $outbound = $lastOutboundAt instanceof Carbon ? $lastOutboundAt : Carbon::parse($lastOutboundAt);

        return $inbound->greaterThan($outbound);
    }

    /**
     * @param  Collection<string, Collection<int, IncomingEmailMessage>>  $groups
     * @param  array<string, true>  $customerEmails
     * @return array{
     *     users_by_id: Collection<int, User>,
     *     incidents_by_id: Collection<int, Incident>,
     *     orders_by_id: Collection<int, Order>,
     *     latest_order_by_email: Collection<string, Order>,
     *     fallback_order_by_email: Collection<string, Order>,
     *     latest_incident_by_order_id: Collection<int, Incident>,
     * }
     */
    private function buildThreadIndexPreload(
        Collection $groups,
        Collection $incoming,
        Collection $states,
        array $customerEmails,
    ): array {
        $assignedUserIds = $states->pluck('assigned_to_user_id')->filter()->unique()->values()->all();
        $usersById = $assignedUserIds === []
            ? collect()
            : User::query()->whereIn('id', $assignedUserIds)->get()->keyBy('id');

        $incidentIds = $incoming->pluck('incident_id')->filter()->unique()->values()->all();
        $incidentsById = $incidentIds === []
            ? collect()
            : Incident::query()
                ->with(['assignee', 'order:id,order_id,customer_name,customer_phone,customer_email'])
                ->whereIn('id', $incidentIds)
                ->get()
                ->keyBy('id');

        $linkedOrderIds = $incoming->pluck('order_id')->filter()->unique()->values()->all();
        $ordersById = $linkedOrderIds === []
            ? collect()
            : Order::query()
                ->whereIn('id', $linkedOrderIds)
                ->get(['id', 'order_id', 'customer_name', 'customer_phone', 'customer_email'])
                ->keyBy('id');

        $emailsForLatestOrder = $this->collectThreadIndexCustomerEmails($groups, $customerEmails);
        $latestOrderByEmail = $this->latestOrdersByCustomerEmail($emailsForLatestOrder);
        $fallbackOrderByEmail = $this->fallbackOrdersWithIncidentByCustomerEmail($emailsForLatestOrder);

        $allOrderIds = array_values(array_unique(array_filter(array_merge(
            $linkedOrderIds,
            $latestOrderByEmail->pluck('id')->all(),
            $fallbackOrderByEmail->pluck('id')->all(),
            $incidentsById->pluck('order_id')->filter()->all(),
        ))));

        $latestIncidentByOrderId = $this->latestIncidentsByOrderId($allOrderIds);

        foreach ($incidentsById as $incident) {
            if ($incident->order_id !== null && ! $latestIncidentByOrderId->has($incident->order_id)) {
                $latestIncidentByOrderId->put((int) $incident->order_id, $incident);
            }
        }

        foreach ($incidentsById as $incident) {
            if ($incident->relationLoaded('order') && $incident->order !== null) {
                $ordersById->put((int) $incident->order->id, $incident->order);
            }
        }

        foreach ($latestOrderByEmail as $order) {
            $ordersById->put((int) $order->id, $order);
        }

        foreach ($fallbackOrderByEmail as $order) {
            $ordersById->put((int) $order->id, $order);
        }

        return [
            'users_by_id' => $usersById,
            'incidents_by_id' => $incidentsById,
            'orders_by_id' => $ordersById,
            'latest_order_by_email' => $latestOrderByEmail,
            'fallback_order_by_email' => $fallbackOrderByEmail,
            'latest_incident_by_order_id' => $latestIncidentByOrderId,
        ];
    }

    /**
     * @param  Collection<string, Collection<int, IncomingEmailMessage>>  $groups
     * @param  array<string, true>  $customerEmails
     * @return list<string>
     */
    private function collectThreadIndexCustomerEmails(Collection $groups, array $customerEmails): array
    {
        $unique = [];
        foreach ($groups as $messages) {
            /** @var Collection<int, IncomingEmailMessage> $messages */
            $latestExternal = $this->latestExternalInboundMessage($messages);
            $fromEmail = strtolower(trim((string) ($latestExternal?->from_email ?? '')));
            if ($fromEmail === '') {
                continue;
            }
            if ($this->isAutomatedSenderLocalPart($fromEmail) && ! isset($customerEmails[$fromEmail])) {
                continue;
            }
            $unique[$fromEmail] = true;
        }

        return array_keys($unique);
    }

    /**
     * @param  list<string>  $normalizedEmails
     * @return Collection<string, Order>
     */
    private function latestOrdersByCustomerEmail(array $normalizedEmails): Collection
    {
        if ($normalizedEmails === []) {
            return collect();
        }

        $lookupValues = [];
        foreach ($normalizedEmails as $email) {
            $lookupValues[$email] = $email;
        }

        $map = collect();
        foreach (array_chunk(array_values($lookupValues), 500) as $chunk) {
            $query = Order::query()
                ->orderByDesc('created_at')
                ->orderByDesc('id');
            $this->applyCustomerEmailWhereIn($query, $chunk);
            foreach ($query->get(['id', 'order_id', 'customer_name', 'customer_phone', 'customer_email']) as $order) {
                $key = strtolower(trim((string) $order->customer_email));
                if ($key !== '' && ! $map->has($key)) {
                    $map->put($key, $order);
                }
            }
        }

        return $map;
    }

    /**
     * @param  list<string>  $normalizedEmails
     * @return Collection<string, Order>
     */
    private function fallbackOrdersWithIncidentByCustomerEmail(array $normalizedEmails): Collection
    {
        if ($normalizedEmails === []) {
            return collect();
        }

        $map = collect();
        foreach (array_chunk($normalizedEmails, 500) as $chunk) {
            $query = Order::query()
                ->whereHas('incidents')
                ->orderByDesc('created_at')
                ->orderByDesc('id');
            $this->applyCustomerEmailWhereIn($query, $chunk);
            foreach ($query->get(['id', 'order_id', 'customer_name', 'customer_phone', 'customer_email']) as $order) {
                $key = strtolower(trim((string) $order->customer_email));
                if ($key !== '' && ! $map->has($key)) {
                    $map->put($key, $order);
                }
            }
        }

        return $map;
    }

    /**
     * @param  list<int>  $orderIds
     * @return Collection<int, Incident>
     */
    private function latestIncidentsByOrderId(array $orderIds): Collection
    {
        if ($orderIds === []) {
            return collect();
        }

        $byOrderId = collect();
        foreach (array_chunk($orderIds, 500) as $chunk) {
            $incidents = Incident::query()
                ->with('order:id,order_id,customer_name,customer_phone,customer_email')
                ->whereIn('order_id', $chunk)
                ->orderByDesc('id')
                ->get();

            foreach ($incidents as $incident) {
                $orderId = (int) $incident->order_id;
                if (! $byOrderId->has($orderId)) {
                    $byOrderId->put($orderId, $incident);
                }
            }
        }

        return $byOrderId;
    }

    /**
     * @param  Builder<Order>  $query
     * @param  list<string>  $emails
     */
    private function applyCustomerEmailWhereIn(Builder $query, array $emails): void
    {
        if ($emails === []) {
            $query->whereRaw('0 = 1');

            return;
        }

        if (DB::connection()->getDriverName() === 'sqlite') {
            $lower = array_values(array_unique(array_map(
                static fn (string $email): string => strtolower(trim($email)),
                $emails,
            )));
            $query->where(function (Builder $inner) use ($emails, $lower): void {
                $inner->whereIn('customer_email', $emails)
                    ->orWhereIn(DB::raw('LOWER(customer_email)'), $lower);
            });

            return;
        }

        $query->whereIn('customer_email', $emails);
    }

    /**
     * @param  array{
     *     orders_by_id: Collection<int, Order>,
     *     latest_order_by_email: Collection<string, Order>,
     *     fallback_order_by_email: Collection<string, Order>,
     *     latest_incident_by_order_id: Collection<int, Incident>,
     *     incidents_by_id: Collection<int, Incident>,
     * }  $preload
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @return array{order_id: ?string, customer_name: ?string, incident_id: ?int, order_pk: ?int, customer_phone: ?string}
     */
    private function deskContextFromPreload(Collection $messages, array $preload): array
    {
        $latestMessage = $this->latestExternalInboundMessage($messages)
            ?? $messages->sortByDesc('received_at')->first();
        $fromEmail = strtolower(trim((string) ($latestMessage?->from_email ?? '')));

        $order = $fromEmail !== ''
            ? $preload['latest_order_by_email']->get($fromEmail)
            : null;

        if ($order === null) {
            $message = $messages->first(fn (IncomingEmailMessage $m): bool => $m->incident_id !== null || $m->order_id !== null)
                ?? $latestMessage;

            if ($message?->order_id !== null) {
                $order = $preload['orders_by_id']->get((int) $message->order_id);
            } elseif ($message?->incident_id !== null) {
                $order = $preload['incidents_by_id']->get((int) $message->incident_id)?->order;
            }
        }

        $incident = $order !== null
            ? $this->incidentForOrderFromPreload($order, $preload)
            : null;

        if ($order !== null && $incident !== null && $incident->order_id !== $order->id) {
            $order = $incident->order ?? $preload['orders_by_id']->get((int) $incident->order_id);
        }

        if ($order === null && $fromEmail !== '') {
            $secondaryDesk = app(SecondaryContactLinkService::class)
                ->deskContextFromEmailContact($this->secondaryEmailLinkForSender($fromEmail));
            if ($secondaryDesk !== null) {
                return [
                    'order_id' => $secondaryDesk['order_id'],
                    'order_pk' => $secondaryDesk['order_pk'],
                    'incident_id' => $secondaryDesk['incident_id'],
                    'customer_name' => $secondaryDesk['customer_name'],
                    'customer_phone' => $secondaryDesk['customer_phone'],
                ];
            }
        }

        return [
            'order_id' => $order?->order_id,
            'order_pk' => $order?->id,
            'incident_id' => $incident?->id,
            'customer_name' => $order?->customer_name,
            'customer_phone' => $order?->customer_phone,
        ];
    }

    /**
     * @param  array{
     *     fallback_order_by_email: Collection<string, Order>,
     *     latest_incident_by_order_id: Collection<int, Incident>,
     * }  $preload
     */
    private function incidentForOrderFromPreload(Order $order, array $preload): ?Incident
    {
        $direct = $preload['latest_incident_by_order_id']->get((int) $order->id);
        if ($direct !== null) {
            return $direct;
        }

        $email = strtolower(trim((string) $order->customer_email));
        if ($email === '') {
            return null;
        }

        $fallbackOrder = $preload['fallback_order_by_email']->get($email);
        if ($fallbackOrder === null) {
            return null;
        }

        return $preload['latest_incident_by_order_id']->get((int) $fallbackOrder->id);
    }

    /**
     * @param  array{users_by_id: Collection<int, User>, incidents_by_id: Collection<int, Incident>}  $preload
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @return array{name: ?string, initials: string, user_id: ?int}
     */
    private function resolveOwnerFromPreload(?EmailInboxThreadState $state, Collection $messages, array $preload): array
    {
        if ($state?->assigned_to_user_id !== null) {
            $user = $preload['users_by_id']->get((int) $state->assigned_to_user_id);
            if ($user !== null && $this->isInboxSupportOwner($user)) {
                return [
                    'name' => (string) $user->name,
                    'initials' => $user->initials(),
                    'user_id' => (int) $user->id,
                ];
            }
        }

        $incidentId = $messages->pluck('incident_id')->filter()->first();
        if ($incidentId !== null) {
            $incident = $preload['incidents_by_id']->get((int) $incidentId);
            if ($incident?->assignee !== null && $this->isInboxSupportOwner($incident->assignee)) {
                return [
                    'name' => (string) $incident->assignee->name,
                    'initials' => $incident->assignee->initials(),
                    'user_id' => (int) $incident->assignee->id,
                ];
            }
        }

        return ['name' => null, 'initials' => 'UA', 'user_id' => null];
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @return array{order_id: ?string, customer_name: ?string, incident_id: ?int, order_pk: ?int}
     */
    private function deskContext(Collection $messages): array
    {
        $latestMessage = $this->latestExternalInboundMessage($messages)
            ?? $messages->sortByDesc('received_at')->first();
        $fromEmail = strtolower(trim((string) ($latestMessage?->from_email ?? '')));

        $order = $this->customer360IncidentResolver->latestOrderForCustomerEmail($fromEmail);

        if ($order === null) {
            $message = $messages->first(fn (IncomingEmailMessage $m): bool => $m->incident_id !== null || $m->order_id !== null)
                ?? $latestMessage;

            if ($message?->order_id !== null) {
                $order = Order::query()->find($message->order_id);
            } elseif ($message?->incident_id !== null) {
                $order = Incident::query()->with('order')->find($message->incident_id)?->order;
            }
        }

        $incident = $order !== null
            ? $this->customer360IncidentResolver->incidentForOrderCustomer360($order)
            : null;

        if ($order !== null && $incident !== null && $incident->order_id !== $order->id) {
            $order = $incident->order;
        }

        if ($order === null && $fromEmail !== '') {
            $secondaryDesk = app(SecondaryContactLinkService::class)
                ->deskContextFromEmailContact($this->secondaryEmailLinkForSender($fromEmail));
            if ($secondaryDesk !== null) {
                return [
                    'order_id' => $secondaryDesk['order_id'],
                    'order_pk' => $secondaryDesk['order_pk'],
                    'incident_id' => $secondaryDesk['incident_id'],
                    'customer_name' => $secondaryDesk['customer_name'],
                    'customer_phone' => $secondaryDesk['customer_phone'],
                ];
            }
        }

        return [
            'order_id' => $order?->order_id,
            'order_pk' => $order?->id,
            'incident_id' => $incident?->id,
            'customer_name' => $order?->customer_name,
            'customer_phone' => $order?->customer_phone,
        ];
    }

    private function secondaryEmailLinkForSender(string $fromEmail): ?EmailContactLink
    {
        $normalized = strtolower(trim($fromEmail));
        if ($normalized === '') {
            return null;
        }

        return EmailContactLink::query()->where('sender_email', $normalized)->first();
    }

    /**
     * @return array{is_secondary: bool, linked_order_id: ?string, show_link_action: bool}
     */
    private function secondaryLinkMetaForEmailSender(string $fromEmail): array
    {
        $link = $this->secondaryEmailLinkForSender($fromEmail);
        $hasPrimaryCustomer = $fromEmail !== ''
            && $this->customer360IncidentResolver->latestOrderForCustomerEmail($fromEmail) !== null;

        return [
            'is_secondary' => filled($link?->linked_order_id),
            'linked_order_id' => $link?->linked_order_id,
            'show_link_action' => ! $hasPrimaryCustomer && ! filled($link?->linked_order_id),
        ];
    }

    /**
     * @param  array{customer_phone?: ?string}  $desk
     * @return array{url: string, label: string}|null
     */
    private function whatsappCrossChannel(array $desk): ?array
    {
        $phone = trim((string) ($desk['customer_phone'] ?? ''));
        if ($phone === '') {
            return null;
        }

        $waId = $this->phoneNormalizer->normalizeWaId($phone);
        $latest = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->orderByDesc('created_at')
            ->first();

        if ($latest === null) {
            return null;
        }

        $relative = $latest->created_at?->diffForHumans() ?? '';

        return [
            'url' => route('whatsapp-cloud.inbox', ['wa_id' => $waId]),
            'label' => 'WhatsApp · '.$relative,
        ];
    }

    /**
     * @param  array{order_pk?: ?int, incident_id?: ?int}  $desk
     */
    private function customer360Url(array $desk): ?string
    {
        if (($desk['incident_id'] ?? null) !== null) {
            return route('dashboard.service-cases.customer-360', ['incident' => $desk['incident_id']]);
        }
        if (($desk['order_pk'] ?? null) !== null) {
            return route('dashboard.orders.customer-360', ['order' => $desk['order_pk']]);
        }

        return null;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @param  array<string, mixed>  $desk
     */
    private function displayTitle(Collection $messages, array $desk): string
    {
        $name = trim((string) ($desk['customer_name'] ?? ''));
        if ($name !== '') {
            return $name;
        }

        $latest = $this->latestExternalInboundMessage($messages);
        $fromName = trim((string) ($latest?->from_name ?? ''));

        return $fromName !== '' ? $fromName : (string) ($latest?->from_email ?? 'Unknown');
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @param  array<string, mixed>  $desk
     */
    private function displaySubtitle(Collection $messages, array $desk): string
    {
        $latest = $this->latestExternalInboundMessage($messages);
        $orderId = $desk['order_id'] ?? null;
        $email = (string) ($latest?->from_email ?? '');

        if (is_string($orderId) && $orderId !== '') {
            return $orderId.' · '.$email;
        }

        return $email;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @return array{name: ?string, initials: string, user_id: ?int}
     */
    private function resolveOwner(?EmailInboxThreadState $state, Collection $messages): array
    {
        if ($state?->assigned_to_user_id !== null) {
            $user = User::query()->find($state->assigned_to_user_id);
            if ($user !== null && $this->isInboxSupportOwner($user)) {
                return [
                    'name' => (string) $user->name,
                    'initials' => $user->initials(),
                    'user_id' => (int) $user->id,
                ];
            }
        }

        $incidentId = $messages->pluck('incident_id')->filter()->first();
        if ($incidentId !== null) {
            $incident = Incident::query()->with('assignee')->find($incidentId);
            if ($incident?->assignee !== null && $this->isInboxSupportOwner($incident->assignee)) {
                return [
                    'name' => (string) $incident->assignee->name,
                    'initials' => $incident->assignee->initials(),
                    'user_id' => (int) $incident->assignee->id,
                ];
            }
        }

        return ['name' => null, 'initials' => 'UA', 'user_id' => null];
    }

    private function streamItemFromIncoming(IncomingEmailMessage $message): array
    {
        $outbound = $this->incomingMessageIsOutbound($message);
        $body = $this->streamBodyPresentation($message);
        $recipients = $outbound
            ? $this->emptyRecipientPresentation()
            : $this->recipientResolver->resolve($message);

        return array_merge([
            'type' => $outbound ? 'outbound' : 'inbound',
            'direction' => $outbound ? 'outbound' : 'inbound',
            'sort_at' => $message->received_at?->timestamp ?? 0,
            'id' => $message->id,
            'from_name' => $message->from_name,
            'from_email' => $message->from_email,
            'agent_name' => $outbound
                ? trim((string) ($message->from_name ?? '')) !== ''
                    ? (string) $message->from_name
                    : Str::before((string) $message->from_email, '@')
                : null,
            'mailbox' => $outbound ? (string) ($message->from_email ?? '') : null,
            'occurred_at' => $message->received_at,
            'body_html' => $body['html'],
            'body_text' => $body['text'],
            'body_quoted_text' => $body['quoted_text'] ?? null,
            'body_collapsed' => $body['collapsed'],
            'has_full_html' => (bool) ($body['has_full_html'] ?? false),
            'html_url' => $body['html_url'] ?? null,
            'attachments' => $message->attachmentMetadata(),
            'attachment_download_base' => route('email-inbox.messages.attachments.download', [
                'incomingEmailMessage' => $message->id,
                'attachment' => '__ID__',
            ]),
        ], $recipients);
    }

    /**
     * @return array{
     *     to_recipients: list<array{name: ?string, email: string, display: string}>,
     *     cc_recipients: list<array{name: ?string, email: string, display: string}>,
     *     recipient_role: 'unknown',
     *     recipient_role_label: null,
     *     recipient_role_title: null,
     *     to_display: string,
     *     cc_display: string
     * }
     */
    private function emptyRecipientPresentation(): array
    {
        return [
            'to_recipients' => [],
            'cc_recipients' => [],
            'recipient_role' => IncomingEmailRecipientResolver::ROLE_UNKNOWN,
            'recipient_role_label' => null,
            'recipient_role_title' => null,
            'to_display' => '',
            'cc_display' => '',
        ];
    }

    private function incomingMessageIsOutbound(IncomingEmailMessage $message): bool
    {
        if ($message->classification === IncomingEmailClassification::OwnOutbound) {
            return true;
        }

        $fromEmail = strtolower(trim((string) $message->from_email));

        return $fromEmail !== '' && str_ends_with($fromEmail, '@radiumbox.com');
    }

    /**
     * Customer / third-party inbound messages only (excludes @radiumbox.com echoes and OwnOutbound).
     *
     * @param  Collection<int, IncomingEmailMessage>  $messages
     * @return Collection<int, IncomingEmailMessage>
     */
    private function externalInboundMessages(Collection $messages): Collection
    {
        return $messages->filter(fn (IncomingEmailMessage $message): bool => ! $this->incomingMessageIsOutbound($message));
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function latestExternalInboundMessage(Collection $messages): ?IncomingEmailMessage
    {
        return $this->externalInboundMessages($messages)->sortByDesc('received_at')->first();
    }

    /**
     * @return array{html: ?string, text: ?string, collapsed: bool}
     */
    private function streamBodyPresentation(IncomingEmailMessage $message): array
    {
        $hasFullHtml = $this->messageHtmlService->messageHasStoredOrResolvableHtml($message);

        $text = $message->legacyBodyText();
        if (! is_string($text) || trim($text) === '') {
            $legacyHtml = $message->legacyBodyHtml();
            $text = $this->messageHtmlService->htmlToPlainText($legacyHtml);
        }

        if (! is_string($text) || trim($text) === '') {
            try {
                $resolved = Cache::remember(
                    'email_inbox:body_text:'.$message->id,
                    now()->addMinutes(30),
                    function () use ($message): ?string {
                        $resolved = $this->liveContentService->resolve($message);
                        $resolvedText = $resolved['body_text'] ?? null;
                        if (is_string($resolvedText) && trim($resolvedText) !== '') {
                            return $resolvedText;
                        }

                        return $this->messageHtmlService->htmlToPlainText($resolved['body_html'] ?? null);
                    },
                );
                if (is_string($resolved) && trim($resolved) !== '') {
                    $text = $resolved;
                }
            } catch (\Throwable) {
                /* fall back to preview below */
            }
        }

        if (is_string($text) && trim($text) !== '') {
            $presentation = $this->textBodyPresentation($text);

            return array_merge($presentation, [
                'html' => null,
                'has_full_html' => $hasFullHtml,
                'html_url' => $hasFullHtml
                    ? route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id])
                    : null,
            ]);
        }

        $preview = $message->displayPreview();
        if (! is_string($preview) || trim($preview) === '') {
            return [
                'html' => null,
                'text' => null,
                'collapsed' => false,
                'quoted_text' => null,
                'has_full_html' => $hasFullHtml,
                'html_url' => $hasFullHtml
                    ? route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id])
                    : null,
            ];
        }

        $presentation = $this->textBodyPresentation($preview);

        return array_merge($presentation, [
            'html' => null,
            'has_full_html' => $hasFullHtml,
            'html_url' => $hasFullHtml
                ? route('email-inbox.messages.html', ['incomingEmailMessage' => $message->id])
                : null,
        ]);
    }

    /**
     * @return array{html: ?string, text: ?string, collapsed: bool}
     */
    private function textBodyPresentation(string $text): array
    {
        $stripped = $this->stripLongQuotedReplyTail($text);
        $quotedTailRemoved = strlen($stripped) < strlen($text);
        $collapsed = $quotedTailRemoved && strlen($text) > 480;

        return [
            'html' => null,
            'text' => $quotedTailRemoved ? $stripped : $text,
            'quoted_text' => $collapsed ? trim(substr($text, strlen($stripped))) : null,
            'collapsed' => $collapsed,
        ];
    }

    private function stripLongQuotedReplyTail(string $text): string
    {
        if (preg_match('/\n+On .{8,120} wrote:\s*\n/is', $text, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $offset = $matches[0][1];
            if ($offset > 80) {
                return rtrim(substr($text, 0, $offset));
            }
        }

        if (preg_match('/\n-{2,}\s*Original Message\s*-{2,}/i', $text, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $offset = $matches[0][1];
            if ($offset > 80) {
                return rtrim(substr($text, 0, $offset));
            }
        }

        if (preg_match('/\n\s*>/', $text, $matches, PREG_OFFSET_CAPTURE) === 1) {
            $offset = $matches[0][1];
            if ($offset > 40) {
                return rtrim(substr($text, 0, $offset));
            }
        }

        return $text;
    }

    private function streamItemFromOutgoing(OutgoingEmailMessage $message): array
    {
        $bodyText = $message->body_text;
        if ((! is_string($bodyText) || trim($bodyText) === '') && filled($message->body_html)) {
            $bodyText = $this->messageHtmlService->htmlToPlainText((string) $message->body_html);
        }
        if (! is_string($bodyText) || trim($bodyText) === '') {
            $bodyText = $message->displayPreview();
        }

        return [
            'type' => 'outbound',
            'direction' => 'outbound',
            'sort_at' => $message->sent_at?->timestamp ?? 0,
            'id' => $message->id,
            'agent_name' => (string) ($message->sentBy?->name ?? 'Agent'),
            'mailbox' => (string) $message->mailbox,
            'occurred_at' => $message->sent_at,
            'body_html' => $message->body_html,
            'body_text' => $bodyText,
            'attachments' => is_array($message->attachments) ? $message->attachments : [],
        ];
    }

    /**
     * @param  Collection<int, OutgoingEmailMessage>  $outgoing
     */
    private function incomingIsDuplicateOfOutgoing(IncomingEmailMessage $incoming, Collection $outgoing): bool
    {
        if ($outgoing->isEmpty()) {
            return false;
        }

        foreach ($outgoing as $outboundMessage) {
            if (
                filled($incoming->provider_message_id)
                && filled($outboundMessage->provider_message_id)
                && (string) $incoming->provider_message_id === (string) $outboundMessage->provider_message_id
            ) {
                return true;
            }

            if (
                filled($incoming->rfc_message_id)
                && filled($outboundMessage->rfc_message_id)
                && strtolower(trim((string) $incoming->rfc_message_id)) === strtolower(trim((string) $outboundMessage->rfc_message_id))
            ) {
                return true;
            }
        }

        if (! $this->incomingShouldUseFallbackOutgoingDedupe($incoming)) {
            return false;
        }

        $incomingSubject = $this->normalizedEmailSubject($incoming->subject);
        $incomingBodyPrefix = $this->normalizedBodyPrefixForDedupe($incoming);
        $incomingAt = $incoming->received_at;

        foreach ($outgoing as $outboundMessage) {
            if ($incomingAt === null || $outboundMessage->sent_at === null) {
                continue;
            }

            if (abs($incomingAt->diffInSeconds($outboundMessage->sent_at, false)) > 180) {
                continue;
            }

            if ($incomingSubject !== '' && $this->normalizedEmailSubject($outboundMessage->subject) !== $incomingSubject) {
                continue;
            }

            $outboundPrefix = $this->normalizedBodyPrefixForDedupe($outboundMessage);
            if ($incomingBodyPrefix === '' || $outboundPrefix === '') {
                continue;
            }

            if (
                str_starts_with($incomingBodyPrefix, $outboundPrefix)
                || str_starts_with($outboundPrefix, $incomingBodyPrefix)
            ) {
                return true;
            }
        }

        return false;
    }

    private function incomingShouldUseFallbackOutgoingDedupe(IncomingEmailMessage $incoming): bool
    {
        if (strtolower((string) $incoming->ignore_reason) === 'own_outbound') {
            return true;
        }

        return $this->incomingMessageIsOutbound($incoming);
    }

    private function normalizedEmailSubject(?string $subject): string
    {
        $normalized = strtolower(trim((string) $subject));
        while ($normalized !== '' && preg_match('/^(re|fwd):\s*/', $normalized) === 1) {
            $normalized = preg_replace('/^(re|fwd):\s*/', '', $normalized) ?? $normalized;
            $normalized = trim($normalized);
        }

        return $normalized;
    }

    private function normalizedBodyPrefixForDedupe(IncomingEmailMessage|OutgoingEmailMessage $message): string
    {
        if ($message instanceof IncomingEmailMessage) {
            $text = $message->legacyBodyText();
            if (! is_string($text) || trim($text) === '') {
                $text = $this->messageHtmlService->htmlToPlainText($message->legacyBodyHtml());
            }
            if (! is_string($text) || trim($text) === '') {
                $text = $message->displayPreview();
            }
        } else {
            $text = $message->body_text;
            if (! is_string($text) || trim($text) === '') {
                $text = $this->messageHtmlService->htmlToPlainText($message->body_html);
            }
            if (! is_string($text) || trim($text) === '') {
                $text = $message->displayPreview();
            }
        }

        $collapsed = preg_replace('/\s+/u', ' ', trim((string) $text)) ?? '';

        return mb_strtolower(mb_substr($collapsed, 0, 80));
    }

    private function streamItemFromNote(EmailInboxNote $note): array
    {
        return [
            'type' => 'note',
            'sort_at' => $note->created_at?->timestamp ?? 0,
            'id' => $note->id,
            'agent_name' => (string) ($note->user?->name ?? 'Agent'),
            'occurred_at' => $note->created_at,
            'body_text' => $note->body,
        ];
    }

    private function touchThreadState(string $threadId): EmailInboxThreadState
    {
        return EmailInboxThreadState::query()->firstOrCreate(['thread_id' => $threadId]);
    }

    private function persistSenderRuleFromThread(
        User $user,
        string $threadId,
        string $bucket,
        ?string $ruleMatchType,
    ): void {
        $message = IncomingEmailMessage::query()
            ->where('thread_id', $threadId)
            ->orderByDesc('received_at')
            ->first();

        if ($message === null) {
            return;
        }

        $fromEmail = strtolower(trim((string) $message->from_email));
        $domain = $this->emailDomain($fromEmail);
        $matchType = $ruleMatchType === 'domain' ? 'domain' : 'email';
        $matchValue = $matchType === 'domain' ? (string) $domain : $fromEmail;

        if ($matchValue === '') {
            return;
        }

        EmailInboxSenderRule::query()->updateOrCreate(
            ['match_type' => $matchType, 'match_value' => strtolower($matchValue)],
            [
                'target_bucket' => $bucket,
                'created_by_user_id' => $user->id,
            ],
        );
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $incoming
     * @return array<string, true>
     */
    private function customerEmailLookup(Collection $incoming): array
    {
        $emails = $incoming
            ->pluck('from_email')
            ->filter()
            ->map(fn (mixed $email): string => strtolower(trim((string) $email)))
            ->unique()
            ->values()
            ->all();

        if ($emails === []) {
            return [];
        }

        $matched = Order::query()
            ->whereIn('customer_email', $emails)
            ->pluck('customer_email')
            ->map(fn (mixed $email): string => strtolower(trim((string) $email)))
            ->all();

        return array_fill_keys($matched, true);
    }

    /**
     * @param  list<string>  $inboundThreadIds
     * @return list<string>
     */
    /**
     * @param  Collection<string, Collection<int, IncomingEmailMessage>>  $groups
     * @return Collection<string, Collection<int, IncomingEmailMessage>>
     */
    /**
     * @param  Collection<int, IncomingEmailMessage>  $incoming
     */
    private function stripHeavyBodiesFromIncomingCollection(Collection $incoming): void
    {
        $incoming->each(function (IncomingEmailMessage $message): void {
            $payload = $message->raw_payload;
            if (! is_array($payload)) {
                return;
            }

            unset($payload['body_html'], $payload['body_text']);
            $message->raw_payload = $payload;
        });
    }

    /**
     * @param  Collection<string, Collection<int, IncomingEmailMessage>>  $groups
     * @return Collection<string, Collection<int, IncomingEmailMessage>>
     */
    private function mergeMessageGroupsByThreadKey(Collection $groups): Collection
    {
        $merged = collect();

        foreach ($groups as $key => $messages) {
            $canonical = $this->canonicalThreadKeyFromMessages($messages, (string) $key);
            if ($merged->has($canonical)) {
                $merged->put($canonical, $merged->get($canonical)->merge($messages));
            } else {
                $merged->put($canonical, $messages);
            }
        }

        return $merged;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function canonicalThreadKeyFromMessages(Collection $messages, string $fallbackKey): string
    {
        foreach ($messages as $message) {
            $threadId = trim((string) $message->thread_id);
            if ($threadId !== '' && ! str_starts_with($threadId, 'msg:')) {
                return $threadId;
            }
        }

        return $fallbackKey;
    }

    /**
     * @param  list<string>  $threadIds
     * @return array<string, Carbon>
     */
    private function latestOutboundSentAtByThread(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }

        return OutgoingEmailMessage::query()
            ->whereIn('thread_id', $threadIds)
            ->whereNotNull('sent_at')
            ->orderByDesc('sent_at')
            ->get(['thread_id', 'sent_at'])
            ->unique('thread_id')
            ->mapWithKeys(fn (OutgoingEmailMessage $message): array => [
                (string) $message->thread_id => $message->sent_at instanceof Carbon
                    ? $message->sent_at
                    : Carbon::parse((string) $message->sent_at),
            ])
            ->all();
    }

    /**
     * @param  list<string>  $threadIds
     * @return array<string, string>
     */
    private function latestOutboundSubjectsByThread(array $threadIds): array
    {
        if ($threadIds === []) {
            return [];
        }

        return OutgoingEmailMessage::query()
            ->whereIn('thread_id', $threadIds)
            ->whereNotNull('sent_at')
            ->orderByDesc('sent_at')
            ->get(['thread_id', 'subject'])
            ->unique('thread_id')
            ->mapWithKeys(fn (OutgoingEmailMessage $message): array => [
                (string) $message->thread_id => (string) ($message->subject ?? ''),
            ])
            ->all();
    }

    /**
     * @param  Collection<int, mixed>  $timestamps
     */
    private function latestTimestamp(Collection $timestamps): ?Carbon
    {
        $latest = $timestamps
            ->filter()
            ->map(fn (mixed $at): Carbon => $at instanceof Carbon ? $at : Carbon::parse((string) $at))
            ->sortDesc()
            ->first();

        return $latest instanceof Carbon ? $latest : null;
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function threadSortTimestamp(?Carbon $lastInboundAt, ?Carbon $lastOutboundAt, Collection $messages): Carbon
    {
        if ($lastInboundAt instanceof Carbon) {
            return $lastInboundAt;
        }

        if ($lastOutboundAt instanceof Carbon) {
            return $lastOutboundAt;
        }

        $ownOutboundAt = $this->latestTimestamp(
            $messages->filter(fn (IncomingEmailMessage $m): bool => $this->incomingMessageIsOutbound($m))
                ->pluck('received_at'),
        );
        if ($ownOutboundAt instanceof Carbon) {
            return $ownOutboundAt;
        }

        $anyReceived = $this->latestTimestamp($messages->pluck('received_at'));
        if ($anyReceived instanceof Carbon) {
            return $anyReceived;
        }

        return Carbon::createFromTimestamp(0, config('app.timezone'));
    }

    /**
     * @param  Collection<int, IncomingEmailMessage>  $messages
     */
    private function threadBulkPromoKind(Collection $messages): ?string
    {
        $representative = $this->latestExternalInboundMessage($messages)
            ?? $messages->sortByDesc('received_at')->first();

        if ($representative === null) {
            return null;
        }

        foreach ($messages as $message) {
            if ($message->order_id !== null || $message->incident_id !== null) {
                return null;
            }
        }

        return $this->filterService->inboxBulkPromoKind($representative);
    }

    private function threadListPreview(?IncomingEmailMessage $latestExternalInbound, ?string $promoKind): string
    {
        $subject = trim((string) ($latestExternalInbound?->subject ?? ''));
        $preview = trim((string) ($latestExternalInbound?->displayPreview() ?? ''));

        if ($promoKind === null) {
            return $preview;
        }

        $synopsis = Str::limit($preview !== '' ? $preview : $subject, 120, '…');

        if ($subject !== '' && $synopsis !== '' && ! str_starts_with($synopsis, $subject)) {
            return Str::limit($subject.' — '.$synopsis, 160, '…');
        }

        return Str::limit($subject !== '' ? $subject : $synopsis, 160, '…');
    }

    /**
     * @param  list<array<string, mixed>>  $threads
     * @return list<array<string, mixed>>
     */
    private function dedupeThreadIndexRows(array $threads): array
    {
        $byId = [];

        foreach ($threads as $thread) {
            $id = (string) $thread['thread_id'];
            if (! isset($byId[$id])) {
                $byId[$id] = $thread;

                continue;
            }

            $existingSort = $byId[$id]['sort_at'] ?? null;
            $candidateSort = $thread['sort_at'] ?? null;
            if ($candidateSort instanceof Carbon && (! $existingSort instanceof Carbon || $candidateSort->greaterThan($existingSort))) {
                $byId[$id] = $thread;
            }
        }

        return array_values($byId);
    }

    private function outboundOnlyThreadIdsForIndex(array $inboundThreadIds): array
    {
        $outboundQuery = OutgoingEmailMessage::query()
            ->whereNotNull('thread_id')
            ->where('thread_id', '!=', '')
            ->whereNotNull('sent_at');

        $cutoff = $this->inboxNotBefore();
        if ($cutoff !== null) {
            $outboundQuery->where('sent_at', '>=', $cutoff);
        }

        $outboundThreadIds = $outboundQuery
            ->distinct()
            ->pluck('thread_id')
            ->filter()
            ->values()
            ->all();

        return array_values(array_diff($outboundThreadIds, $inboundThreadIds));
    }

    /**
     * @return array{total: int, customers: int, others: int}
     */
    private function computeNeedsReplyCounts(): array
    {
        $threads = $this->buildThreadIndex();
        $customers = 0;
        $others = 0;
        foreach ($threads as $thread) {
            if (! $thread['needs_reply']) {
                continue;
            }
            if ($thread['bucket'] === 'customers') {
                $customers++;
            } elseif ($thread['bucket'] === 'others') {
                $others++;
            }
        }

        return [
            'total' => $customers + $others,
            'customers' => $customers,
            'others' => $others,
        ];
    }

    private function inboxNotBefore(): ?Carbon
    {
        $raw = config('inbound_email.inbox.not_before');
        if ($raw === null || $raw === '') {
            return null;
        }

        return Carbon::parse((string) $raw, config('app.timezone'));
    }

    private function applyInboxNotBefore(Builder $query): void
    {
        $cutoff = $this->inboxNotBefore();
        if ($cutoff !== null) {
            $query->where('received_at', '>=', $cutoff);
        }
    }

    private function emailDomain(string $email): ?string
    {
        $parts = explode('@', $email);

        return count($parts) === 2 && $parts[1] !== '' ? strtolower($parts[1]) : null;
    }

    private function isAutomatedSenderLocalPart(string $fromEmail): bool
    {
        $local = strtolower((string) strstr($fromEmail, '@', true));
        foreach (['no-reply', 'noreply', 'mailer-daemon', 'postmaster'] as $token) {
            if (str_contains($local, $token)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $thread
     */
    private function threadMatchesSearch(array $thread, string $search): bool
    {
        $needle = Str::lower($search);
        $desk = is_array($thread['desk'] ?? null) ? $thread['desk'] : [];

        $haystack = Str::lower(implode(' ', array_filter([
            $thread['subject'] ?? '',
            $thread['from_name'] ?? '',
            $thread['from_email'] ?? '',
            $thread['to_email'] ?? '',
            $thread['display_title'] ?? '',
            $thread['display_subtitle'] ?? '',
            $thread['preview'] ?? '',
            $desk['order_id'] ?? '',
        ])));

        return str_contains($haystack, $needle);
    }

    /**
     * @return array{type: string, user_id?: int}
     */
    private function parseOwnerFilter(string $ownerFilter): array
    {
        $ownerFilter = trim($ownerFilter);
        if ($ownerFilter === '' || $ownerFilter === 'all') {
            return ['type' => 'all'];
        }
        if ($ownerFilter === 'unassigned') {
            return ['type' => 'unassigned'];
        }
        if (ctype_digit($ownerFilter)) {
            return ['type' => 'user', 'user_id' => (int) $ownerFilter];
        }

        return ['type' => 'all'];
    }

    /**
     * @param  array{name?: ?string, user_id?: ?int}  $owner
     * @param  array{type: string, user_id?: int}  $filter
     */
    private function threadMatchesOwnerFilter(array $owner, array $filter, ?User $viewer): bool
    {
        $ownerId = $owner['user_id'] ?? null;

        return match ($filter['type']) {
            'unassigned' => $ownerId === null,
            'user' => $ownerId !== null && (int) $ownerId === (int) ($filter['user_id'] ?? 0),
            default => true,
        };
    }

    /**
     * @param  array<string, mixed>  $thread
     * @return array<string, mixed>
     */
    private function threadRowWithSlaPresentation(array $thread, ?User $viewer): array
    {
        $isClosingAck = false;
        if ($thread['needs_reply']) {
            $isClosingAck = $this->inboxAcknowledgmentDetector->isEmailClosingAck(
                (string) $thread['thread_id'],
                (string) ($thread['latest_inbound_preview'] ?? $thread['preview'] ?? ''),
                $thread['last_inbound_at'] ?? null,
                $thread['last_outbound_at'] ?? null,
            );
        }

        $lastInboundAt = $this->hydrateInboxTimestamp($thread['last_inbound_at'] ?? null);

        $sla = $thread['needs_reply']
            ? $this->slaDotPresentationForNeedsReply(
                $lastInboundAt,
                $thread['owner']['user_id'] ?? null,
                $viewer?->id,
                $isClosingAck,
            )
            : ['dot_class' => null, 'tooltip' => null];

        return array_merge($thread, [
            'is_closing_ack' => $isClosingAck,
            'sla_dot_class' => $sla['dot_class'],
            'sla_dot_tooltip' => $sla['tooltip'],
        ]);
    }

    /**
     * @return array{dot_class: ?string, tooltip: ?string}
     */
    private function slaDotPresentationForNeedsReply(
        ?Carbon $lastInboundAt,
        ?int $ownerUserId,
        ?int $viewerUserId,
        bool $isClosingAck,
    ): array {
        if ($isClosingAck) {
            return [
                'dot_class' => 'wa-inbox-dot--closing-ack',
                'tooltip' => 'Closing acknowledgment — safe to Archive',
            ];
        }

        return $this->slaDotPresentation($lastInboundAt, $ownerUserId, $viewerUserId);
    }

    /**
     * @return array{dot_class: ?string, tooltip: ?string}
     */
    private function slaDotPresentation(?Carbon $lastInboundAt, ?int $ownerUserId, ?int $viewerUserId): array
    {
        if ($lastInboundAt === null) {
            return ['dot_class' => null, 'tooltip' => null];
        }

        $now = now();
        [$assignee, $schedule] = $this->resolveSlaSchedule($ownerUserId, $viewerUserId);
        $workingMinutes = $this->businessHoursSlaCalculator->elapsedBusinessMinutes(
            $lastInboundAt,
            $now,
            $assignee,
            $schedule,
        );

        if ($workingMinutes > self::INBOX_SLA_DELAYED_MINUTES) {
            return [
                'dot_class' => 'wa-inbox-dot--delayed',
                'tooltip' => sprintf('Waiting %d working min', $workingMinutes),
            ];
        }

        return [
            'dot_class' => null,
            'tooltip' => $workingMinutes > 0
                ? sprintf('Waiting %d working min', $workingMinutes)
                : 'Needs reply',
        ];
    }

    /**
     * @return array{0: ?User, 1: TeamMemberWorkSchedule}
     */
    private function resolveSlaSchedule(?int $ownerUserId, ?int $viewerUserId): array
    {
        foreach ([$ownerUserId, $viewerUserId] as $candidateId) {
            if ($candidateId === null || $candidateId <= 0) {
                continue;
            }
            $user = User::query()->find($candidateId);
            if ($user !== null) {
                $schedule = $this->workCalendarService->scheduleFor($user);
                if ($schedule !== null) {
                    return [$user, $schedule];
                }
            }
        }

        return [null, $this->defaultInboxSchedule()];
    }

    private function defaultInboxSchedule(): TeamMemberWorkSchedule
    {
        return new TeamMemberWorkSchedule([
            'work_start_time' => '10:00:00',
            'work_end_time' => '19:00:00',
            'lunch_start_time' => '13:30:00',
            'lunch_end_time' => '14:30:00',
            'short_break_count' => 0,
            'short_break_minutes' => 0,
            'weekly_off_days' => [Carbon::SUNDAY],
        ]);
    }

    public function archiveNeedsReply(string $threadId, ?int $dismissedByUserId = null): void
    {
        $this->touchThreadState($threadId)->update([
            'needs_reply_dismissed_at' => now(),
            'needs_reply_dismissed_by_user_id' => $dismissedByUserId,
        ]);
        $this->forgetNeedsReplyCache();
    }

    public function unarchiveNeedsReply(string $threadId): void
    {
        EmailInboxThreadState::query()
            ->where('thread_id', $threadId)
            ->update([
                'needs_reply_dismissed_at' => null,
                'needs_reply_dismissed_by_user_id' => null,
            ]);
        $this->forgetNeedsReplyCache();
    }

    public function clearNeedsReplyDismissOnInbound(string $threadId): void
    {
        EmailInboxThreadState::query()
            ->where('thread_id', $threadId)
            ->whereNotNull('needs_reply_dismissed_at')
            ->update([
                'needs_reply_dismissed_at' => null,
                'needs_reply_dismissed_by_user_id' => null,
            ]);
    }

    public function handleInboundMessage(IncomingEmailMessage $message): void
    {
        if ($message->status === IncomingEmailMessageStatus::Ignored) {
            return;
        }

        try {
            app(SecondaryContactLinkService::class)->tryAutoLinkEmailFromMessage($message);
        } catch (\Throwable) {
            // Never fail ingestion for secondary-link automation.
        }

        $threadId = $this->effectiveThreadId($message);
        $this->clearNeedsReplyDismissOnInbound($threadId);
        $this->autoAssignOnInboundIfUnassigned($message, $threadId);
        $this->forgetNeedsReplyCache();
    }

    public function autoAssignOnInboundIfUnassigned(IncomingEmailMessage $message, string $threadId): void
    {
        $state = EmailInboxThreadState::query()->where('thread_id', $threadId)->first();
        if ($state?->assigned_to_user_id !== null) {
            return;
        }

        $desk = $this->deskContext(collect([$message]));
        $customerPhone = isset($desk['customer_phone']) ? (string) $desk['customer_phone'] : null;
        $fromEmail = strtolower(trim((string) $message->from_email));

        $agent = $this->customerLastInteractedAgentResolver->resolve(
            $customerPhone,
            $fromEmail !== '' ? $fromEmail : null,
            fn (User $user): bool => $this->isInboxSupportOwner($user),
        );

        if ($agent === null) {
            return;
        }

        $this->touchThreadState($threadId)->update(['assigned_to_user_id' => $agent->id]);
    }
}