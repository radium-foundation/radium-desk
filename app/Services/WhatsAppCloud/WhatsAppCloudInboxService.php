<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\IncidentStatus;
use App\Models\BonvoiceCallEvent;
use App\Models\Incident;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\TeamMemberWorkSchedule;
use App\Models\User;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Models\WhatsAppThreadNote;
use App\Services\AlreadyWhitelistedUnlockService;
use App\Services\Bonvoice\BonvoiceAgentResolver;
use App\Services\Bonvoice\BonvoiceCustomerCallService;
use App\Services\Inbox\CustomerLastInteractedAgentResolver;
use App\Services\Inbox\InboxAcknowledgmentDetector;
use App\Services\Inbox\SecondaryContactLinkService;
use App\Services\Inbox\WhatsAppInboundNeedsReplyNoiseFilter;
use App\Services\Operations\BusinessHoursSlaCalculator;
use App\Services\Operations\OperationsQueueClassifier;
use App\Services\Operations\WorkCalendarService;
use App\Services\ServiceCaseAssignmentService;
use App\Support\BonvoiceCallStatuses;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class WhatsAppCloudInboxService
{
    private const TABS = ['customers', 'unknown', 'auto', 'spam'];

    private const NEEDS_REPLY_CACHE_KEY = 'wa_cloud_needs_reply_counts_v2';

    private const NEEDS_REPLY_CACHE_SECONDS = 45;

    private const INBOX_SLA_DELAYED_MINUTES = 10;

    /**
     * Shown when the WhatsApp Inbox owner dropdown tries to take a case that is
     * still in the Admin Ready Queue. Automatic reply, inbound, and call sync
     * skip reassignment quietly so the message itself still sends.
     */
    public const ADMIN_READY_QUEUE_OWNERSHIP_MESSAGE = 'This case is in the Admin Ready Queue awaiting a Service Reference. Place a Business Hold or Refund, or reassign it from the Case Workspace.';

    /** @var list<string> */
    private const PRIORITY_TEMPLATE_NAMES = [
        'driver_guides',
        'support_schedule',
        'support_schedule_followup',
        'support_booking_confirmation',
        'order_tracking_update',
        'final_reminder_before_closure',
        'wrong_serial',
        'completed',
    ];

    /** @var list<string> */
    private const PRIMARY_LINKED_COMPLETION_TEMPLATE_KEYS = [
        'driver_installation_guide',
        'order_completed',
        'driver_guides',
        'completed',
    ];

    /**
     * @var null|array{
     *     key: string,
     *     messages_by_wa_id: Collection<string, WhatsAppCloudMessage>,
     *     last_at_by_wa_id: Collection<string, string>,
     * }
     */
    private ?array $actionableInboundMemo = null;

    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
        private readonly BusinessHoursSlaCalculator $businessHoursSlaCalculator,
        private readonly WorkCalendarService $workCalendarService,
        private readonly BonvoiceCustomerCallService $bonvoiceCustomerCallService,
        private readonly BonvoiceAgentResolver $bonvoiceAgentResolver,
        private readonly CustomerLastInteractedAgentResolver $customerLastInteractedAgentResolver,
        private readonly ServiceCaseAssignmentService $serviceCaseAssignmentService,
        private readonly OperationsQueueClassifier $operationsQueueClassifier,
        private readonly InboxAcknowledgmentDetector $inboxAcknowledgmentDetector,
        private readonly WhatsAppInboundNeedsReplyNoiseFilter $whatsAppInboundNeedsReplyNoiseFilter,
        private readonly WhatsAppCloudLinkedPhoneInboxPresenter $linkedPhoneInboxPresenter,
    ) {}

    /**
     * @return array{
     *     threads: list<array<string, mixed>>,
     *     tab_counts: array{customers: int, unknown: int, auto: int, spam: int},
     *     active_tab: string,
     *     needs_reply_count: int,
     * }
     */
    public function threads(
        ?string $search = null,
        string $tab = 'customers',
        bool $needsReplyOnly = false,
        int $limit = 40,
        ?string $preferredWaId = null,
        bool $inferTabFromPreferredWaId = false,
        ?User $viewer = null,
        ?string $ownerFilter = null,
    ): array {
        $limit = max(1, min(100, $limit));
        $search = $search !== null ? trim($search) : '';
        $tab = in_array($tab, self::TABS, true) ? $tab : 'customers';

        $latestIdSub = $this->threadBaseQuery($search)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy('wa_id');

        /** @var Collection<int, WhatsAppCloudMessage> $latestMessages */
        $latestMessages = WhatsAppCloudMessage::query()
            ->joinSub($latestIdSub, 'latest_threads', function ($join): void {
                $join->on('whatsapp_cloud_messages.id', '=', 'latest_threads.latest_id');
            })
            ->orderByDesc('whatsapp_cloud_messages.created_at')
            ->get([
                'whatsapp_cloud_messages.id',
                'whatsapp_cloud_messages.wa_id',
                'whatsapp_cloud_messages.customer_phone',
                'whatsapp_cloud_messages.contact_name',
                'whatsapp_cloud_messages.direction',
                'whatsapp_cloud_messages.is_auto_reply',
                'whatsapp_cloud_messages.message_type',
                'whatsapp_cloud_messages.body',
                'whatsapp_cloud_messages.media_mime',
                'whatsapp_cloud_messages.created_at',
            ]);

        if ($latestMessages->isEmpty()) {
            return [
                'threads' => [],
                'tab_counts' => ['customers' => 0, 'unknown' => 0, 'auto' => 0, 'spam' => 0],
                'active_tab' => $tab,
                'needs_reply_count' => 0,
            ];
        }

        $classification = $this->classifyThreads($latestMessages);

        $tabCounts = ['customers' => 0, 'unknown' => 0, 'auto' => 0, 'spam' => 0];
        foreach ($classification['bucket_by_wa_id'] as $bucket) {
            if (isset($tabCounts[$bucket])) {
                $tabCounts[$bucket]++;
            }
        }

        if ($preferredWaId !== null && $preferredWaId !== '') {
            $normalizedPreferred = $this->phoneNormalizer->normalizeWaId($preferredWaId);
            $inferred = $classification['bucket_by_wa_id'][$normalizedPreferred] ?? 'customers';
            if ($inferTabFromPreferredWaId || $inferred !== $tab) {
                $tab = $inferred;
            }
        }

        $waIds = $latestMessages->pluck('wa_id')->unique()->values()->all();

        $this->inboxAcknowledgmentDetector->preloadWhatsAppHumanOutboundsForWaIds($waIds);

        try {
            return $this->buildThreadsPayload(
                $latestMessages,
                $classification,
                $waIds,
                $search,
                $tab,
                $needsReplyOnly,
                $limit,
                $preferredWaId,
                $inferTabFromPreferredWaId,
                $viewer,
                $ownerFilter,
                $tabCounts,
            );
        } finally {
            $this->inboxAcknowledgmentDetector->clearWhatsAppHumanOutboundPreload();
            $this->actionableInboundMemo = null;
        }
    }

    /**
     * @param  Collection<int, WhatsAppCloudMessage>  $latestMessages
     * @param  array{
     *     bucket_by_wa_id: array<string, string>,
     *     desk_by_wa_id: array<string, array{customer_name: ?string, reference: ?string}>,
     *     case_owner_by_wa_id: array<string, array{case_owner_name: ?string, case_owner_initials: ?string, case_owner_user_id: ?int}>,
     * }  $classification
     * @param  list<string>  $waIds
     * @param  array{customers: int, unknown: int, auto: int, spam: int}  $tabCounts
     * @return array{
     *     threads: list<array<string, mixed>>,
     *     tab_counts: array{customers: int, unknown: int, auto: int, spam: int},
     *     active_tab: string,
     *     needs_reply_count: int,
     * }
     */
    private function buildThreadsPayload(
        Collection $latestMessages,
        array $classification,
        array $waIds,
        string $search,
        string $tab,
        bool $needsReplyOnly,
        int $limit,
        ?string $preferredWaId,
        bool $inferTabFromPreferredWaId,
        ?User $viewer,
        ?string $ownerFilter,
        array $tabCounts,
    ): array {
        $ownerFilter = $this->normalizeOwnerFilter($ownerFilter);

        $lastInboundQuery = WhatsAppCloudMessage::query()
            ->selectRaw('wa_id, MAX(created_at) as last_inbound_at')
            ->where('direction', 'inbound')
            ->whereIn('wa_id', $waIds);
        $this->applyInboxNotBefore($lastInboundQuery);
        $lastInboundByWaId = $lastInboundQuery
            ->groupBy('wa_id')
            ->pluck('last_inbound_at', 'wa_id');

        $lastActionableInboundByWaId = $this->lastActionableInboundAtByWaId($waIds);
        $lastHumanOutboundByWaId = $this->lastHumanOutboundAtByWaId($waIds);
        $lastSelfServeIraOutboundByWaId = $this->lastSelfServeIraOutboundAtByWaId($waIds);

        $dismissedAtByWaId = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->whereNotNull('needs_reply_dismissed_at')
            ->pluck('needs_reply_dismissed_at', 'wa_id');

        $linkedPrimaryCompletionByWaId = $this->linkedPrimaryCompletionResolvedAtByWaId(
            $waIds,
            $lastActionableInboundByWaId,
        );

        $needsReplyFor = function (WhatsAppCloudMessage $message) use (
            $lastActionableInboundByWaId,
            $lastHumanOutboundByWaId,
            $lastSelfServeIraOutboundByWaId,
            $linkedPrimaryCompletionByWaId,
            $dismissedAtByWaId,
        ): bool {
            $lastActionableRaw = $lastActionableInboundByWaId->get($message->wa_id);
            $lastActionableInboundAt = $lastActionableRaw !== null ? Carbon::parse($lastActionableRaw) : null;
            $lastHumanOutboundRaw = $lastHumanOutboundByWaId->get($message->wa_id);
            $lastHumanOutboundAt = $lastHumanOutboundRaw !== null ? Carbon::parse($lastHumanOutboundRaw) : null;
            $lastSelfServeRaw = $lastSelfServeIraOutboundByWaId->get($message->wa_id);
            $lastSelfServeIraOutboundAt = $lastSelfServeRaw !== null ? Carbon::parse($lastSelfServeRaw) : null;
            $linkedPrimaryRaw = $linkedPrimaryCompletionByWaId->get($message->wa_id);
            $linkedPrimaryCompletionAt = $linkedPrimaryRaw !== null ? Carbon::parse($linkedPrimaryRaw) : null;
            $dismissedRaw = $dismissedAtByWaId->get($message->wa_id);
            $dismissedAt = $dismissedRaw !== null ? Carbon::parse($dismissedRaw) : null;

            return $this->threadNeedsReply(
                $message,
                $lastActionableInboundAt,
                $lastHumanOutboundAt,
                $dismissedAt,
                $lastSelfServeIraOutboundAt,
                $linkedPrimaryCompletionAt,
            );
        };

        $windowStart = now()->subHours(24);

        $ignoreNeedsReplyFilter = in_array($tab, ['auto', 'spam'], true);
        $globalSearch = $search !== '';
        $unifiedNeedsReply = $needsReplyOnly && ! $ignoreNeedsReplyFilter && ! $globalSearch;

        $matchesOwner = fn (WhatsAppCloudMessage $message): bool => $this->threadMatchesOwnerFilter(
            $classification['case_owner_by_wa_id'][$message->wa_id] ?? null,
            $ownerFilter,
            $viewer,
        );

        if ($globalSearch) {
            $filtered = $latestMessages
                ->sortByDesc('created_at')
                ->take($limit)
                ->values();

            $needsReplyCount = $latestMessages
                ->filter(function (WhatsAppCloudMessage $message) use ($classification, $needsReplyFor): bool {
                    $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
                    if (! in_array($bucket, ['customers', 'unknown'], true)) {
                        return false;
                    }

                    return $needsReplyFor($message);
                })
                ->count();

            $insertDividerAt = null;
            $othersDividerCount = 0;
        } elseif ($unifiedNeedsReply) {
            $needsReplyMessages = $latestMessages
                ->filter(function (WhatsAppCloudMessage $message) use ($classification, $matchesOwner, $needsReplyFor): bool {
                    $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
                    if (! in_array($bucket, ['customers', 'unknown'], true)) {
                        return false;
                    }
                    if (! $needsReplyFor($message)) {
                        return false;
                    }

                    return $matchesOwner($message);
                });

            $customerMessages = $needsReplyMessages
                ->filter(fn (WhatsAppCloudMessage $message): bool => ($classification['bucket_by_wa_id'][$message->wa_id] ?? '') === 'customers')
                ->sortByDesc('created_at')
                ->values();
            $otherMessages = $needsReplyMessages
                ->filter(fn (WhatsAppCloudMessage $message): bool => ($classification['bucket_by_wa_id'][$message->wa_id] ?? '') === 'unknown')
                ->sortByDesc('created_at')
                ->values();

            $needsReplyCount = $needsReplyMessages->count();
            $filtered = $customerMessages->concat($otherMessages)->take($limit)->values();
            $insertDividerAt = $customerMessages->isNotEmpty() && $otherMessages->isNotEmpty()
                ? $customerMessages->count()
                : null;
            $othersDividerCount = $otherMessages->count();
        } else {
            $tabMessages = $latestMessages->filter(function (WhatsAppCloudMessage $message) use ($classification, $tab): bool {
                return ($classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown') === $tab;
            });

            $needsReplyCount = $tabMessages
                ->filter(fn (WhatsAppCloudMessage $message): bool => $needsReplyFor($message))
                ->filter($matchesOwner)
                ->count();

            $filtered = $tabMessages
                ->filter(function (WhatsAppCloudMessage $message) use ($needsReplyOnly, $ignoreNeedsReplyFilter, $matchesOwner, $needsReplyFor): bool {
                    if ($needsReplyOnly && ! $ignoreNeedsReplyFilter && ! $needsReplyFor($message)) {
                        return false;
                    }

                    return $matchesOwner($message);
                })
                ->values();

            $insertDividerAt = null;
            $othersDividerCount = 0;
        }

        if ($preferredWaId !== null && $preferredWaId !== '') {
            $normalizedPreferred = $this->phoneNormalizer->normalizeWaId($preferredWaId);
            $hasPreferred = $filtered->contains(fn (WhatsAppCloudMessage $message): bool => $message->wa_id === $normalizedPreferred);
            if (! $hasPreferred) {
                $preferredMessage = $latestMessages->firstWhere('wa_id', $normalizedPreferred);
                if ($preferredMessage !== null) {
                    $preferredBucket = $classification['bucket_by_wa_id'][$normalizedPreferred] ?? '';
                    $preferredAllowed = $globalSearch
                        ? true
                        : ($unifiedNeedsReply
                            ? in_array($preferredBucket, ['customers', 'unknown'], true)
                            : $preferredBucket === $tab);
                    $mayPrependPreferred = $globalSearch
                        || $ignoreNeedsReplyFilter
                        || ! $needsReplyOnly
                        || $needsReplyFor($preferredMessage);
                    if ($preferredAllowed && $mayPrependPreferred) {
                        $filtered = $filtered->prepend($preferredMessage);
                    }
                }
            }
        }

        $previewInboundByWaId = $this->actionableInboundDataForWaIds($waIds)['messages_by_wa_id'];
        $displayWaIds = $filtered->pluck('wa_id')->unique()->values()->all();
        $displayMessageByWaId = $this->latestThreadDisplayMessagesByWaId($displayWaIds);

        $threads = $filtered
            ->values()
            ->map(function (WhatsAppCloudMessage $message, int $index) use (
                $lastInboundByWaId,
                $lastActionableInboundByWaId,
                $windowStart,
                $classification,
                $previewInboundByWaId,
                $displayMessageByWaId,
                $insertDividerAt,
                $othersDividerCount,
                $needsReplyFor,
            ): array {
                $lastInboundRaw = $lastInboundByWaId->get($message->wa_id);
                if ($lastInboundRaw === null && $message->direction === 'inbound' && $message->created_at !== null) {
                    $lastInboundRaw = $message->created_at;
                }
                $lastInboundAt = $lastInboundRaw !== null
                    ? Carbon::parse($lastInboundRaw)
                    : null;
                $lastActionableRaw = $lastActionableInboundByWaId->get($message->wa_id);
                $lastActionableInboundAt = $lastActionableRaw !== null
                    ? Carbon::parse($lastActionableRaw)
                    : null;

                $desk = $classification['desk_by_wa_id'][$message->wa_id] ?? null;
                $caseOwner = $classification['case_owner_by_wa_id'][$message->wa_id] ?? null;
                $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
                $needsReply = $needsReplyFor($message);
                $isClosingAck = $needsReply && $this->inboxAcknowledgmentDetector->isWhatsAppClosingAck($message, $lastActionableInboundAt);
                $slaPresentation = $needsReply
                    ? $this->slaDotPresentationForNeedsReply(
                        $lastActionableInboundAt,
                        is_array($caseOwner) ? ($caseOwner['case_owner_user_id'] ?? null) : null,
                        $isClosingAck,
                    )
                    : ['dot_class' => null, 'tooltip' => null];
                $displayLines = $this->threadListDisplayLines(
                    $bucket,
                    $message->wa_id,
                    $message->customer_phone,
                    $message->contact_name,
                    is_array($desk) ? $desk : null,
                );
                $previewInbound = $previewInboundByWaId->get($message->wa_id);
                $displayMessage = $displayMessageByWaId->get($message->wa_id) ?? $message;
                $previewMuted = $message->isNonActionableInbound()
                    && ! $displayMessageByWaId->has($message->wa_id);
                $previewText = $previewMuted
                    ? 'Unsupported message'
                    : $this->threadListPreview($displayMessage, $previewInbound);

                $row = [
                    'wa_id' => $message->wa_id,
                    'customer_phone' => $message->customer_phone,
                    'contact_name' => $message->contact_name,
                    'display_title' => $displayLines['title'],
                    'display_subtitle' => $displayLines['subtitle'],
                    'preview' => $previewText,
                    'preview_muted' => $previewMuted,
                    'created_at' => $displayMessage->created_at ?? $message->created_at,
                    'latest_direction' => $message->direction,
                    'latest_is_auto_reply' => (bool) $message->is_auto_reply,
                    'needs_reply' => $needsReply,
                    'is_closing_ack' => $isClosingAck,
                    'last_inbound_at' => $lastInboundAt,
                    'within_24h_window' => $lastInboundAt !== null && $lastInboundAt->greaterThanOrEqualTo($windowStart),
                    'desk_customer_name' => is_array($desk) ? ($desk['customer_name'] ?? null) : null,
                    'desk_reference' => is_array($desk) ? ($desk['reference'] ?? null) : null,
                    'case_owner_name' => $caseOwner['case_owner_name'] ?? null,
                    'case_owner_initials' => $caseOwner['case_owner_initials'] ?? null,
                    'case_owner_user_id' => $caseOwner['case_owner_user_id'] ?? null,
                    'sla_dot_class' => $slaPresentation['dot_class'],
                    'sla_dot_tooltip' => $slaPresentation['tooltip'],
                    'is_spam' => ($classification['bucket_by_wa_id'][$message->wa_id] ?? '') === 'spam',
                    'bucket' => $bucket,
                    'is_other_bucket' => $bucket === 'unknown',
                ];

                if ($insertDividerAt !== null && $index === $insertDividerAt) {
                    $row['section_divider'] = 'Others · '.$othersDividerCount;
                }

                return $row;
            })
            ->values()
            ->all();

        return [
            'threads' => $threads,
            'tab_counts' => $tabCounts,
            'active_tab' => $tab,
            'needs_reply_count' => $needsReplyCount,
        ];
    }

    public function tabForWaId(string $waId): string
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $message = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->orderByDesc('id')
            ->first();

        if ($message === null) {
            return 'customers';
        }

        $classification = $this->classifyThreads(collect([$message]));

        return $classification['bucket_by_wa_id'][$waId] ?? 'unknown';
    }

    /**
     * @param  Collection<int, WhatsAppCloudMessage>  $latestMessages
     * @return array{
     *     bucket_by_wa_id: array<string, string>,
     *     desk_by_wa_id: array<string, array{customer_name: ?string, reference: ?string}>,
     *     case_owner_by_wa_id: array<string, array{case_owner_name: ?string, case_owner_initials: ?string, case_owner_user_id: ?int}>,
     * }
     */
    private function classifyThreads(Collection $latestMessages): array
    {
        $waIds = $latestMessages->pluck('wa_id')->unique()->values()->all();

        $spamWaIds = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->where('is_spam', true)
            ->pluck('wa_id')
            ->flip();

        $phoneLookup = $this->phoneLookupMap($latestMessages);
        $allPhones = [];
        foreach ($phoneLookup as $variants) {
            foreach ($variants as $phone) {
                $allPhones[] = $phone;
            }
        }
        $allPhones = array_values(array_unique($allPhones));

        /** @var Collection<int, Order> $ordersMatchingPhones */
        $ordersMatchingPhones = collect();
        $matchedPhoneSet = [];
        if ($allPhones !== []) {
            $ordersMatchingPhones = Order::query()
                ->whereIn('customer_phone', $allPhones)
                ->get(['id', 'customer_phone', 'customer_name', 'order_id']);

            $matchedPhoneSet = $ordersMatchingPhones
                ->pluck('customer_phone')
                ->unique()
                ->flip()
                ->all();
        }

        $deskByPhone = [];
        $caseOwnerByPhone = [];
        if ($matchedPhoneSet !== []) {
            $phones = array_keys($matchedPhoneSet);
            $incidents = Incident::query()
                ->whereIn('status', IncidentStatus::operationallyActive())
                ->whereHas('order', static function (Builder $query) use ($phones): void {
                    $query->whereIn('customer_phone', $phones);
                })
                ->with(['order:id,customer_phone,customer_name,order_id', 'assignee.roles'])
                ->orderByDesc('id')
                ->get();

            foreach ($incidents as $incident) {
                $phone = (string) ($incident->order?->customer_phone ?? '');
                if ($phone === '') {
                    continue;
                }
                if (! isset($deskByPhone[$phone])) {
                    $deskByPhone[$phone] = [
                        'customer_name' => $incident->order?->customer_name,
                        'reference' => $incident->order?->order_id ?: $incident->reference_no,
                    ];
                }
                if (! isset($caseOwnerByPhone[$phone]) && $this->isInboxSupportOwner($incident->assignee)) {
                    $caseOwnerByPhone[$phone] = [
                        'case_owner_name' => (string) $incident->assignee->name,
                        'case_owner_initials' => $incident->assignee->initials(),
                        'case_owner_user_id' => (int) $incident->assignee->id,
                    ];
                }
            }

            foreach ($ordersMatchingPhones->sortByDesc('id') as $order) {
                $phone = (string) $order->customer_phone;
                if (isset($deskByPhone[$phone])) {
                    continue;
                }
                $deskByPhone[$phone] = [
                    'customer_name' => $order->customer_name,
                    'reference' => $order->order_id,
                ];
            }
        }

        $waIdsWithInbound = WhatsAppCloudMessage::query()
            ->where('direction', 'inbound')
            ->whereIn('wa_id', $waIds)
            ->distinct()
            ->pluck('wa_id')
            ->flip();

        $secondaryLinkedContacts = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->whereNotNull('linked_order_id')
            ->get()
            ->keyBy('wa_id');

        $secondaryLinkService = app(SecondaryContactLinkService::class);
        $secondaryDeskByWaId = $secondaryLinkService->batchDeskListMetaForWhatsAppContacts($secondaryLinkedContacts);

        $bucketByWaId = [];
        $deskByWaId = [];
        $caseOwnerByWaId = [];

        foreach ($latestMessages as $message) {
            $waId = $message->wa_id;
            if (isset($spamWaIds[$waId])) {
                $bucketByWaId[$waId] = 'spam';

                continue;
            }

            $isCustomer = false;
            $deskMeta = null;
            $caseOwnerMeta = null;
            foreach ($phoneLookup[$waId] ?? [] as $phone) {
                if (isset($matchedPhoneSet[$phone])) {
                    $isCustomer = true;
                    $deskMeta = $deskByPhone[$phone] ?? $deskMeta;
                    $caseOwnerMeta = $caseOwnerByPhone[$phone] ?? $caseOwnerMeta;
                }
            }

            if (! $isCustomer && isset($secondaryDeskByWaId[$waId])) {
                $isCustomer = true;
                $deskMeta = $secondaryDeskByWaId[$waId];
            }

            if (! isset($waIdsWithInbound[$waId])) {
                $bucketByWaId[$waId] = 'auto';
            } else {
                $bucketByWaId[$waId] = $isCustomer ? 'customers' : 'unknown';
            }
            if ($deskMeta !== null) {
                $deskByWaId[$waId] = $deskMeta;
            }
            if ($caseOwnerMeta !== null) {
                $caseOwnerByWaId[$waId] = $caseOwnerMeta;
            }
        }

        return [
            'bucket_by_wa_id' => $bucketByWaId,
            'desk_by_wa_id' => $deskByWaId,
            'case_owner_by_wa_id' => $caseOwnerByWaId,
        ];
    }

    /**
     * @param  Collection<int, WhatsAppCloudMessage>  $latestMessages
     * @return array<string, list<string>>
     */
    private function phoneLookupMap(Collection $latestMessages): array
    {
        $map = [];
        foreach ($latestMessages as $message) {
            $variants = array_values(array_unique(array_filter([
                trim((string) $message->customer_phone),
                $this->phoneNormalizer->customerPhoneFromWaId($message->wa_id),
                $message->wa_id,
            ], static fn (string $v): bool => $v !== '')));
            $map[$message->wa_id] = $variants;
        }

        return $map;
    }

    /**
     * @return array{
     *     messages: list<array<string, mixed>>,
     *     customer_360_url: ?string,
     *     within_24h_window: bool,
     *     contact_name: ?string,
     *     customer_phone: ?string,
     *     is_spam: bool,
     *     find_order_url: ?string,
     *     incident_id: ?int,
     *     order_id: ?string,
     *     window_expires_at: ?string,
     *     template_context: array{customer_name: ?string, order_id: ?string, device_model: ?string},
     * }
     */
    public function threadMessages(string $waId, int $limit = 100): array
    {
        $limit = max(1, min(200, $limit));
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        $rows = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->with(['sender:id,name'])
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->sortBy('id')
            ->values();

        $latestInbound = $rows
            ->filter(fn (WhatsAppCloudMessage $m): bool => $m->direction === 'inbound')
            ->sortByDesc('id')
            ->first();

        $lastInboundAt = $latestInbound?->created_at;
        $withinWindow = $lastInboundAt !== null && $lastInboundAt->greaterThanOrEqualTo(now()->subHours(24));

        $contactName = $rows->sortByDesc('id')->first(fn (WhatsAppCloudMessage $m): bool => filled($m->contact_name))?->contact_name;
        $customerPhone = $rows->sortByDesc('id')->first()?->customer_phone ?? $this->phoneNormalizer->customerPhoneFromWaId($waId);

        $deskContext = $this->resolveDeskContextForPhone($customerPhone);
        $hasPrimaryDeskMatch = $deskContext['customer_360_url'] !== null;
        $caseOwner = $this->resolveCaseOwnerMetaForPhone($customerPhone);
        $contact = WhatsAppCloudContact::query()->where('wa_id', $waId)->first();
        $isSpam = (bool) ($contact?->is_spam ?? false);

        if (! $hasPrimaryDeskMatch) {
            $secondaryDesk = app(SecondaryContactLinkService::class)->deskContextFromWhatsAppContact($contact);
            if ($secondaryDesk !== null) {
                $deskContext = [
                    'customer_360_url' => $secondaryDesk['customer_360_url'],
                    'incident_id' => $secondaryDesk['incident_id'],
                    'order_id' => $secondaryDesk['order_id'],
                    'template_context' => $this->normalizeTemplateContext([
                        'customer_name' => $secondaryDesk['customer_name'],
                        'order_id' => $secondaryDesk['order_id'],
                        'device_model' => null,
                    ]),
                ];
            }
        }

        if (! filled($contactName) && filled($deskContext['template_context']['customer_name'] ?? null)) {
            $contactName = $deskContext['template_context']['customer_name'];
        }

        $customer360Url = $deskContext['customer_360_url'];
        $windowExpiresAt = $lastInboundAt !== null
            ? $lastInboundAt->copy()->addHours(24)->toIso8601String()
            : null;
        $findOrderUrl = null;
        if ($customer360Url === null && filled($customerPhone)) {
            $findOrderUrl = route('dashboard', ['q' => trim((string) $customerPhone)]);
        }

        $linkedPhone = $this->linkedPhoneInboxPresenter->present($waId, $contact);

        return [
            'messages' => $rows
                ->filter(fn (WhatsAppCloudMessage $message): bool => $this->messageHasVisibleContent($message))
                ->map(fn (WhatsAppCloudMessage $m): array => $this->serializeMessage($m))
                ->values()
                ->all(),
            'cross_channel_markers' => $this->crossChannelMarkers(
                $deskContext['incident_id'],
                $customerPhone,
            ),
            'internal_note_markers' => $this->threadInternalNoteMarkers($waId),
            'customer_360_url' => $customer360Url,
            'within_24h_window' => $withinWindow,
            'contact_name' => $contactName,
            'customer_phone' => $customerPhone,
            'is_spam' => $isSpam,
            'find_order_url' => $findOrderUrl,
            'incident_id' => $deskContext['incident_id'],
            'order_id' => $deskContext['order_id'],
            'window_expires_at' => $windowExpiresAt,
            'template_context' => $deskContext['template_context'],
            'case_owner_name' => $caseOwner['case_owner_name'] ?? null,
            'case_owner_user_id' => $caseOwner['case_owner_user_id'] ?? null,
            'is_archived_from_needs_reply' => $contact?->needs_reply_dismissed_at !== null,
            'secondary_link' => [
                'is_secondary' => filled($contact?->linked_order_id),
                'linked_order_id' => $contact?->linked_order_id,
                'show_link_action' => ! $hasPrimaryDeskMatch && ! filled($contact?->linked_order_id),
            ],
            'linked_phone_switcher' => $linkedPhone['switcher'],
            'cross_phone_template_notes' => $linkedPhone['notes'],
        ];
    }

    /**
     * @return array{
     *     customer_360_url: ?string,
     *     incident_id: ?int,
     *     order_id: ?string,
     *     template_context: array{customer_name: ?string, order_id: ?string, device_model: ?string},
     * }
     */
    public function resolveDeskContextForPhone(?string $customerPhone): array
    {
        $emptyContext = [
            'customer_name' => null,
            'order_id' => null,
            'device_model' => null,
        ];

        $phone = $customerPhone !== null ? trim($customerPhone) : '';
        if ($phone === '') {
            return [
                'customer_360_url' => null,
                'incident_id' => null,
                'order_id' => null,
                'template_context' => $this->normalizeTemplateContext($emptyContext),
            ];
        }

        $normalized = $this->phoneNormalizer->customerPhoneFromWaId($phone);

        $incident = Incident::query()
            ->whereHas('order', static function (Builder $query) use ($normalized, $phone): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
            })
            ->with(['order:id,customer_phone,customer_name,order_id,device_model'])
            ->latest('id')
            ->first();

        if ($incident?->order !== null) {
            $order = $incident->order;

            return [
                'customer_360_url' => route('dashboard.service-cases.customer-360', $incident),
                'incident_id' => $incident->id,
                'order_id' => $order->order_id,
                'template_context' => $this->normalizeTemplateContext([
                    'customer_name' => $order->customer_name,
                    'order_id' => $order->order_id ?: $incident->reference_no,
                    'device_model' => $order->device_model,
                ]),
            ];
        }

        $order = Order::query()
            ->where(static function (Builder $query) use ($normalized, $phone): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
            })
            ->latest('id')
            ->first(['id', 'customer_phone', 'customer_name', 'order_id', 'device_model']);

        if ($order !== null) {
            return [
                'customer_360_url' => route('dashboard.orders.customer-360', $order),
                'incident_id' => null,
                'order_id' => $order->order_id,
                'template_context' => $this->normalizeTemplateContext([
                    'customer_name' => $order->customer_name,
                    'order_id' => $order->order_id,
                    'device_model' => $order->device_model,
                ]),
            ];
        }

        return [
            'customer_360_url' => null,
            'incident_id' => null,
            'order_id' => null,
            'template_context' => $this->normalizeTemplateContext($emptyContext),
        ];
    }

    /**
     * @param  array<string, mixed>  $context
     * @return array{customer_name: string, order_id: string, device_model: string}
     */
    public function normalizeTemplateContext(array $context): array
    {
        return [
            'customer_name' => $this->normalizeTemplateContextValue($context['customer_name'] ?? null),
            'order_id' => $this->normalizeTemplateContextValue($context['order_id'] ?? null),
            'device_model' => $this->normalizeTemplateContextValue($context['device_model'] ?? null),
        ];
    }

    public function normalizeTemplateContextValue(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (! is_scalar($value)) {
            return '';
        }

        $string = trim((string) $value);
        if ($string === '' || strcasecmp($string, 'null') === 0 || strcasecmp($string, 'undefined') === 0) {
            return '';
        }

        return $string;
    }

    /**
     * @return list<array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>}>
     */
    public function approvedTemplates(): array
    {
        $wabaId = (string) config('whatsapp_cloud.waba_id');
        $token = (string) config('whatsapp_cloud.access_token');

        if ($wabaId === '' || $token === '') {
            return $this->sortTemplates($this->catalogTemplates());
        }

        $cacheKey = 'wa_cloud_approved_templates_'.$wabaId;

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        try {
            $metaRows = $this->whatsAppCloudClient->listApprovedTemplates();
            $mapped = $this->sortTemplates($this->mapMetaTemplates($metaRows));
            Cache::put($cacheKey, $mapped, 900);

            return $mapped;
        } catch (Throwable $e) {
            Log::warning('whatsapp_cloud.approved_templates_fetch_failed', [
                'waba_id' => $wabaId,
                'error' => $e->getMessage(),
            ]);

            return $this->sortTemplates($this->catalogTemplates());
        }
    }

    public function lastInboundAt(string $waId): ?Carbon
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        $at = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'inbound')
            ->orderByDesc('id')
            ->value('created_at');

        return $at !== null ? Carbon::parse($at) : null;
    }

    public function within24HourReplyWindow(string $waId): bool
    {
        $lastInbound = $this->lastInboundAt($waId);

        return $lastInbound !== null && $lastInbound->greaterThanOrEqualTo(now()->subHours(24));
    }

    public function resolveCustomer360Url(?string $customerPhone): ?string
    {
        return $this->resolveDeskContextForPhone($customerPhone)['customer_360_url'];
    }

    public function resolveActiveOperationalIncidentForWa(string $waId, ?string $customerPhone): ?Incident
    {
        $variants = $this->phoneVariantsForWa($waId, $customerPhone);
        if ($variants === []) {
            return null;
        }

        $order = Order::query()
            ->whereIn('customer_phone', $variants)
            ->whereHas('incidents', static function (Builder $query): void {
                $query->whereIn('status', IncidentStatus::operationallyActive());
            })
            ->orderByDesc('id')
            ->first();

        if ($order === null || $order->isInquiryOrder()) {
            return null;
        }

        return Incident::query()
            ->where('order_id', $order->id)
            ->whereIn('status', IncidentStatus::operationallyActive())
            ->orderByDesc('incidents.id')
            ->first();
    }

    /**
     * @return list<string>
     */
    private function phoneVariantsForWa(string $waId, ?string $customerPhone): array
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        return array_values(array_unique(array_filter([
            trim((string) $customerPhone),
            $this->phoneNormalizer->customerPhoneFromWaId($waId),
            $waId,
        ], static fn (string $value): bool => $value !== '')));
    }

    /**
     * @return null|array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>}
     */
    public function configuredTemplate(?string $templateName): ?array
    {
        if ($templateName === null || $templateName === '') {
            return null;
        }

        foreach ($this->approvedTemplates() as $template) {
            if (($template['name'] ?? '') === $templateName) {
                return $template;
            }
        }

        return null;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function catalogTemplatesByName(): array
    {
        $map = [];
        foreach (config('whatsapp_cloud.templates', []) as $template) {
            if (! is_array($template)) {
                continue;
            }
            $name = (string) ($template['name'] ?? '');
            if ($name !== '') {
                $map[$name] = $template;
            }
        }

        return $map;
    }

    /**
     * @return list<array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>}>
     */
    private function catalogTemplates(): array
    {
        $templates = [];
        foreach (config('whatsapp_cloud.templates', []) as $template) {
            if (! is_array($template) || ! filled($template['name'] ?? null)) {
                continue;
            }
            $templates[] = [
                'name' => (string) $template['name'],
                'label' => (string) ($template['label'] ?? $template['name']),
                'category' => (string) ($template['category'] ?? 'Support'),
                'language' => (string) ($template['language'] ?? 'en'),
                'preview' => (string) ($template['preview'] ?? ''),
                'variables' => array_values(array_map(
                    'strval',
                    is_array($template['variables'] ?? null) ? $template['variables'] : [],
                )),
                '_sort_category' => 'UTILITY',
            ];
        }

        return $templates;
    }

    /**
     * @param  list<array<string, mixed>>  $metaRows
     * @return list<array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>, _sort_category?: string}>
     */
    private function mapMetaTemplates(array $metaRows): array
    {
        $catalogByName = $this->catalogTemplatesByName();
        $templates = [];

        foreach ($metaRows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $name = (string) ($row['name'] ?? '');
            if ($name === '') {
                continue;
            }

            $configTpl = $catalogByName[$name] ?? null;
            $metaCategory = strtoupper((string) ($row['category'] ?? ''));
            $body = $this->extractTemplateBodyText(is_array($row['components'] ?? null) ? $row['components'] : []);
            $variables = $configTpl !== null && is_array($configTpl['variables'] ?? null)
                ? array_values(array_map('strval', $configTpl['variables']))
                : $this->inferVariablesFromBody($body);

            $templates[] = [
                'name' => $name,
                'label' => (string) ($configTpl['label'] ?? Str::headline(str_replace('_', ' ', $name))),
                'category' => (string) ($configTpl['category'] ?? $this->displayCategoryForMeta($metaCategory, $name)),
                'language' => (string) ($row['language'] ?? ($configTpl['language'] ?? 'en')),
                'preview' => $body !== '' ? $body : (string) ($configTpl['preview'] ?? ''),
                'variables' => $variables,
                '_sort_category' => $metaCategory,
            ];
        }

        return $templates;
    }

    /**
     * @param  list<array<string, mixed>>  $components
     */
    private function extractTemplateBodyText(array $components): string
    {
        foreach ($components as $component) {
            if (! is_array($component)) {
                continue;
            }
            if (strtoupper((string) ($component['type'] ?? '')) === 'BODY') {
                return (string) ($component['text'] ?? '');
            }
        }

        return '';
    }

    /**
     * @return list<string>
     */
    private function inferVariablesFromBody(string $body): array
    {
        if ($body === '' || preg_match_all('/\{\{(\d+)\}\}/', $body, $matches) < 1) {
            return [];
        }

        $indices = array_map(static fn (string $digits): int => (int) $digits, $matches[1]);
        $max = max($indices);
        $variables = [];
        for ($i = 1; $i <= $max; $i++) {
            $variables[] = 'variable_'.$i;
        }

        return $variables;
    }

    private function displayCategoryForMeta(string $metaCategory, string $name): string
    {
        if ($name === 'hello_world') {
            return 'Test';
        }

        return match ($metaCategory) {
            'MARKETING' => 'Follow-up',
            'AUTHENTICATION' => 'Support',
            default => 'Support',
        };
    }

    /**
     * @param  list<array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>, _sort_category?: string}>  $templates
     * @return list<array{name: string, label: string, category: string, language: string, preview: string, variables: list<string>}>
     */
    private function sortTemplates(array $templates): array
    {
        usort($templates, function (array $a, array $b): int {
            $catA = strtoupper((string) ($a['_sort_category'] ?? ''));
            $catB = strtoupper((string) ($b['_sort_category'] ?? ''));
            $utilityA = $catA === 'UTILITY' ? 0 : 1;
            $utilityB = $catB === 'UTILITY' ? 0 : 1;
            if ($utilityA !== $utilityB) {
                return $utilityA <=> $utilityB;
            }

            $priA = array_search($a['name'], self::PRIORITY_TEMPLATE_NAMES, true);
            $priB = array_search($b['name'], self::PRIORITY_TEMPLATE_NAMES, true);
            $priA = $priA === false ? PHP_INT_MAX : $priA;
            $priB = $priB === false ? PHP_INT_MAX : $priB;
            if ($priA !== $priB) {
                return $priA <=> $priB;
            }

            return strcmp($a['name'], $b['name']);
        });

        return array_map(static function (array $template): array {
            unset($template['_sort_category']);

            return $template;
        }, $templates);
    }

    /**
     * @return array<string, mixed>
     */
    public function serializeMessage(WhatsAppCloudMessage $message): array
    {
        $display = $this->displayBodyForStoredText(
            (string) ($message->body ?? ''),
            (string) ($message->message_type ?? ''),
        );

        return [
            'id' => $message->id,
            'direction' => $message->direction,
            'message_type' => $message->message_type,
            'has_visible_content' => $this->messageHasVisibleContent($message),
            'body' => $display['text'],
            'body_is_template' => $display['is_template'],
            'media_mime' => $message->media_mime,
            'media_filename' => $message->media_filename,
            'media_size_bytes' => $message->media_size_bytes,
            'media_status' => $message->media_status,
            'delivery_status' => $message->delivery_status,
            'error_message' => $message->error_message,
            'created_at' => $message->created_at?->toIso8601String(),
            'media_url' => $message->media_status === 'synced' && filled($message->media_r2_key)
                ? route('whatsapp-cloud.media', $message)
                : null,
            'sender_name' => $message->is_auto_reply
                ? 'Ira'
                : ($message->relationLoaded('sender') ? $message->sender?->name : null),
            'sender_initials' => $message->is_auto_reply
                ? 'I'
                : ($message->relationLoaded('sender') && $message->sender !== null
                    ? $message->sender->initials()
                    : null),
            'is_auto_reply' => (bool) $message->is_auto_reply,
            'is_non_actionable_inbound' => $message->isNonActionableInbound(),
            'unsupported_notice' => $message->unsupportedInboundNotice(),
            'system_notice' => $this->nonActionableInboundNotice($message),
            'media_auto_read' => $this->serializeMediaAutoReadForAgent($message),
        ];
    }

    /**
     * @return null|array{
     *     summary: string,
     *     attachment_type: ?string,
     *     order_codes: list<string>,
     *     serial_numbers: list<string>,
     *     device_model: ?string,
     *     is_l0_device: bool,
     *     resolved_order_code: ?string,
     * }
     */
    private function serializeMediaAutoReadForAgent(WhatsAppCloudMessage $message): ?array
    {
        if ($message->direction !== 'inbound') {
            return null;
        }

        $autoRead = data_get($message->raw_payload, WhatsAppMediaAutoReadService::PAYLOAD_KEY);
        if (! is_array($autoRead)) {
            return null;
        }

        $summary = trim((string) ($autoRead['summary'] ?? ''));
        $orderCodes = $this->sanitizeMediaAutoReadStringList($autoRead['order_codes'] ?? null);
        $serialNumbers = $this->sanitizeMediaAutoReadStringList($autoRead['serial_numbers'] ?? null);
        $resolved = trim((string) ($autoRead['resolved_order_code'] ?? ''));
        $resolved = $resolved !== '' ? strtoupper($resolved) : null;

        $deviceModel = trim((string) ($autoRead['device_model'] ?? ''));
        $deviceModel = $deviceModel !== '' ? Str::limit($deviceModel, 60) : null;
        $isL0Device = (bool) ($autoRead['is_l0_device'] ?? false);

        if ($summary === '' && $orderCodes === [] && $serialNumbers === [] && $resolved === null && $deviceModel === null) {
            return null;
        }

        $attachmentType = trim((string) ($autoRead['attachment_type'] ?? ''));
        $attachmentType = $attachmentType !== ''
            ? app(WhatsAppMediaOrderExtractor::class)->normalizeAttachmentType($attachmentType)
            : null;

        return [
            'summary' => $summary,
            'attachment_type' => $attachmentType,
            'order_codes' => $orderCodes,
            'serial_numbers' => $serialNumbers,
            'device_model' => $deviceModel,
            'is_l0_device' => $isL0Device,
            'resolved_order_code' => $resolved,
        ];
    }

    /**
     * @return list<string>
     */
    private function sanitizeMediaAutoReadStringList(mixed $values): array
    {
        if (! is_array($values)) {
            return [];
        }

        $list = [];
        foreach ($values as $value) {
            if (! is_string($value) && ! is_int($value)) {
                continue;
            }
            $token = strtoupper(trim((string) $value));
            if ($token !== '') {
                $list[$token] = $token;
            }
        }

        return array_values($list);
    }

    /**
     * @param  Collection<string, string>  $lastActionableInboundByWaId
     * @param  Collection<string, string>  $lastHumanOutboundByWaId
     * @param  Collection<string, string>  $lastSelfServeIraOutboundByWaId
     * @param  Collection<string, string>  $linkedPrimaryCompletionByWaId
     * @param  Collection<string, string>  $dismissedAtByWaId
     */
    private function messageNeedsReplyForBatch(
        WhatsAppCloudMessage $message,
        Collection $lastActionableInboundByWaId,
        Collection $lastHumanOutboundByWaId,
        Collection $lastSelfServeIraOutboundByWaId,
        Collection $linkedPrimaryCompletionByWaId,
        Collection $dismissedAtByWaId,
    ): bool {
        $lastActionableRaw = $lastActionableInboundByWaId->get($message->wa_id);
        $lastActionableInboundAt = $lastActionableRaw !== null ? Carbon::parse($lastActionableRaw) : null;
        $lastHumanOutboundRaw = $lastHumanOutboundByWaId->get($message->wa_id);
        $lastHumanOutboundAt = $lastHumanOutboundRaw !== null ? Carbon::parse($lastHumanOutboundRaw) : null;
        $lastSelfServeRaw = $lastSelfServeIraOutboundByWaId->get($message->wa_id);
        $lastSelfServeIraOutboundAt = $lastSelfServeRaw !== null ? Carbon::parse($lastSelfServeRaw) : null;
        $linkedPrimaryRaw = $linkedPrimaryCompletionByWaId->get($message->wa_id);
        $linkedPrimaryCompletionAt = $linkedPrimaryRaw !== null ? Carbon::parse($linkedPrimaryRaw) : null;
        $dismissedRaw = $dismissedAtByWaId->get($message->wa_id);
        $dismissedAt = $dismissedRaw !== null ? Carbon::parse($dismissedRaw) : null;

        return $this->threadNeedsReply(
            $message,
            $lastActionableInboundAt,
            $lastHumanOutboundAt,
            $dismissedAt,
            $lastSelfServeIraOutboundAt,
            $linkedPrimaryCompletionAt,
        );
    }

    private function threadNeedsReply(
        WhatsAppCloudMessage $latestMessage,
        ?Carbon $lastActionableInboundAt = null,
        ?Carbon $lastHumanOutboundAt = null,
        ?Carbon $dismissedAt = null,
        ?Carbon $lastSelfServeIraOutboundAt = null,
        ?Carbon $linkedPrimaryCompletionAt = null,
    ): bool {
        if ($lastActionableInboundAt === null) {
            return $latestMessage->direction === 'outbound' && (bool) $latestMessage->is_auto_reply;
        }

        if ($dismissedAt !== null && ! $lastActionableInboundAt->greaterThan($dismissedAt)) {
            return false;
        }

        $lastResolutionAt = $this->latestResolutionOutboundAt(
            $lastHumanOutboundAt,
            $lastSelfServeIraOutboundAt,
            $linkedPrimaryCompletionAt,
        );

        if ($lastResolutionAt === null || $lastActionableInboundAt->greaterThan($lastResolutionAt)) {
            if (config('whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply', false)) {
                if ($lastHumanOutboundAt === null || $lastActionableInboundAt->greaterThan($lastHumanOutboundAt)) {
                    return true;
                }
            } else {
                return true;
            }
        } elseif (! config('whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply', false)) {
            return false;
        }

        return $latestMessage->direction === 'outbound' && (bool) $latestMessage->is_auto_reply;
    }

    private function latestResolutionOutboundAt(
        ?Carbon $lastHumanOutboundAt,
        ?Carbon $lastSelfServeIraOutboundAt,
        ?Carbon $linkedPrimaryCompletionAt,
    ): ?Carbon {
        $candidates = array_values(array_filter([
            $lastHumanOutboundAt,
            config('whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply', false) ? null : $lastSelfServeIraOutboundAt,
            $linkedPrimaryCompletionAt,
        ]));

        if ($candidates === []) {
            return null;
        }

        return collect($candidates)->sortByDesc(fn (Carbon $at): int => $at->getTimestamp())->first();
    }

    /**
     * @param  list<string>  $waIds
     * @return Collection<string, string>
     */
    private function lastSelfServeIraOutboundAtByWaId(array $waIds): Collection
    {
        if ($waIds === []) {
            return collect();
        }

        if (config('whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply', false)) {
            return collect();
        }

        $query = WhatsAppCloudMessage::query()->whereIn('wa_id', $waIds);
        $this->applyInboxNotBefore($query);

        return $query
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('raw_payload->'.WhatsAppCloudQaAutoReplyService::QA_AUTO_REPLY_PAYLOAD_KEY.'->clears_needs_reply', true)
            ->selectRaw('wa_id, MAX(created_at) as last_self_serve_ira_at')
            ->groupBy('wa_id')
            ->pluck('last_self_serve_ira_at', 'wa_id');
    }

    /**
     * @param  list<string>  $waIds
     * @return Collection<string, string>
     */
    private function linkedPrimaryCompletionResolvedAtByWaId(
        array $waIds,
        Collection $lastActionableInboundByWaId,
    ): Collection {
        if ($waIds === []) {
            return collect();
        }

        $contacts = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->get()
            ->keyBy('wa_id');

        $pairs = [];
        foreach ($waIds as $waId) {
            $inboundRaw = $lastActionableInboundByWaId->get($waId);
            if ($inboundRaw === null) {
                continue;
            }

            $primaryWaId = $this->primaryWaIdForSecondaryThread($waId, $contacts->get($waId));
            if ($primaryWaId === null) {
                continue;
            }

            $pairs[$waId] = [
                'primary_wa_id' => $primaryWaId,
                'since' => Carbon::parse($inboundRaw),
            ];
        }

        if ($pairs === []) {
            return collect();
        }

        $primaryWaIds = collect($pairs)->pluck('primary_wa_id')->unique()->values()->all();
        $earliestSince = collect($pairs)->min(fn (array $pair): int => $pair['since']->getTimestamp());

        $query = WhatsAppCloudMessage::query()
            ->whereIn('wa_id', $primaryWaIds)
            ->where('direction', 'outbound')
            ->where('created_at', '>=', Carbon::createFromTimestamp($earliestSince));
        $this->applyInboxNotBefore($query);

        $primaryOutbounds = $query
            ->orderBy('id')
            ->get(['wa_id', 'message_type', 'body', 'created_at', 'delivery_status']);

        $resolved = collect();
        foreach ($pairs as $secondaryWaId => $pair) {
            $since = $pair['since'];
            $completion = $primaryOutbounds
                ->first(function (WhatsAppCloudMessage $message) use ($pair, $since): bool {
                    if ($message->wa_id !== $pair['primary_wa_id'] || $message->created_at === null) {
                        return false;
                    }
                    if (! $message->created_at->greaterThan($since)) {
                        return false;
                    }

                    return $this->isLinkedPrimaryCompletionOutbound($message);
                });

            if ($completion?->created_at !== null) {
                $resolved[$secondaryWaId] = $completion->created_at->toIso8601String();
            }
        }

        return $resolved;
    }

    private function primaryWaIdForSecondaryThread(string $waId, ?WhatsAppCloudContact $contact): ?string
    {
        if ($contact === null) {
            return null;
        }

        $linkedPrimaryPhone = trim((string) ($contact->linked_customer_phone ?? ''));
        $linkedOrderCode = trim((string) ($contact->linked_order_id ?? ''));
        if ($linkedPrimaryPhone === '' && $linkedOrderCode !== '') {
            $order = Order::query()->where('order_id', $linkedOrderCode)->first();
            $linkedPrimaryPhone = trim((string) ($order->customer_phone ?? ''));
        }

        if ($linkedPrimaryPhone === '') {
            return null;
        }

        $currentLast10 = $this->lastTenDigits($waId);
        $primaryLast10 = $this->lastTenDigits($linkedPrimaryPhone);
        if ($currentLast10 === '' || $primaryLast10 === '' || $currentLast10 === $primaryLast10) {
            return null;
        }

        $primaryWaId = $this->phoneNormalizer->normalizeWaId($linkedPrimaryPhone);
        if (strlen($primaryWaId) === 10) {
            $primaryWaId = '91'.$primaryWaId;
        }

        return $primaryWaId !== '' && $primaryWaId !== $waId ? $primaryWaId : null;
    }

    private function isLinkedPrimaryCompletionOutbound(WhatsAppCloudMessage $message): bool
    {
        if ((string) $message->message_type === 'template') {
            return true;
        }

        $haystack = strtolower((string) ($message->body ?? ''));
        foreach (self::PRIMARY_LINKED_COMPLETION_TEMPLATE_KEYS as $key) {
            if (str_contains($haystack, $key) || str_contains($haystack, str_replace('_', ' ', $key))) {
                return true;
            }
        }

        return false;
    }

    private function lastTenDigits(string $phone): string
    {
        $digits = $this->phoneNormalizer->normalizeWaId($phone);
        if (strlen($digits) < 10) {
            return $digits;
        }

        return substr($digits, -10);
    }

    private function threadBaseQuery(string $search): Builder
    {
        $query = WhatsAppCloudMessage::query();
        $this->applyInboxNotBefore($query);

        if ($search === '') {
            return $query;
        }

        $like = '%'.$search.'%';
        $digits = $this->phoneNormalizer->normalizePhoneSearchDigits($search);
        $waDigits = $this->phoneNormalizer->normalizeWaId($search);
        $e164Digits = $digits !== '' ? $this->phoneNormalizer->toE164Digits($digits) : '';

        return $query->where(function (Builder $inner) use ($like, $digits, $waDigits, $e164Digits, $search): void {
            $inner->where('wa_id', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)
                ->orWhere('contact_name', 'like', $like)
                ->orWhere('body', 'like', $like);

            if ($digits !== '' && $digits !== $search) {
                $digitLike = '%'.$digits.'%';
                $inner->orWhere('wa_id', 'like', $digitLike)
                    ->orWhere('customer_phone', 'like', $digitLike);
            }

            if ($e164Digits !== '' && $e164Digits !== $digits && $e164Digits !== $waDigits) {
                $inner->orWhere('wa_id', 'like', '%'.$e164Digits.'%');
            }

            if ($waDigits !== '' && $waDigits !== $digits) {
                $inner->orWhere('wa_id', 'like', '%'.$waDigits.'%')
                    ->orWhere('customer_phone', 'like', '%'.$waDigits.'%');
            }
        });
    }

    /**
     * @param  list<string>  $waIds
     * @return array{
     *     messages_by_wa_id: Collection<string, WhatsAppCloudMessage>,
     *     last_at_by_wa_id: Collection<string, string>,
     * }
     */
    private function actionableInboundDataForWaIds(array $waIds): array
    {
        if ($waIds === []) {
            return [
                'messages_by_wa_id' => collect(),
                'last_at_by_wa_id' => collect(),
            ];
        }

        $memoKey = $this->waIdsMemoKey($waIds);
        if ($this->actionableInboundMemo !== null && $this->actionableInboundMemo['key'] === $memoKey) {
            return [
                'messages_by_wa_id' => $this->actionableInboundMemo['messages_by_wa_id'],
                'last_at_by_wa_id' => $this->actionableInboundMemo['last_at_by_wa_id'],
            ];
        }

        $ownedPreload = false;
        if (! $this->inboxAcknowledgmentDetector->hasWhatsAppHumanOutboundPreload()) {
            $this->inboxAcknowledgmentDetector->preloadWhatsAppHumanOutboundsForWaIds($waIds);
            $ownedPreload = true;
        }

        try {
            $query = WhatsAppCloudMessage::query()->whereIn('wa_id', $waIds);
            $this->applyInboxNotBefore($query);

            $picked = [];
            foreach ($query->where('direction', 'inbound')->orderByDesc('id')->cursor() as $message) {
                if (isset($picked[$message->wa_id])) {
                    continue;
                }

                if ($this->whatsAppInboundNeedsReplyNoiseFilter->isNeedsReplyActionable($message)) {
                    $picked[$message->wa_id] = $message;
                }
            }

            $messagesByWaId = collect($picked);
            $lastAtByWaId = $messagesByWaId->mapWithKeys(
                fn (WhatsAppCloudMessage $message): array => [(string) $message->wa_id => (string) $message->created_at],
            );

            $this->actionableInboundMemo = [
                'key' => $memoKey,
                'messages_by_wa_id' => $messagesByWaId,
                'last_at_by_wa_id' => $lastAtByWaId,
            ];

            return [
                'messages_by_wa_id' => $messagesByWaId,
                'last_at_by_wa_id' => $lastAtByWaId,
            ];
        } finally {
            if ($ownedPreload) {
                $this->inboxAcknowledgmentDetector->clearWhatsAppHumanOutboundPreload();
            }
        }
    }

    /**
     * @param  list<string>  $waIds
     */
    private function waIdsMemoKey(array $waIds): string
    {
        $sorted = $waIds;
        sort($sorted);

        return hash('xxh3', implode("\0", $sorted));
    }

    /**
     * @param  list<string>  $waIds
     * @return Collection<string, WhatsAppCloudMessage>
     */
    private function latestActionableInboundMessagesByWaId(array $waIds): Collection
    {
        return $this->actionableInboundDataForWaIds($waIds)['messages_by_wa_id'];
    }

    /**
     * Latest inbound or outbound message that should drive thread-list preview and time.
     *
     * @param  list<string>  $waIds
     * @return Collection<string, WhatsAppCloudMessage>
     */
    private function latestThreadDisplayMessagesByWaId(array $waIds): Collection
    {
        if ($waIds === []) {
            return collect();
        }

        $latestDisplayIdSub = WhatsAppCloudMessage::query()
            ->whereIn('wa_id', $waIds);
        $this->applyInboxNotBefore($latestDisplayIdSub);

        $latestDisplayIdSub = $latestDisplayIdSub
            ->where(function (Builder $inner): void {
                $inner->where('direction', '!=', 'inbound')
                    ->orWhereNull('message_type')
                    ->orWhereNotIn('message_type', WhatsAppCloudMessage::NON_ACTIONABLE_INBOUND_TYPES);
            })
            ->selectRaw('wa_id, MAX(id) as latest_display_id')
            ->groupBy('wa_id');

        return WhatsAppCloudMessage::query()
            ->joinSub($latestDisplayIdSub, 'display_threads', function ($join): void {
                $join->on('whatsapp_cloud_messages.id', '=', 'display_threads.latest_display_id');
            })
            ->get([
                'whatsapp_cloud_messages.id',
                'whatsapp_cloud_messages.wa_id',
                'whatsapp_cloud_messages.direction',
                'whatsapp_cloud_messages.is_auto_reply',
                'whatsapp_cloud_messages.message_type',
                'whatsapp_cloud_messages.body',
                'whatsapp_cloud_messages.media_mime',
                'whatsapp_cloud_messages.created_at',
            ])
            ->keyBy('wa_id');
    }

    /**
     * @param  list<string>  $waIds
     * @return Collection<string, string>
     */
    private function lastActionableInboundAtByWaId(array $waIds): Collection
    {
        return $this->actionableInboundDataForWaIds($waIds)['last_at_by_wa_id'];
    }

    /**
     * @param  list<string>  $waIds
     * @return Collection<string, string>
     */
    private function lastHumanOutboundAtByWaId(array $waIds): Collection
    {
        if ($waIds === []) {
            return collect();
        }

        $query = WhatsAppCloudMessage::query()->whereIn('wa_id', $waIds);
        $this->applyInboxNotBefore($query);

        return $query
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->selectRaw('wa_id, MAX(created_at) as last_human_outbound_at')
            ->groupBy('wa_id')
            ->pluck('last_human_outbound_at', 'wa_id');
    }

    private function nonActionableInboundNotice(WhatsAppCloudMessage $message): ?string
    {
        if (! $message->isNonActionableInbound()) {
            return null;
        }

        return match ((string) $message->message_type) {
            'unsupported' => $message->unsupportedInboundNotice() ?? 'Unsupported WhatsApp message',
            'reaction' => 'Reaction',
            'system' => 'System message',
            'request_welcome' => 'Welcome request',
            'sticker' => 'Sticker',
            default => null,
        };
    }

    private function threadListPreview(WhatsAppCloudMessage $latestMessage, ?WhatsAppCloudMessage $latestInbound): string
    {
        if ($latestMessage->direction === 'outbound'
            && (bool) $latestMessage->is_auto_reply
            && $latestInbound !== null) {
            return $this->messagePreview($latestInbound);
        }

        return $this->messagePreview($latestMessage);
    }

    public function messageHasVisibleContent(WhatsAppCloudMessage $message): bool
    {
        if ($message->isNonActionableInbound()) {
            return true;
        }

        if ($message->direction !== 'inbound') {
            return true;
        }

        if (filled($message->body)) {
            return true;
        }

        if (filled($message->media_id) || filled($message->media_mime)) {
            return true;
        }

        return match ($message->message_type) {
            'image', 'video', 'audio', 'document', 'sticker', 'template', 'button', 'interactive' => true,
            default => false,
        };
    }

    public function inboundEligibleForOfflineAutoReply(WhatsAppCloudMessage $message): bool
    {
        if ($message->direction !== 'inbound') {
            return false;
        }

        if ($message->isNonActionableInbound()) {
            return false;
        }

        if (! $this->messageHasVisibleContent($message)) {
            return false;
        }

        $body = trim((string) ($message->body ?? ''));
        if ($body !== '' && str_starts_with($body, '_*Please note, this is an automated chat')) {
            return false;
        }

        return true;
    }

    private function messagePreview(WhatsAppCloudMessage $message): string
    {
        if ($message->message_type === 'text' && filled($message->body)) {
            return (string) $message->body;
        }

        if ($this->isImageMime($message)) {
            return '[Photo]';
        }

        $previewBody = match ($message->message_type) {
            'template' => $this->displayBodyForStoredText(
                (string) ($message->body ?? ''),
                'template',
            )['text'],
            default => null,
        };

        return match ($message->message_type) {
            'image' => '[Photo]',
            'video' => '[Video]',
            'audio' => '[Audio]',
            'document' => '[Document]',
            'unsupported' => 'Unsupported message',
            'reaction' => 'Reaction',
            'system' => 'System message',
            'request_welcome' => 'Welcome request',
            default => filled($previewBody)
                ? $previewBody
                : (filled($message->body) ? (string) $message->body : '[Message]'),
        };
    }

    /**
     * @return array{total: int, customers: int, unknown: int}
     */
    public function needsReplyCounts(): array
    {
        if (! config('whatsapp_cloud.enabled')) {
            return ['total' => 0, 'customers' => 0, 'unknown' => 0];
        }

        try {
            return Cache::remember(
                $this->needsReplyCacheKey(),
                self::NEEDS_REPLY_CACHE_SECONDS,
                fn (): array => $this->computeNeedsReplyCounts(),
            );
        } catch (Throwable) {
            return $this->computeNeedsReplyCounts();
        }
    }

    public function forgetNeedsReplyCountsCache(): void
    {
        Cache::forget($this->needsReplyCacheKey());
    }

    private function needsReplyCacheKey(): string
    {
        $cutoff = (string) (config('whatsapp_cloud.inbox_not_before') ?? '');

        return self::NEEDS_REPLY_CACHE_KEY.':'.md5($cutoff);
    }

    public function sidebarShowsNeedsReplyDot(): bool
    {
        return (int) ($this->needsReplyCounts()['total'] ?? 0) > 0;
    }

    /**
     * @return array{
     *     title: string,
     *     needs_attention: int,
     *     url: string,
     *     severity: string,
     *     hover: array{needs_reply: list<array{label: string, count: int}>}
     * }|null
     */
    public function dashboardWidget(): ?array
    {
        if (! config('whatsapp_cloud.enabled')) {
            return null;
        }

        $counts = $this->needsReplyCounts();
        $total = (int) ($counts['total'] ?? 0);

        return app(\App\Services\Watchdog\ReplyPendencyWatchdogService::class)->attachWhatsAppDashboardDelay([
            'title' => 'WhatsApp',
            'needs_attention' => $total,
            'url' => route('whatsapp-cloud.inbox', ['needs_reply' => 1]),
            'severity' => $total > 0 ? 'amber' : 'blue',
            'hover' => [
                'needs_reply' => [
                    ['label' => 'Customers', 'count' => (int) ($counts['customers'] ?? 0)],
                    ['label' => 'Others', 'count' => (int) ($counts['unknown'] ?? 0)],
                ],
            ],
        ]);
    }

    /**
     * @param  list<string>  $bodyParameters
     */
    public function formatTemplateBodyForStorage(string $templateName, array $bodyParameters): string
    {
        $templateName = trim($templateName);
        $bodyParameters = array_values(array_map(
            static fn (mixed $value): string => trim((string) $value),
            $bodyParameters,
        ));

        $template = $this->configuredTemplate($templateName);
        $bodyTemplate = trim((string) ($template['preview'] ?? ''));
        if ($bodyTemplate !== '' && preg_match('/\{\{\d+\}\}/', $bodyTemplate) === 1) {
            return $this->substituteTemplateVariables($bodyTemplate, $bodyParameters);
        }

        $label = trim((string) ($template['label'] ?? ''));
        if ($label === '') {
            $label = Str::headline(str_replace('_', ' ', $templateName));
        }

        $paramSummary = implode(', ', array_values(array_filter($bodyParameters, static fn (string $v): bool => $v !== '')));
        if ($paramSummary === '') {
            return 'Sent template: '.$label;
        }

        return sprintf('Sent template: %s (%s)', $label, $paramSummary);
    }

    /**
     * @return array{text: string, is_template: bool}
     */
    public function displayBodyForStoredText(string $storedBody, string $messageType = ''): array
    {
        $storedBody = trim($storedBody);
        if ($storedBody === '') {
            return ['text' => '', 'is_template' => false];
        }

        $legacy = $this->parseLegacyTemplateStoredBody($storedBody);
        if ($legacy !== null) {
            $resolved = $this->resolveLegacyTemplateDisplayText($legacy['name'], $legacy['body_parameters']);

            return ['text' => $resolved, 'is_template' => true];
        }

        if ($messageType === 'template') {
            return ['text' => $storedBody, 'is_template' => true];
        }

        return ['text' => $storedBody, 'is_template' => false];
    }

    /**
     * @param  list<string>  $bodyParameters
     */
    public function substituteTemplateVariables(string $bodyTemplate, array $bodyParameters): string
    {
        $result = $bodyTemplate;
        foreach ($bodyParameters as $index => $value) {
            $placeholder = '{{'.($index + 1).'}}';
            $result = str_replace($placeholder, $value, $result);
        }

        return $result;
    }

    /**
     * Group as +91 XXXXX XXXXX only for a 12-digit Indian wa_id.
     * A 10-digit wa_id is already E.164 (for example Singapore 65 + 8 digits) and is shown as +<wa_id>.
     */
    public function formatDisplayPhone(?string $waId, ?string $customerPhone): string
    {
        $waDigits = preg_replace('/\D+/', '', (string) ($waId ?? ''));
        $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? ''));
        if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
            $indianLocal = substr($waDigits, 2);
            if (strlen($indianLocal) === 10) {
                return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
            }
        }
        if ($waDigits !== '') {
            return '+'.$waDigits;
        }
        if (strlen($localDigits) === 10) {
            return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
        }

        return '';
    }

    /**
     * @param  null|array{customer_name: ?string, reference: ?string}  $desk
     * @return array{title: string, subtitle: ?string}
     */
    private function threadListDisplayLines(
        string $bucket,
        string $waId,
        ?string $customerPhone,
        ?string $contactName,
        ?array $desk,
    ): array {
        $phone = $this->formatDisplayPhone($waId, $customerPhone);
        $contactName = trim((string) $contactName);

        if ($bucket === 'customers' || $bucket === 'auto') {
            $deskName = trim((string) ($desk['customer_name'] ?? ''));
            $title = $deskName !== '' ? $deskName : ($contactName !== '' ? $contactName : $phone);
            $reference = trim((string) ($desk['reference'] ?? ''));
            $subtitleParts = array_filter([$reference !== '' ? $reference : null, $phone !== '' ? $phone : null]);
            $subtitle = $subtitleParts !== [] ? implode(' · ', $subtitleParts) : null;

            return ['title' => $title !== '' ? $title : $phone, 'subtitle' => $subtitle];
        }

        $title = $contactName !== '' ? $contactName : $phone;
        $subtitle = ($contactName !== '' && $phone !== '') ? $phone : null;

        return ['title' => $title !== '' ? $title : $phone, 'subtitle' => $subtitle];
    }

    /**
     * @return array{total: int, customers: int, unknown: int}
     */
    private function computeNeedsReplyCounts(): array
    {
        $latestIdSub = $this->threadBaseQuery('')
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy('wa_id');

        /** @var Collection<int, WhatsAppCloudMessage> $latestMessages */
        $latestMessages = WhatsAppCloudMessage::query()
            ->joinSub($latestIdSub, 'latest_threads', function ($join): void {
                $join->on('whatsapp_cloud_messages.id', '=', 'latest_threads.latest_id');
            })
            ->get([
                'whatsapp_cloud_messages.id',
                'whatsapp_cloud_messages.wa_id',
                'whatsapp_cloud_messages.direction',
                'whatsapp_cloud_messages.is_auto_reply',
                'whatsapp_cloud_messages.message_type',
            ]);

        if ($latestMessages->isEmpty()) {
            return ['total' => 0, 'customers' => 0, 'unknown' => 0];
        }

        $waIds = $latestMessages->pluck('wa_id')->unique()->values()->all();
        $this->inboxAcknowledgmentDetector->preloadWhatsAppHumanOutboundsForWaIds($waIds);
        $lastActionableInboundByWaId = $this->lastActionableInboundAtByWaId($waIds);
        $lastHumanOutboundByWaId = $this->lastHumanOutboundAtByWaId($waIds);
        $lastSelfServeIraOutboundByWaId = $this->lastSelfServeIraOutboundAtByWaId($waIds);
        $linkedPrimaryCompletionByWaId = $this->linkedPrimaryCompletionResolvedAtByWaId(
            $waIds,
            $lastActionableInboundByWaId,
        );
        $dismissedAtByWaId = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->whereNotNull('needs_reply_dismissed_at')
            ->pluck('needs_reply_dismissed_at', 'wa_id');

        $classification = $this->classifyThreads($latestMessages);
        $customers = 0;
        $unknown = 0;

        foreach ($latestMessages as $message) {
            if (! $this->messageNeedsReplyForBatch(
                $message,
                $lastActionableInboundByWaId,
                $lastHumanOutboundByWaId,
                $lastSelfServeIraOutboundByWaId,
                $linkedPrimaryCompletionByWaId,
                $dismissedAtByWaId,
            )) {
                continue;
            }

            $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
            if ($bucket === 'spam' || $bucket === 'auto') {
                continue;
            }

            if ($bucket === 'customers') {
                $customers++;
            } else {
                $unknown++;
            }
        }

        return [
            'total' => $customers + $unknown,
            'customers' => $customers,
            'unknown' => $unknown,
        ];
    }

    /**
     * @return null|array{name: string, body_parameters: list<string>}
     */
    private function parseLegacyTemplateStoredBody(string $storedBody): ?array
    {
        if (preg_match('/^\[Template:\s*([^\]]+)\]\s*body:(.+)$/i', $storedBody, $matches) !== 1) {
            return null;
        }

        $name = trim($matches[1]);
        $bodyPart = preg_replace('/;\s*btn:.*$/i', '', trim($matches[2])) ?? trim($matches[2]);
        $bodyPart = preg_replace('/;\s*doc:.*$/i', '', $bodyPart) ?? $bodyPart;

        $parameters = $bodyPart === ''
            ? []
            : array_values(array_map('trim', explode('|', $bodyPart)));

        return [
            'name' => $name,
            'body_parameters' => $parameters,
        ];
    }

    /**
     * @param  list<string>  $bodyParameters
     */
    private function resolveLegacyTemplateDisplayText(string $templateName, array $bodyParameters): string
    {
        $formatted = $this->formatTemplateBodyForStorage($templateName, $bodyParameters);
        if (! str_starts_with(strtolower($formatted), 'sent template:')) {
            return $formatted;
        }

        $template = $this->configuredTemplate($templateName);
        $label = trim((string) ($template['label'] ?? ''));
        if ($label === '') {
            $label = Str::headline(str_replace('_', ' ', $templateName));
        }

        $paramSummary = implode(', ', array_values(array_filter($bodyParameters, static fn (string $v): bool => $v !== '')));
        if ($paramSummary === '') {
            return $label;
        }

        return $label.' · '.$paramSummary;
    }

    private function isImageMime(WhatsAppCloudMessage $message): bool
    {
        $mime = strtolower((string) ($message->media_mime ?? ''));

        return $mime !== '' && str_starts_with($mime, 'image/');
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
                'assigned_to_user_id' => 'WhatsApp inbox ownership can only be assigned to a support agent.',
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
     * @return array{case_owner_name: ?string, case_owner_initials: ?string, case_owner_user_id: ?int}
     */
    public function resolveCaseOwnerMetaForPhone(?string $customerPhone): array
    {
        $empty = [
            'case_owner_name' => null,
            'case_owner_initials' => null,
            'case_owner_user_id' => null,
        ];

        $phone = $customerPhone !== null ? trim($customerPhone) : '';
        if ($phone === '') {
            return $empty;
        }

        $normalized = $this->phoneNormalizer->customerPhoneFromWaId($phone);
        $incident = Incident::query()
            ->whereIn('status', IncidentStatus::operationallyActive())
            ->whereHas('order', static function (Builder $query) use ($normalized, $phone): void {
                $query->where('customer_phone', $normalized)
                    ->orWhere('customer_phone', $phone);
            })
            ->with('assignee')
            ->orderByDesc('id')
            ->first();

        if ($incident === null || ! $this->isInboxSupportOwner($incident->assignee)) {
            return $empty;
        }

        return [
            'case_owner_name' => (string) $incident->assignee->name,
            'case_owner_initials' => $incident->assignee->initials(),
            'case_owner_user_id' => (int) $incident->assignee->id,
        ];
    }

    public function normalizeOwnerFilter(?string $ownerFilter): array
    {
        $ownerFilter = trim((string) $ownerFilter);
        if ($ownerFilter === '' || $ownerFilter === 'all') {
            return ['type' => 'all'];
        }

        if ($ownerFilter === 'mine') {
            return ['type' => 'mine'];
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
     * @param  null|array{case_owner_user_id?: ?int}  $caseOwner
     * @param  array{type: string, user_id?: int}  $ownerFilter
     */
    private function threadMatchesOwnerFilter(?array $caseOwner, array $ownerFilter, ?User $viewer): bool
    {
        $ownerId = is_array($caseOwner) ? ($caseOwner['case_owner_user_id'] ?? null) : null;

        return match ($ownerFilter['type']) {
            'mine' => $viewer !== null && $ownerId !== null && (int) $ownerId === (int) $viewer->id,
            'unassigned' => $ownerId === null,
            'user' => $ownerId !== null && (int) $ownerId === (int) ($ownerFilter['user_id'] ?? 0),
            default => true,
        };
    }

    /**
     * @return array{dot_class: ?string, tooltip: ?string}
     */
    private function slaDotPresentationForNeedsReply(?Carbon $lastInboundAt, ?int $ownerUserId, bool $isClosingAck): array
    {
        if ($isClosingAck) {
            return [
                'dot_class' => 'wa-inbox-dot--closing-ack',
                'tooltip' => 'Closing acknowledgment — safe to Archive',
            ];
        }

        return $this->slaDotPresentation($lastInboundAt, $ownerUserId);
    }

    /**
     * @return array{dot_class: ?string, tooltip: ?string}
     */
    private function slaDotPresentation(?Carbon $lastInboundAt, ?int $ownerUserId): array
    {
        if ($lastInboundAt === null) {
            return ['dot_class' => null, 'tooltip' => null];
        }

        $now = now();
        [$assignee, $schedule] = $this->resolveSlaSchedule($ownerUserId);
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
    private function resolveSlaSchedule(?int $ownerUserId): array
    {
        if ($ownerUserId !== null && $ownerUserId > 0) {
            $assignee = User::query()->find($ownerUserId);
            if ($assignee !== null) {
                $schedule = $this->workCalendarService->scheduleFor($assignee);
                if ($schedule !== null) {
                    return [$assignee, $schedule];
                }
            }
        }

        return [null, $this->whatsAppInboxDefaultSchedule()];
    }

    private function whatsAppInboxDefaultSchedule(): TeamMemberWorkSchedule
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

    private function inboxNotBefore(): ?Carbon
    {
        $raw = config('whatsapp_cloud.inbox_not_before');
        if ($raw === null || $raw === '') {
            return null;
        }

        return Carbon::parse((string) $raw, config('app.timezone'));
    }

    private function applyInboxNotBefore(Builder $query, string $table = 'whatsapp_cloud_messages'): void
    {
        $cutoff = $this->inboxNotBefore();
        if ($cutoff !== null) {
            $query->where($table.'.created_at', '>=', $cutoff);
        }
    }

    /**
     * @return list<array{label: string, occurred_at: string}>
     */
    /**
     * @return list<array{body: string, author_name: string, occurred_at: string}>
     */
    private function threadInternalNoteMarkers(string $waId): array
    {
        return WhatsAppThreadNote::query()
            ->where('wa_id', $waId)
            ->with('author:id,name')
            ->orderBy('created_at')
            ->get()
            ->map(static function (WhatsAppThreadNote $note): array {
                return [
                    'body' => (string) $note->body,
                    'author_name' => trim((string) ($note->author?->name ?? 'Agent')),
                    'occurred_at' => $note->created_at?->toIso8601String() ?? now()->toIso8601String(),
                ];
            })
            ->all();
    }

    private function crossChannelMarkers(?int $incidentId, ?string $customerPhone): array
    {
        if ($incidentId === null) {
            return [];
        }

        $markers = [];

        $emails = OutgoingEmailMessage::query()
            ->where('incident_id', $incidentId)
            ->whereNotNull('sent_at')
            ->with('sentBy:id,name')
            ->orderByDesc('sent_at')
            ->limit(8)
            ->get();

        foreach ($emails as $email) {
            $sender = trim((string) ($email->sentBy?->name ?? 'Agent'));
            $at = $email->sent_at;
            if ($at === null) {
                continue;
            }
            $when = $this->formatInboxCrossChannelWhen($at);
            $plain = 'Email sent by '.$sender.' · '.$when;
            $markers[] = [
                'label' => $plain,
                'label_html' => e('Email sent by '.$sender).' · '.e($when),
                'aria_label' => $plain,
                'occurred_at' => $at->toIso8601String(),
            ];
        }

        $phone = $customerPhone !== null ? trim($customerPhone) : '';
        if ($phone !== '') {
            $calls = collect($this->bonvoiceCustomerCallService->dedupedCallsForCustomer($phone));
            foreach ($calls->take(8) as $call) {
                if (! $call instanceof BonvoiceCallEvent) {
                    continue;
                }
                $status = strtoupper((string) ($call->status ?? ''));
                if (! BonvoiceCallStatuses::isAnsweredStatus($status)) {
                    continue;
                }
                $agentName = trim((string) ($this->bonvoiceAgentResolver->resolveAgentFirstNameForCall($call) ?? 'Agent'));
                $at = $call->started_at ?? $call->updated_at;
                if ($at === null) {
                    continue;
                }
                $when = $this->formatInboxCrossChannelWhen($at);
                $durationLabel = $this->formatBonvoiceCallDurationLabel($call);
                $plain = 'Call handled by '.$agentName.' · '.$when
                    .($durationLabel !== null ? ' · '.$durationLabel : '');
                $segments = [
                    '<i class="bi bi-telephone-fill" aria-hidden="true"></i> '.e($agentName),
                    e($when),
                ];
                if ($durationLabel !== null) {
                    $segments[] = e($durationLabel);
                }
                $markers[] = [
                    'label' => $plain,
                    'label_html' => implode(' · ', $segments),
                    'aria_label' => $plain,
                    'occurred_at' => $at->toIso8601String(),
                ];
            }
        }

        usort($markers, static fn (array $a, array $b): int => strcmp($b['occurred_at'], $a['occurred_at']));

        return array_slice($markers, 0, 12);
    }

    public function dismissNeedsReplyForWa(string $waId, ?int $dismissedByUserId = null): void
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $customerPhone = $this->phoneNormalizer->customerPhoneFromWaId($waId);

        WhatsAppCloudContact::query()->updateOrCreate(
            ['wa_id' => $waId],
            [
                'customer_phone' => $customerPhone,
                'needs_reply_dismissed_at' => now(),
                'needs_reply_dismissed_by_user_id' => $dismissedByUserId,
            ],
        );

        $this->forgetNeedsReplyCountsCache();
    }

    public function restoreNeedsReplyForWa(string $waId): void
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        WhatsAppCloudContact::query()
            ->where('wa_id', $waId)
            ->update([
                'needs_reply_dismissed_at' => null,
                'needs_reply_dismissed_by_user_id' => null,
            ]);

        $this->forgetNeedsReplyCountsCache();
    }

    public function clearNeedsReplyDismissOnInbound(string $waId): void
    {
        $waId = $this->phoneNormalizer->normalizeWaId($waId);

        WhatsAppCloudContact::query()
            ->where('wa_id', $waId)
            ->whereNotNull('needs_reply_dismissed_at')
            ->update([
                'needs_reply_dismissed_at' => null,
                'needs_reply_dismissed_by_user_id' => null,
            ]);
    }

    public function assignOnInboundIfUnassigned(WhatsAppCloudMessage $message): void
    {
        if ($message->direction !== 'inbound') {
            return;
        }

        if ($this->whatsAppInboundNeedsReplyNoiseFilter->isNeedsReplyActionable($message)) {
            $this->clearNeedsReplyDismissOnInbound((string) $message->wa_id);
        }

        $waId = (string) $message->wa_id;
        $customerPhone = $message->customer_phone;

        if (! $this->isWhatsAppInboxThreadUnassigned($waId, $customerPhone)) {
            return;
        }

        $agent = $this->customerLastInteractedAgentResolver->resolve(
            $message->customer_phone,
            null,
            fn (User $user): bool => $this->isInboxSupportOwner($user),
        );

        if ($agent === null) {
            return;
        }

        $this->persistInboxOwnerForWa($waId, $customerPhone, $agent, $agent);
    }

    public function assignOnReply(User $user, string $waId): void
    {
        if (! $this->isInboxSupportOwner($user)) {
            return;
        }

        $waId = $this->phoneNormalizer->normalizeWaId($waId);
        $customerPhone = $this->phoneNormalizer->customerPhoneFromWaId($waId);

        $this->persistInboxOwnerForWa($waId, $customerPhone, $user, $user);
    }

    public function assignOnReplyIfUnassigned(User $user, string $waId): void
    {
        $this->assignOnReply($user, $waId);
    }

    public function assignOnAnsweredBonvoiceCallIfUnassigned(BonvoiceCallEvent $call): void
    {
        $status = strtoupper((string) ($call->status ?? ''));
        if (! BonvoiceCallStatuses::isAnsweredStatus($status)) {
            return;
        }

        $agent = $this->bonvoiceAgentResolver->resolveUserForCall($call);
        if ($agent === null || ! $this->isInboxSupportOwner($agent)) {
            return;
        }

        $customerPhone = trim((string) ($call->customer_phone ?? ''));
        if ($customerPhone === '') {
            return;
        }

        $waId = $this->resolveWaIdForCustomerPhone($customerPhone)
            ?? $this->phoneNormalizer->toE164Digits($customerPhone);

        if (! $this->isWhatsAppInboxThreadUnassigned($waId, $customerPhone)) {
            return;
        }

        $this->persistInboxOwnerForWa($waId, $customerPhone, $agent, $agent);
    }

    private function persistInboxOwnerForWa(
        string $waId,
        ?string $customerPhone,
        User $assignee,
        User $actor,
    ): void {
        $incident = $this->resolveActiveOperationalIncidentForWa($waId, $customerPhone);
        if ($incident === null) {
            return;
        }

        if ($this->isProtectedAdminReadyQueueIncident($incident)) {
            return;
        }

        if ($incident->assigned_to_user_id !== null
            && (int) $incident->assigned_to_user_id === (int) $assignee->id) {
            return;
        }

        try {
            $this->serviceCaseAssignmentService->reassign($incident, $assignee, $actor);
        } catch (Throwable) {
            // Non-fatal: inbox auto-assignment must not block ingestion or replies.
        }
    }

    /**
     * Admin Ready Queue cases wait on a Ready Queue Admin for the Service Reference.
     * Automatic WhatsApp reply, inbound, and answered-call owner sync must not
     * replace that owner with Manual support ownership, which hides the case
     * from the Admin Ready Queue. A support-owned case is not protected, so a
     * normal inbox transfer still runs. Explicit reassignment stays on the
     * Case Workspace (and on Business Hold / Refund).
     */
    public function isProtectedAdminReadyQueueIncident(Incident $incident): bool
    {
        $incident->loadMissing(['order', 'assignee.roles']);

        $order = $incident->order;
        if ($order === null || ! app(AlreadyWhitelistedUnlockService::class)->canAssignFreshServiceReference($order, $incident)) {
            return false;
        }

        if ($incident->assigned_to_user_id !== null
            && $this->isInboxSupportOwner($incident->assignee)) {
            return false;
        }

        if (! $this->operationsQueueClassifier->isReadyForReferenceEntry($incident)) {
            return false;
        }

        return $this->serviceCaseAssignmentService->isVisibleInAdminReadyQueue($incident);
    }

    private function isWhatsAppInboxThreadUnassigned(string $waId, ?string $customerPhone): bool
    {
        $customerPhone = filled($customerPhone)
            ? trim((string) $customerPhone)
            : $this->phoneNormalizer->customerPhoneFromWaId($waId);

        $incident = $this->resolveActiveOperationalIncidentForWa($waId, $customerPhone);
        if ($incident !== null) {
            return $incident->assigned_to_user_id === null;
        }

        $owner = $this->resolveCaseOwnerMetaForPhone($customerPhone);

        return ($owner['case_owner_user_id'] ?? null) === null;
    }

    public function unrepliedThreadCountForCustomerPhone(?string $customerPhone): int
    {
        $phone = $customerPhone !== null ? trim($customerPhone) : '';
        if ($phone === '') {
            return 0;
        }

        $local = $this->phoneNormalizer->customerPhoneFromWaId($phone);
        $e164 = $this->phoneNormalizer->toE164Digits($phone);
        $variants = array_values(array_unique(array_filter([
            $phone,
            $local,
            $e164,
        ], static fn (string $value): bool => $value !== '')));

        if ($variants === []) {
            return 0;
        }

        $scopedThreadQuery = $this->threadBaseQuery('')->where(static function (Builder $query) use ($variants): void {
            foreach ($variants as $variant) {
                $query->orWhere('customer_phone', $variant)
                    ->orWhere('wa_id', $variant);
            }
        });

        $latestIdSub = (clone $scopedThreadQuery)
            ->selectRaw('MAX(id) as latest_id')
            ->groupBy('wa_id');

        /** @var Collection<int, WhatsAppCloudMessage> $latestMessages */
        $latestMessages = WhatsAppCloudMessage::query()
            ->joinSub($latestIdSub, 'latest_threads', function ($join): void {
                $join->on('whatsapp_cloud_messages.id', '=', 'latest_threads.latest_id');
            })
            ->get([
                'whatsapp_cloud_messages.id',
                'whatsapp_cloud_messages.wa_id',
                'whatsapp_cloud_messages.direction',
                'whatsapp_cloud_messages.is_auto_reply',
                'whatsapp_cloud_messages.message_type',
            ]);

        if ($latestMessages->isEmpty()) {
            return 0;
        }

        $waIds = $latestMessages->pluck('wa_id')->unique()->values()->all();
        $lastActionableInboundByWaId = $this->lastActionableInboundAtByWaId($waIds);
        $lastHumanOutboundByWaId = $this->lastHumanOutboundAtByWaId($waIds);
        $lastSelfServeIraOutboundByWaId = $this->lastSelfServeIraOutboundAtByWaId($waIds);
        $linkedPrimaryCompletionByWaId = $this->linkedPrimaryCompletionResolvedAtByWaId(
            $waIds,
            $lastActionableInboundByWaId,
        );
        $dismissedAtByWaId = WhatsAppCloudContact::query()
            ->whereIn('wa_id', $waIds)
            ->whereNotNull('needs_reply_dismissed_at')
            ->pluck('needs_reply_dismissed_at', 'wa_id');

        $classification = $this->classifyThreads($latestMessages);
        $count = 0;

        foreach ($latestMessages as $message) {
            if (! $this->messageNeedsReplyForBatch(
                $message,
                $lastActionableInboundByWaId,
                $lastHumanOutboundByWaId,
                $lastSelfServeIraOutboundByWaId,
                $linkedPrimaryCompletionByWaId,
                $dismissedAtByWaId,
            )) {
                continue;
            }

            $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
            if (in_array($bucket, ['spam', 'auto'], true)) {
                continue;
            }

            $count++;
        }

        return $count;
    }

    private function resolveWaIdForCustomerPhone(string $customerPhone): ?string
    {
        $local = $this->phoneNormalizer->customerPhoneFromWaId($customerPhone);
        $e164 = $this->phoneNormalizer->toE164Digits($customerPhone);
        $variants = array_values(array_unique(array_filter([
            trim($customerPhone),
            $local,
            $e164,
        ], static fn (string $value): bool => $value !== '')));

        if ($variants === []) {
            return null;
        }

        $waId = WhatsAppCloudMessage::query()
            ->where(static function (Builder $query) use ($variants): void {
                foreach ($variants as $variant) {
                    $query->orWhere('customer_phone', $variant)
                        ->orWhere('wa_id', $variant);
                }
            })
            ->orderByDesc('id')
            ->value('wa_id');

        if ($waId === null) {
            return null;
        }

        return $this->phoneNormalizer->normalizeWaId((string) $waId);
    }

    private function formatInboxCrossChannelWhen(Carbon $at): string
    {
        $ist = $at->copy()->timezone('Asia/Kolkata');
        $today = now('Asia/Kolkata')->startOfDay();
        $date = $ist->copy()->startOfDay();
        $time = $ist->format('g:i A');

        if ($date->equalTo($today)) {
            return 'Today, '.$time;
        }

        if ($date->equalTo($today->copy()->subDay())) {
            return 'Yesterday, '.$time;
        }

        return $ist->format('j M').', '.$time;
    }

    /**
     * @return null|non-empty-string
     */
    private function formatBonvoiceCallDurationLabel(BonvoiceCallEvent $call): ?string
    {
        $payload = $call->payload ?? [];
        $raw = is_array($payload)
            ? ($payload['CallDuration'] ?? $payload['duration_seconds'] ?? null)
            : null;
        if (! is_scalar($raw) || trim((string) $raw) === '' || ! is_numeric($raw)) {
            return null;
        }

        $total = (int) $raw;
        if ($total <= 0) {
            return null;
        }

        if ($total < 60) {
            return $total.'s';
        }

        $minutes = intdiv($total, 60);
        $remainingSeconds = $total % 60;

        return $remainingSeconds > 0
            ? "{$minutes}m {$remainingSeconds}s"
            : "{$minutes}m";
    }

    public function customerPhoneWithin24HourServiceWindow(string $customerPhone): bool
    {
        $digits = preg_replace('/\D+/', '', trim($customerPhone)) ?? '';
        if (strlen($digits) > 10) {
            $digits = substr($digits, -10);
        }

        if (strlen($digits) < 10) {
            return false;
        }

        $lastInboundAt = WhatsAppCloudMessage::query()
            ->where(function ($query) use ($digits): void {
                $query->where('customer_phone', 'like', '%'.$digits)
                    ->orWhere('wa_id', 'like', '%'.$digits);
            })
            ->where('direction', 'inbound')
            ->orderByDesc('id')
            ->value('created_at');

        return $lastInboundAt !== null
            && Carbon::parse($lastInboundAt)->greaterThanOrEqualTo(now()->subHours(24));
    }
}
