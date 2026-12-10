<?php

namespace App\Services\WhatsAppCloud;

use App\Enums\IncidentStatus;
use App\Models\Incident;
use App\Models\Order;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class WhatsAppCloudInboxService
{
    private const TABS = ['customers', 'unknown', 'auto', 'spam'];

    private const NEEDS_REPLY_CACHE_KEY = 'wa_cloud_needs_reply_counts';

    private const NEEDS_REPLY_CACHE_SECONDS = 45;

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

    public function __construct(
        private readonly WhatsAppCloudPhoneNormalizer $phoneNormalizer,
        private readonly WhatsAppCloudClient $whatsAppCloudClient,
    ) {}

    /**
     * @return array{
     *     threads: list<array<string, mixed>>,
     *     tab_counts: array{customers: int, unknown: int, auto: int, spam: int},
     *     active_tab: string,
     * }
     */
    public function threads(
        ?string $search = null,
        string $tab = 'customers',
        bool $needsReplyOnly = false,
        int $limit = 40,
        ?string $preferredWaId = null,
        bool $inferTabFromPreferredWaId = false,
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

        $lastInboundByWaId = WhatsAppCloudMessage::query()
            ->selectRaw('wa_id, MAX(created_at) as last_inbound_at')
            ->where('direction', 'inbound')
            ->whereIn('wa_id', $waIds)
            ->groupBy('wa_id')
            ->pluck('last_inbound_at', 'wa_id');

        $windowStart = now()->subHours(24);

        $filtered = $latestMessages
            ->filter(function (WhatsAppCloudMessage $message) use ($classification, $tab, $needsReplyOnly): bool {
                $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
                if ($bucket !== $tab) {
                    return false;
                }

                if ($needsReplyOnly && ! $this->threadNeedsReply($message)) {
                    return false;
                }

                return true;
            })
            ->take($limit)
            ->values();

        $threads = $filtered
            ->map(function (WhatsAppCloudMessage $message) use ($lastInboundByWaId, $windowStart, $classification): array {
                $lastInboundRaw = $lastInboundByWaId->get($message->wa_id);
                $lastInboundAt = $lastInboundRaw !== null
                    ? Carbon::parse($lastInboundRaw)
                    : null;

                $desk = $classification['desk_by_wa_id'][$message->wa_id] ?? null;
                $caseOwner = $classification['case_owner_by_wa_id'][$message->wa_id] ?? null;
                $bucket = $classification['bucket_by_wa_id'][$message->wa_id] ?? 'unknown';
                $displayLines = $this->threadListDisplayLines(
                    $bucket,
                    $message->wa_id,
                    $message->customer_phone,
                    $message->contact_name,
                    is_array($desk) ? $desk : null,
                );

                return [
                    'wa_id' => $message->wa_id,
                    'customer_phone' => $message->customer_phone,
                    'contact_name' => $message->contact_name,
                    'display_title' => $displayLines['title'],
                    'display_subtitle' => $displayLines['subtitle'],
                    'preview' => $this->messagePreview($message),
                    'created_at' => $message->created_at,
                    'latest_direction' => $message->direction,
                    'latest_is_auto_reply' => (bool) $message->is_auto_reply,
                    'needs_reply' => $this->threadNeedsReply($message),
                    'last_inbound_at' => $lastInboundAt,
                    'within_24h_window' => $lastInboundAt !== null && $lastInboundAt->greaterThanOrEqualTo($windowStart),
                    'desk_customer_name' => is_array($desk) ? ($desk['customer_name'] ?? null) : null,
                    'desk_reference' => is_array($desk) ? ($desk['reference'] ?? null) : null,
                    'case_owner_name' => $caseOwner['case_owner_name'] ?? null,
                    'case_owner_initials' => $caseOwner['case_owner_initials'] ?? null,
                    'is_spam' => ($classification['bucket_by_wa_id'][$message->wa_id] ?? '') === 'spam',
                ];
            })
            ->values()
            ->all();

        return [
            'threads' => $threads,
            'tab_counts' => $tabCounts,
            'active_tab' => $tab,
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
     *     case_owner_by_wa_id: array<string, array{case_owner_name: string, case_owner_initials: string}>,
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

        $matchedPhoneSet = [];
        if ($allPhones !== []) {
            $matchedPhoneSet = Order::query()
                ->whereIn('customer_phone', $allPhones)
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
                ->with(['order:id,customer_phone,customer_name,order_id', 'assignee'])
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
                if (! isset($caseOwnerByPhone[$phone]) && $incident->assignee !== null) {
                    $caseOwnerByPhone[$phone] = [
                        'case_owner_name' => (string) $incident->assignee->name,
                        'case_owner_initials' => $incident->assignee->initials(),
                    ];
                }
            }

            $orders = Order::query()
                ->whereIn('customer_phone', $phones)
                ->orderByDesc('id')
                ->get(['id', 'customer_phone', 'customer_name', 'order_id']);

            foreach ($orders as $order) {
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
        $customerPhone = $rows->sortByDesc('id')->first()?->customer_phone;

        $deskContext = $this->resolveDeskContextForPhone($customerPhone);
        $customer360Url = $deskContext['customer_360_url'];
        $windowExpiresAt = $lastInboundAt !== null
            ? $lastInboundAt->copy()->addHours(24)->toIso8601String()
            : null;
        $isSpam = WhatsAppCloudContact::query()
            ->where('wa_id', $waId)
            ->where('is_spam', true)
            ->exists();

        $findOrderUrl = null;
        if ($customer360Url === null && filled($customerPhone)) {
            $findOrderUrl = route('dashboard', ['q' => trim((string) $customerPhone)]);
        }

        return [
            'messages' => $rows->map(fn (WhatsAppCloudMessage $m): array => $this->serializeMessage($m))->all(),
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

        try {
            return Cache::remember($cacheKey, 900, function () {
                try {
                    $metaRows = $this->whatsAppCloudClient->listApprovedTemplates();

                    return $this->sortTemplates($this->mapMetaTemplates($metaRows));
                } catch (Throwable) {
                    return $this->sortTemplates($this->catalogTemplates());
                }
            });
        } catch (Throwable) {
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
                ? null
                : ($message->relationLoaded('sender') ? $message->sender?->name : null),
            'sender_initials' => $message->is_auto_reply
                ? null
                : ($message->relationLoaded('sender') && $message->sender !== null
                    ? $message->sender->initials()
                    : null),
            'is_auto_reply' => (bool) $message->is_auto_reply,
        ];
    }

    private function threadNeedsReply(WhatsAppCloudMessage $latestMessage): bool
    {
        if ($latestMessage->direction === 'inbound') {
            return true;
        }

        return $latestMessage->direction === 'outbound' && (bool) $latestMessage->is_auto_reply;
    }

    private function threadBaseQuery(string $search): Builder
    {
        $query = WhatsAppCloudMessage::query();

        if ($search === '') {
            return $query;
        }

        $like = '%'.$search.'%';
        $digits = $this->phoneNormalizer->normalizeWaId($search);

        return $query->where(function (Builder $inner) use ($like, $digits, $search): void {
            $inner->where('wa_id', 'like', $like)
                ->orWhere('customer_phone', 'like', $like)
                ->orWhere('contact_name', 'like', $like);

            if ($digits !== '' && $digits !== $search) {
                $inner->orWhere('wa_id', 'like', '%'.$digits.'%')
                    ->orWhere('customer_phone', 'like', '%'.$digits.'%');
            }
        });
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
                self::NEEDS_REPLY_CACHE_KEY,
                self::NEEDS_REPLY_CACHE_SECONDS,
                fn (): array => $this->computeNeedsReplyCounts(),
            );
        } catch (Throwable) {
            return $this->computeNeedsReplyCounts();
        }
    }

    public function forgetNeedsReplyCountsCache(): void
    {
        Cache::forget(self::NEEDS_REPLY_CACHE_KEY);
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

        return [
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
        ];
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

    public function formatDisplayPhone(?string $waId, ?string $customerPhone): string
    {
        $waDigits = preg_replace('/\D+/', '', (string) ($waId ?? ''));
        $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? ''));
        if (strlen($localDigits) === 10) {
            return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
        }
        if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
            $indianLocal = substr($waDigits, 2);
            if (strlen($indianLocal) === 10) {
                return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
            }
        }
        if ($waDigits !== '') {
            return '+'.$waDigits;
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
            ]);

        if ($latestMessages->isEmpty()) {
            return ['total' => 0, 'customers' => 0, 'unknown' => 0];
        }

        $classification = $this->classifyThreads($latestMessages);
        $customers = 0;
        $unknown = 0;

        foreach ($latestMessages as $message) {
            if (! $this->threadNeedsReply($message)) {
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
}