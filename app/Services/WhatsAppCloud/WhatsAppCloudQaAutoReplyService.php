<?php

namespace App\Services\WhatsAppCloud;

use App\Models\CommerceOrder;
use App\Models\Order;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxReplyLanguageDetector;
use App\Services\ShortLinks\ShortLinkService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class WhatsAppCloudQaAutoReplyService
{
    public const QA_AUTO_REPLY_PAYLOAD_KEY = 'qa_auto_reply';

    /** @var list<string> */
    private const MEDIA_TYPES = ['image', 'document', 'audio', 'video', 'sticker'];

    /** @var list<string> */
    private const SENSITIVE_KEYWORDS = [
        'wrong serial',
        'change serial',
        'galat number',
        'refund',
        'cancel',
        'not working',
        'complaint',
        'fraud',
        'call me',
        'legal',
        'angry',
    ];

    /** @var list<string> */
    private const DYNAMIC_RULE_CODES = ['QA-208', 'QA-209', 'QA-210'];

    /** @var list<string> */
    private const TECHNICAL_ERROR_PHRASES = [
        'integrity check',
        'file signature',
        'error ',
        'failed',
        'biometric data did not match',
        'device not found',
        'changed os',
        'windows error',
        'rd error',
        'error code',
        'temporary block',
        'temporarily blocked',
        'device block',
        'device blocked',
    ];

    /** @var list<string> */
    private const VAGUE_GREETINGS = [
        'hi',
        'hello',
        'hey',
        'hii',
        'hlo',
        'hy',
        'sir',
        'hello sir',
        'hi sir',
        'hii sir',
        'namaste',
        'namaskar',
        'good morning',
        'good afternoon',
        'good evening',
    ];

    private const BUSINESS_ORDER_PREFIX_PATTERN = 'RDS|RBP|RB|RDP|RN|RNP|RDE|RIN|RBX';

    public function __construct(
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
        private readonly WhatsAppCloudOfflineAutoReplyService $offlineAutoReplyService,
        private readonly InboxReplyLanguageDetector $languageDetector,
        private readonly WhatsAppQaCustomerContextResolver $customerContextResolver,
        private readonly ShortLinkService $shortLinkService,
        private readonly WhatsAppAutoReplyUrlAllowlist $autoReplyUrlAllowlist,
        private readonly WhatsAppIraInvoiceOfferService $invoiceOfferService,
        private readonly WhatsAppIraOrderLookupService $orderLookupService,
        private readonly WhatsAppIraPhoneOwnership $phoneOwnership,
    ) {}

    /**
     * @return array{
     *     action: string,
     *     reason?: string,
     *     reply?: string,
     *     rule?: WhatsAppAutoReplyRule,
     *     after_reply_action?: string,
     *     document?: array{binary: string, filename: string, mime: string, caption: string},
     * }
     */
    public function evaluate(
        string $body,
        string $messageType = 'text',
        string $segment = 'non_customer',
        bool $onlyApproved = true,
        ?string $waId = null,
        ?string $contactName = null,
    ): array {
        $handoffText = $this->handoffTextForBody($body);

        if (in_array($messageType, self::MEDIA_TYPES, true)) {
            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'reason' => 'media_received',
                'reply' => $handoffText,
            ]);
        }

        $normalizedBody = $this->normalizeText($body);

        if ($waId !== null && trim($waId) !== ''
            && $this->invoiceOfferService->hasActiveOffer($waId)
            && $this->invoiceOfferService->isNaturalAffirmative($normalizedBody)) {
            return $this->applyShortLinksToResult([
                'action' => 'reply',
                'reason' => 'invoice_offer_confirmed',
                'pending_invoice_send' => true,
            ]);
        }

        if ($segment === 'existing_customer' && $this->containsSensitiveKeyword($normalizedBody)) {
            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'reason' => 'sensitive_keyword',
                'reply' => $handoffText,
            ]);
        }

        if ($waId !== null && trim($waId) !== '' && $this->invoiceOfferService->isInvoiceRequest($normalizedBody)) {
            $offer = $this->invoiceOfferService->offerForSender($waId);
            if ($offer !== null) {
                return $this->applyShortLinksToResult([
                    'action' => 'reply',
                    'reason' => 'invoice_offer',
                    'reply' => $offer['reply'],
                ]);
            }

            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'reason' => 'invoice_unverified',
                'reply' => $handoffText,
            ]);
        }

        if ($this->isVagueGreeting($normalizedBody)
            && $this->hasApprovedRulesForSegment($segment, $onlyApproved)) {
            return $this->applyShortLinksToResult([
                'action' => 'ask_follow_up',
                'reason' => 'vague_greeting',
                'reply' => $this->vagueGreetingReplyForBody($body, $normalizedBody, $waId, $contactName),
            ]);
        }

        if ($waId !== null && trim($waId) !== '') {
            $orderLookup = $this->orderLookupService->lookup($body, $normalizedBody, $waId);
            if ($orderLookup !== null) {
                return $this->applyShortLinksToResult([
                    'action' => 'reply',
                    'reason' => 'deterministic_order_lookup',
                    'reply' => $orderLookup['reply'],
                ]);
            }
        }

        if ($this->containsTechnicalErrorSignal($normalizedBody)) {
            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'reason' => 'technical_error',
                'reply' => $handoffText,
            ]);
        }

        $matchedRule = $this->matchApprovedRule($body, $normalizedBody, $segment, $onlyApproved);
        if ($matchedRule === null) {
            if ($this->matchesSensitiveOrOrderId($normalizedBody, $segment)) {
                return $this->applyShortLinksToResult([
                    'action' => 'handoff',
                    'reason' => 'sensitive_or_existing_order',
                    'reply' => $handoffText,
                ]);
            }

            if ($waId !== null && trim($waId) !== '') {
                $oemFollowUp = $this->resolveOemServerFollowUpReply($normalizedBody, $waId);
                if ($oemFollowUp !== null) {
                    return $this->applyShortLinksToResult([
                        'action' => 'reply',
                        'reason' => 'oem_server_follow_up',
                        'reply' => $oemFollowUp,
                    ]);
                }
            }

            $authTips = $this->resolveFingerprintAuthTipsReply($body, $normalizedBody);
            if ($authTips !== null) {
                return $this->applyShortLinksToResult([
                    'action' => 'reply',
                    'reason' => 'fingerprint_auth_tips',
                    'reply' => $authTips,
                ]);
            }

            return [
                'action' => 'none',
                'reason' => 'no_match',
            ];
        }

        $dynamic = $this->resolveDynamicRuleReply($matchedRule, $body, $segment, $waId);
        if ($dynamic === null) {
            if ($waId !== null && trim($waId) !== '') {
                $orderLookup = $this->orderLookupService->lookup($body, $normalizedBody, $waId);
                if ($orderLookup !== null) {
                    return $this->applyShortLinksToResult([
                        'action' => 'reply',
                        'reason' => 'deterministic_order_lookup',
                        'reply' => $orderLookup['reply'],
                    ]);
                }
            }

            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'reason' => 'dynamic_context_unavailable',
                'rule' => $matchedRule,
                'reply' => $handoffText,
            ]);
        }

        $reply = $dynamic['reply'];
        $document = $dynamic['document'] ?? null;

        if ($matchedRule->after_reply_action === 'hand_off_to_human') {
            return $this->applyShortLinksToResult([
                'action' => 'handoff',
                'rule' => $matchedRule,
                'reply' => $reply,
            ]);
        }

        $payload = [
            'action' => 'reply',
            'rule' => $matchedRule,
            'reply' => $reply,
            'after_reply_action' => $matchedRule->after_reply_action,
        ];

        if ($document !== null) {
            $payload['document'] = $document;
        }

        return $this->applyShortLinksToResult($payload);
    }

    public function processInboundMessage(WhatsAppCloudMessage $message): bool
    {
        $message = $message->fresh() ?? $message;

        $segment = $this->eligibleSegment($message);
        if ($segment === null) {
            return false;
        }

        if (config('whatsapp_cloud.media_auto_read.enabled', false)
            && in_array($message->message_type, self::MEDIA_TYPES, true)
            && app(WhatsAppMediaAutoReadService::class)->shouldSuppressGenericMediaHandoff($message)) {
            return false;
        }

        $bodyForMatching = $this->combineRecentInboundText($message);
        $currentBody = trim((string) ($message->body ?? ''));
        if ($this->invoiceOfferService->hasActiveOffer((string) $message->wa_id)
            && $this->invoiceOfferService->isShortConfirmation($this->normalizeText($currentBody))) {
            $bodyForMatching = $currentBody;
        }

        $result = $this->evaluate(
            $bodyForMatching,
            (string) ($message->message_type ?? 'text'),
            $segment,
            onlyApproved: true,
            waId: (string) $message->wa_id,
            contactName: filled($message->contact_name) ? (string) $message->contact_name : null,
        );

        if (($result['action'] ?? 'none') === 'none') {
            return false;
        }

        if (($result['action'] ?? '') === 'handoff' && ($result['reason'] ?? '') === 'media_received') {
            $smartMedia = $this->resolveSmartMediaReceivedReply(
                $message,
                $segment,
                filled($message->contact_name) ? (string) $message->contact_name : null,
            );
            if ($smartMedia !== null) {
                $result['action'] = 'reply';
                $result['reason'] = $smartMedia['reason'];
                $result['reply'] = $smartMedia['reply'];
            } else {
                $result['reply'] = $this->mediaReceivedHandoffReply($message);
            }
        }

        if ($this->shouldSuppressDuplicateQaAutoReply($message, $result)) {
            return false;
        }

        $reason = (string) ($result['reason'] ?? '');
        if ($reason !== 'invoice_offer_confirmed') {
            $recentIraAutoReply = WhatsAppCloudMessage::query()
                ->where('wa_id', $message->wa_id)
                ->where('direction', 'outbound')
                ->where('is_auto_reply', true)
                ->whereNotNull('raw_payload->'.self::QA_AUTO_REPLY_PAYLOAD_KEY)
                ->where('created_at', '>=', now()->subMinutes(5))
                ->exists();
            if ($recentIraAutoReply) {
                return false;
            }
        }

        if (($result['action'] ?? '') === 'handoff') {
            if (config('whatsapp_cloud.media_auto_read.enabled', false)
                && in_array($message->message_type, self::MEDIA_TYPES, true)
                && ($result['reason'] ?? '') === 'media_received'
                && app(WhatsAppMediaAutoReadService::class)->shouldSuppressGenericMediaHandoff($message->fresh() ?? $message)) {
                return false;
            }

            $lockKey = "whatsapp_cloud:qa_handoff:{$message->phone_number_id}:{$message->wa_id}";
            if (! Cache::add($lockKey, true, now()->addHours(24))) {
                return false;
            }
        }

        $client = app(WhatsAppCloudClient::class);

        if (($result['pending_invoice_send'] ?? false) === true) {
            $consumed = $this->invoiceOfferService->consumeOfferAndBuildDocuments((string) $message->wa_id);
            if ($consumed === null) {
                return false;
            }
            $result['documents'] = $consumed['documents'];
            $result['invoice_closing_reply'] = $consumed['closing_reply'] ?? null;
        }

        $documents = $result['documents'] ?? null;
        if (is_array($documents) && $documents !== []) {
            $pendingInvoiceSend = ($result['pending_invoice_send'] ?? false) === true;
            if (! $pendingInvoiceSend && filled($result['reply'] ?? null)) {
                $client->sendText(
                    $message->wa_id,
                    (string) $result['reply'],
                    isAutoReply: true,
                    preserveWaId: true,
                );
            }
            $documentIndex = 0;
            foreach ($documents as $document) {
                if (! is_array($document) || ! filled($document['binary'] ?? null)) {
                    continue;
                }
                if ($documentIndex > 0) {
                    $delay = $this->invoiceOfferService->pdfStaggerDelaySeconds();
                    if ($delay > 0) {
                        sleep($delay);
                    }
                }
                $caption = (string) ($document['caption'] ?? '');
                $client->sendMedia(
                    (string) $message->wa_id,
                    'document',
                    (string) $document['binary'],
                    (string) ($document['mime'] ?? 'application/pdf'),
                    (string) ($document['filename'] ?? 'invoice.pdf'),
                    caption: $caption !== '' ? $caption : null,
                    isAutoReply: true,
                    preserveWaId: true,
                );
                $documentIndex++;
            }
            if ($pendingInvoiceSend && filled($result['invoice_closing_reply'] ?? null)) {
                $client->sendText(
                    $message->wa_id,
                    (string) $result['invoice_closing_reply'],
                    isAutoReply: true,
                    preserveWaId: true,
                );
            }
        } else {
            $document = $result['document'] ?? null;
            if (is_array($document) && filled($document['binary'] ?? null)) {
                $caption = (string) ($document['caption'] ?? ($result['reply'] ?? ''));
                $client->sendMedia(
                    (string) $message->wa_id,
                    'document',
                    (string) $document['binary'],
                    (string) ($document['mime'] ?? 'application/pdf'),
                    (string) ($document['filename'] ?? 'invoice.pdf'),
                    caption: $caption !== '' ? $caption : null,
                    isAutoReply: true,
                    preserveWaId: true,
                );
            } elseif (filled($result['reply'] ?? null)) {
                $client->sendText(
                    $message->wa_id,
                    (string) $result['reply'],
                    isAutoReply: true,
                    preserveWaId: true,
                );
            }
        }

        if (isset($result['rule']) && $result['rule'] instanceof WhatsAppAutoReplyRule) {
            $result['rule']->increment('hit_count');
            $result['rule']->forceFill(['last_hit_at' => now()])->save();
        }

        $this->rememberQaRuleAutoReplySent($message, $result);
        $this->stampOutboundQaAutoReplyMetadata($message, $result);

        return true;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    public function qaAutoReplyClearsNeedsReply(array $result): bool
    {
        $action = (string) ($result['action'] ?? 'none');
        if ($action === 'handoff') {
            return false;
        }

        if ($action === 'ask_follow_up' && ($result['reason'] ?? '') === 'vague_greeting') {
            return true;
        }

        if ($action !== 'reply') {
            return false;
        }

        $rule = $result['rule'] ?? null;
        if ($rule instanceof WhatsAppAutoReplyRule && $rule->after_reply_action === 'hand_off_to_human') {
            return false;
        }

        return true;
    }

    public static function outboundClearsNeedsReply(WhatsAppCloudMessage $message): bool
    {
        if ($message->direction !== 'outbound' || ! (bool) $message->is_auto_reply) {
            return false;
        }

        $qa = data_get($message->raw_payload, self::QA_AUTO_REPLY_PAYLOAD_KEY);
        if (is_array($qa) && array_key_exists('clears_needs_reply', $qa)) {
            return (bool) $qa['clears_needs_reply'];
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function stampOutboundQaAutoReplyMetadata(WhatsAppCloudMessage $inbound, array $result): void
    {
        $meta = [
            'action' => $result['action'] ?? null,
            'reason' => $result['reason'] ?? null,
            'clears_needs_reply' => $this->qaAutoReplyClearsNeedsReply($result),
        ];

        WhatsAppCloudMessage::query()
            ->where('wa_id', $inbound->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('id', '>', $inbound->id)
            ->where('created_at', '>=', $inbound->created_at ?? now())
            ->orderBy('id')
            ->get()
            ->each(function (WhatsAppCloudMessage $outbound) use ($meta): void {
                $payload = is_array($outbound->raw_payload) ? $outbound->raw_payload : [];
                $payload[self::QA_AUTO_REPLY_PAYLOAD_KEY] = $meta;
                $outbound->forceFill(['raw_payload' => $payload])->save();
            });
    }

    /**
     * Reply to inbound media only through the deterministic order lookup. Never hands off.
     */
    public function processMediaOrderLookup(WhatsAppCloudMessage $message, string $orderCode): bool
    {
        $message = $message->fresh() ?? $message;

        if (app(WhatsAppMediaAutoReadService::class)->shouldSkipMediaOrderLookup($message)) {
            return false;
        }

        if ($this->eligibleSegment($message) === null) {
            return false;
        }

        $context = $this->normalizeText($this->combineRecentInboundText($message).' '.(string) ($message->body ?? ''));
        if ($this->containsSensitiveKeyword($context)) {
            return false;
        }

        $lookup = $this->orderLookupService->lookup($orderCode, $context, (string) $message->wa_id);
        if ($lookup === null) {
            return false;
        }

        $reply = (string) $this->applyShortLinksToResult(['reply' => $lookup['reply']])['reply'];

        $alreadyReplied = WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('created_at', '>=', now()->subDay())
            ->where(function (Builder $query) use ($message, $reply): void {
                $query->where('id', '>', $message->id)->orWhere('body', $reply);
            })
            ->exists();

        if ($alreadyReplied || ! Cache::add(WhatsAppMediaAutoReadService::repliedKey($message), true, now()->addDay())) {
            return false;
        }

        $outbound = app(WhatsAppCloudClient::class)->sendText(
            $message->wa_id,
            $reply,
            isAutoReply: true,
            preserveWaId: true,
        );

        $payload = is_array($outbound->raw_payload) ? $outbound->raw_payload : [];
        $payload[self::QA_AUTO_REPLY_PAYLOAD_KEY] = [
            'action' => 'reply',
            'reason' => 'deterministic_order_lookup',
            'clears_needs_reply' => true,
        ];
        $outbound->forceFill(['raw_payload' => $payload])->save();

        app(WhatsAppMediaAutoReadService::class)->markOrderLookupReplied($message);

        return true;
    }

    public function hasAutoReplySinceInbound(WhatsAppCloudMessage $message): bool
    {
        $inboundAt = $message->created_at ?? now();

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where(function (Builder $query) use ($message, $inboundAt): void {
                $query->where('created_at', '>', $inboundAt)
                    ->orWhere(function (Builder $nested) use ($message, $inboundAt): void {
                        $nested->where('created_at', $inboundAt)
                            ->where('id', '>', $message->id);
                    });
            })
            ->exists();
    }

    private function eligibleSegment(WhatsAppCloudMessage $message): ?string
    {
        if (! config('whatsapp_cloud.enabled') || ! config('whatsapp_cloud.qa_auto_reply_enabled')) {
            return null;
        }

        if ($message->direction !== 'inbound') {
            return null;
        }

        if (WhatsAppCloudContact::query()
            ->where('wa_id', $message->wa_id)
            ->where('is_spam', true)
            ->exists()) {
            return null;
        }

        if (! $this->offlineAutoReplyService->hasLiveSupportAgent()
            && config('whatsapp_cloud.offline_auto_reply_enabled')) {
            return null;
        }

        if ($this->hasRecentHumanOutbound($message)) {
            return null;
        }

        if ($this->hasHumanOutboundSinceInbound($message)) {
            return null;
        }

        if ($this->shouldDeferBurstToNewerInbound($message)) {
            return null;
        }

        $segment = $this->resolveSegment($message);

        if (config('whatsapp_cloud.qa_auto_reply_phase') === 'phase_1' && $segment === 'existing_customer') {
            return null;
        }

        if ($this->autoReplyCountLast24Hours($message) >= (int) config('whatsapp_cloud.qa_auto_reply_max_per_thread_24h', 2)) {
            return null;
        }

        return $segment;
    }

    public function resolveSegment(WhatsAppCloudMessage $message): string
    {
        $phone = trim((string) ($message->customer_phone ?? ''));
        if ($phone === '') {
            $phone = (string) $message->wa_id;
        }

        $variants = $this->phoneMatcher->matchVariants($phone);
        if ($variants === []) {
            return 'non_customer';
        }

        $exists = Order::query()
            ->whereIn('customer_phone', $variants)
            ->exists()
            || CommerceOrder::query()
                ->whereIn('customer_phone', $variants)
                ->exists()
            || $this->phoneOwnership->contactIsLinkedCustomer((string) $message->wa_id);

        return $exists ? 'existing_customer' : 'non_customer';
    }

    private function vagueGreetingReplyForBody(
        string $body,
        string $normalizedBody,
        ?string $waId,
        ?string $contactName,
    ): string {
        $firstName = $this->resolveGreetingFirstName($waId, $contactName);
        $useHindi = $this->vagueGreetingUsesHindi($body, $normalizedBody);

        if ($firstName !== null) {
            return $useHindi
                ? "नमस्ते {$firstName} जी, बताइए मैं आपकी क्या मदद कर सकती हूँ?"
                : "Hi {$firstName}, how can I help you?";
        }

        return $useHindi
            ? (string) config('whatsapp_cloud.qa_auto_reply_greeting_hi')
            : (string) config('whatsapp_cloud.qa_auto_reply_greeting_en');
    }

    private function vagueGreetingUsesHindi(string $body, string $normalizedBody): bool
    {
        if ($this->languageDetector->detect($body)['code'] === 'hi') {
            return true;
        }

        return $normalizedBody === 'namaste';
    }

    private function resolveGreetingFirstName(?string $waId, ?string $contactName): ?string
    {
        foreach ($this->greetingNameCandidates($waId, $contactName) as $raw) {
            $firstName = $this->cleanCustomerFirstName($raw);
            if ($firstName !== null) {
                return $firstName;
            }
        }

        return null;
    }

    /**
     * @return list<string>
     */
    private function greetingNameCandidates(?string $waId, ?string $contactName): array
    {
        $candidates = [];

        if (filled($waId)) {
            $variants = $this->customerContextResolver->phoneVariantsForWaId((string) $waId);
            if ($variants !== []) {
                $deskName = Order::query()
                    ->whereIn('customer_phone', $variants)
                    ->orderByDesc('id')
                    ->value('customer_name');
                if (is_string($deskName) && trim($deskName) !== '') {
                    $candidates[] = $deskName;
                }
            }

            $profileName = WhatsAppCloudMessage::query()
                ->where('wa_id', $waId)
                ->whereNotNull('contact_name')
                ->where('contact_name', '!=', '')
                ->orderByDesc('id')
                ->value('contact_name');
            if (is_string($profileName) && trim($profileName) !== '') {
                $candidates[] = $profileName;
            }
        }

        if (filled($contactName)) {
            $candidates[] = (string) $contactName;
        }

        return $candidates;
    }

    private function cleanCustomerFirstName(string $raw): ?string
    {
        $raw = trim($raw);
        if ($raw === '') {
            return null;
        }

        $lower = mb_strtolower($raw, 'UTF-8');
        if (in_array($lower, ['unknown', 'customer'], true)) {
            return null;
        }

        $parts = preg_split('/\s+/u', $raw, -1, PREG_SPLIT_NO_EMPTY);
        $firstWord = trim((string) ($parts[0] ?? ''));
        if ($firstWord === '' || preg_match('/^[A-Za-z]+$/', $firstWord) !== 1) {
            return null;
        }

        if (strlen($firstWord) < 3) {
            return null;
        }

        if ($firstWord === strtoupper($firstWord)) {
            return null;
        }

        return ucfirst(strtolower($firstWord));
    }

    private function handoffTextForBody(string $body): string
    {
        $detected = $this->languageDetector->detect($body);

        if ($detected['code'] === 'hi' && filled(config('whatsapp_cloud.qa_auto_reply_handoff_hi'))) {
            return (string) config('whatsapp_cloud.qa_auto_reply_handoff_hi');
        }

        return (string) config('whatsapp_cloud.qa_auto_reply_handoff_en');
    }

    private function pickReplyForRule(WhatsAppAutoReplyRule $rule, string $body): string
    {
        $detected = $this->languageDetector->detect($body);
        $replyHi = trim((string) ($rule->reply_hi ?? ''));

        if ($detected['code'] === 'hi' && $replyHi !== '') {
            return $replyHi;
        }

        return (string) $rule->reply_en;
    }

    private function hasApprovedRulesForSegment(string $segment, bool $onlyApproved): bool
    {
        $query = WhatsAppAutoReplyRule::query()->where('segment', $segment);
        if ($onlyApproved) {
            $query->where('is_approved', true);
        }
        $this->applyConfigPhaseFilter($query);

        return $query->exists();
    }

    private function matchApprovedRule(
        string $body,
        string $normalizedBody,
        string $segment,
        bool $onlyApproved,
    ): ?WhatsAppAutoReplyRule {
        if ($normalizedBody === '') {
            return null;
        }

        $query = WhatsAppAutoReplyRule::query()->where('segment', $segment);
        if ($onlyApproved) {
            $query->where('is_approved', true);
        }
        $this->applyConfigPhaseFilter($query);

        $bestRule = null;
        $bestScore = 0;

        /** @var WhatsAppAutoReplyRule $rule */
        foreach ($query->get() as $rule) {
            $score = $this->scoreRuleAgainstBody($rule, $normalizedBody);
            if ($score > $bestScore) {
                $bestScore = $score;
                $bestRule = $rule;
            }
        }

        if ($bestScore > 0) {
            return $bestRule;
        }

        if ($segment === 'existing_customer' && $this->shouldMatchQa208ForOrderMessage($body, $normalizedBody)) {
            return $this->findQa208Rule($segment, $onlyApproved);
        }

        return null;
    }

    private function shouldMatchQa208ForOrderMessage(string $body, string $normalizedBody): bool
    {
        if ($this->customerContextResolver->extractMentionedOrderId($body) !== null) {
            return true;
        }

        $pattern = '/^('.self::BUSINESS_ORDER_PREFIX_PATTERN.')[0-9a-z]{2,}$/i';

        return preg_match($pattern, $normalizedBody) === 1;
    }

    private function findQa208Rule(string $segment, bool $onlyApproved): ?WhatsAppAutoReplyRule
    {
        $query = WhatsAppAutoReplyRule::query()
            ->where('code', 'QA-208')
            ->where('segment', $segment);
        if ($onlyApproved) {
            $query->where('is_approved', true);
        }
        $this->applyConfigPhaseFilter($query);

        /** @var WhatsAppAutoReplyRule|null $rule */
        $rule = $query->first();

        return $rule;
    }

    private function scoreRuleAgainstBody(WhatsAppAutoReplyRule $rule, string $normalizedBody): int
    {
        $phrases = is_array($rule->trigger_phrases) ? $rule->trigger_phrases : [];
        $bodyTokens = $this->tokenize($normalizedBody);
        $best = 0;

        foreach ($phrases as $phrase) {
            $normalizedPhrase = $this->normalizeText((string) $phrase);
            if ($normalizedPhrase === '') {
                continue;
            }

            if (str_contains($normalizedBody, $normalizedPhrase)) {
                $best = max($best, strlen($normalizedPhrase) * 10);

                continue;
            }

            $phraseTokens = $this->tokenize($normalizedPhrase);
            if ($phraseTokens === []) {
                continue;
            }

            $overlap = count(array_intersect($phraseTokens, $bodyTokens));
            if ($overlap === count($phraseTokens)) {
                $best = max($best, $overlap * 8 + strlen($normalizedPhrase));
            }
        }

        return $best;
    }

    private function containsSensitiveKeyword(string $normalizedBody): bool
    {
        foreach (self::SENSITIVE_KEYWORDS as $keyword) {
            if (str_contains($normalizedBody, $keyword)) {
                return true;
            }
        }

        return false;
    }

    private function matchesSensitiveOrOrderId(string $normalizedBody, string $segment): bool
    {
        if ($this->containsSensitiveKeyword($normalizedBody)) {
            return true;
        }

        $orderPattern = '/\b('.self::BUSINESS_ORDER_PREFIX_PATTERN.')\d{3,}\b/i';
        if ($segment === 'non_customer' && preg_match($orderPattern, $normalizedBody) === 1) {
            return true;
        }

        return false;
    }

    private function isVagueGreeting(string $normalizedBody): bool
    {
        if ($normalizedBody === '') {
            return false;
        }

        $collapsed = preg_replace('/\b(\S+)(?:\s+\1\b)+/iu', '$1', $normalizedBody);
        $normalizedBody = trim($collapsed ?? $normalizedBody);

        if (in_array($normalizedBody, self::VAGUE_GREETINGS, true)) {
            return true;
        }

        return preg_match('/^नमस्ते\.?$/u', $normalizedBody) === 1;
    }

    /**
     * @param  Builder<WhatsAppAutoReplyRule>  $query
     */
    private function applyConfigPhaseFilter($query): void
    {
        $phase = (string) config('whatsapp_cloud.qa_auto_reply_phase', 'phase_1');
        if ($phase === 'phase_1') {
            $query->where('phase', 'phase_1');
        } elseif ($phase === 'phase_2') {
            $query->whereIn('phase', ['phase_1', 'phase_2']);
        }
    }

    /**
     * @return null|array{reply: string, document?: array{binary: string, filename: string, mime: string, caption: string}}
     */
    private function resolveDynamicRuleReply(
        WhatsAppAutoReplyRule $rule,
        string $body,
        string $segment,
        ?string $waId,
    ): ?array {
        $code = (string) $rule->code;
        if (! in_array($code, self::DYNAMIC_RULE_CODES, true)) {
            return [
                'reply' => $this->pickReplyForRule($rule, $body),
            ];
        }

        if ($segment !== 'existing_customer' || $waId === null || trim($waId) === '') {
            return null;
        }

        $detected = $this->languageDetector->detect($body);
        $template = $detected['code'] === 'hi' && filled($rule->reply_hi)
            ? (string) $rule->reply_hi
            : (string) $rule->reply_en;

        return match ($code) {
            'QA-208' => $this->buildOrderTrackingReply($template, $waId, $body),
            'QA-209' => $this->buildRdActivationReply($template, $waId, $body),
            'QA-210' => $this->buildInvoiceReply($template, $waId, $body),
            default => null,
        };
    }

    /**
     * @return null|array{reply: string}
     */
    private function buildOrderTrackingReply(string $template, string $waId, string $body): ?array
    {
        $context = $this->customerContextResolver->resolveOrderTracking($waId, $body);
        if ($context === null) {
            return null;
        }

        $reply = $this->customerContextResolver->applyTemplateTokens($template, $context);
        if ($reply === null) {
            return null;
        }

        return ['reply' => $reply];
    }

    /**
     * @return null|array{reply: string}
     */
    private function buildRdActivationReply(string $template, string $waId, string $body): ?array
    {
        $context = $this->customerContextResolver->resolveRdActivation($waId, $body);
        if ($context === null) {
            return null;
        }

        $hindi = $this->languageDetector->detect($body)['code'] === 'hi';
        $orderId = $context['order_id'];
        $driverUrl = (string) ($context['driver_url'] ?? WhatsAppQaCustomerContextResolver::DRIVER_URL);

        $reply = match ($context['state']) {
            'activated' => $hindi
                ? "सर, आपका RD ऑर्डर {$orderId} एक्टिवेट हो चुका है। सीरियल: {$context['serial_no']}। ड्राइवर यहाँ से इंस्टॉल करें: {$driverUrl}"
                : "Hi, your RD order {$orderId} is activated. Serial: {$context['serial_no']}. Please install the driver from {$driverUrl}",
            'missing_serial' => $hindi
                ? "सर, आपका RD ऑर्डर {$orderId} मिल गया है — कृपया डिवाइस का सीरियल नंबर भेज दीजिए ताकि हम एक्टिवेशन आगे बढ़ा सकें।"
                : "Hi, we found your RD order {$orderId}. Please share your device serial number here so we can continue activation.",
            'in_progress' => $hindi
                ? "सर, आपका RD ऑर्डर {$orderId} प्रोसेस हो रहा है (सीरियल {$context['serial_no']})। एक्टिवेशन पूरा होते ही हम अपडेट कर देंगे।"
                : "Hi, your RD order {$orderId} is in progress (serial {$context['serial_no']}). We will update you as soon as activation completes.",
            default => $this->customerContextResolver->applyTemplateTokens($template, ['order_id' => $orderId]),
        };

        if ($reply === null || preg_match('/\{\{[^}]+\}\}/', $reply) === 1) {
            return null;
        }

        return ['reply' => $reply];
    }

    /**
     * @return null|array{reply: string, document: array{binary: string, filename: string, mime: string, caption: string}}
     */
    private function buildInvoiceReply(string $template, string $waId, string $body): ?array
    {
        $invoice = $this->customerContextResolver->resolveInvoicePdf($waId, $body);
        if ($invoice === null) {
            return null;
        }

        $reply = $this->customerContextResolver->applyTemplateTokens($template, [
            'invoice_number' => $invoice['invoice_number'],
            'order_id' => $invoice['order_id'],
        ]);
        if ($reply === null) {
            return null;
        }

        return [
            'reply' => $reply,
            'document' => [
                'binary' => $invoice['binary'],
                'filename' => $invoice['filename'],
                'mime' => $invoice['mime'],
                'caption' => $reply,
            ],
        ];
    }

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/[.,?!;:]+/u', ' ', $text) ?? $text;
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
        $text = trim($text);

        return $text;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function applyShortLinksToResult(array $result): array
    {
        $onlyApproved = fn (string $url): bool => $this->autoReplyUrlAllowlist->isUrlApproved($url);

        if (filled($result['reply'] ?? null)) {
            $result['reply'] = $this->shortLinkService->shortenUrlsInText(
                (string) $result['reply'],
                source: 'whatsapp_qa_auto_reply',
                shouldShortenUrl: $onlyApproved,
            );
        }

        if (isset($result['document']) && is_array($result['document']) && filled($result['document']['caption'] ?? null)) {
            $result['document']['caption'] = $this->shortLinkService->shortenUrlsInText(
                (string) $result['document']['caption'],
                source: 'whatsapp_qa_auto_reply',
                shouldShortenUrl: $onlyApproved,
            );
        }

        return $result;
    }

    /**
     * @return list<string>
     */
    private function tokenize(string $text): array
    {
        if ($text === '') {
            return [];
        }

        $parts = preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY);

        return is_array($parts) ? array_values($parts) : [];
    }

    private function hasRecentHumanOutbound(WhatsAppCloudMessage $message): bool
    {
        $muteMinutes = (int) config('whatsapp_cloud.qa_auto_reply_human_mute_minutes', 120);

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('created_at', '>=', now()->subMinutes($muteMinutes))
            ->exists();
    }

    private function hasHumanOutboundSinceInbound(WhatsAppCloudMessage $message): bool
    {
        $inboundAt = $message->created_at ?? now();

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where(function (Builder $query) use ($message, $inboundAt): void {
                $query->where('created_at', '>', $inboundAt)
                    ->orWhere(function (Builder $nested) use ($message, $inboundAt): void {
                        $nested->where('created_at', $inboundAt)
                            ->where('id', '>', $message->id);
                    });
            })
            ->exists();
    }

    private function autoReplyCountLast24Hours(WhatsAppCloudMessage $message): int
    {
        return (int) WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('created_at', '>=', now()->subDay())
            ->count();
    }

    private function shouldDeferBurstToNewerInbound(WhatsAppCloudMessage $message): bool
    {
        $anchor = $message->created_at ?? now();
        $windowEnd = $anchor->copy()->addMinutes(2);

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'inbound')
            ->where('message_type', 'text')
            ->where('id', '>', $message->id)
            ->where('created_at', '<=', $windowEnd)
            ->exists();
    }

    private function combineRecentInboundText(WhatsAppCloudMessage $message): string
    {
        $anchor = $message->created_at ?? now();
        $windowStart = $anchor->copy()->subMinutes(2);

        $lastOutboundId = WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('id', '<', $message->id)
            ->orderByDesc('id')
            ->value('id');

        $inboundsQuery = WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'inbound')
            ->where('message_type', 'text')
            ->where('created_at', '>=', $windowStart)
            ->where('created_at', '<=', $anchor)
            ->where('id', '<=', $message->id)
            ->orderBy('id');

        if ($lastOutboundId !== null) {
            $inboundsQuery->where('id', '>', $lastOutboundId);
        }

        $inbounds = $inboundsQuery->get();

        $chunks = [];
        foreach ($inbounds as $inbound) {
            $body = trim((string) ($inbound->body ?? ''));
            if ($body !== '') {
                $chunks[] = $body;
            }
        }

        return trim(implode(' ', $chunks));
    }

    private function containsTechnicalErrorSignal(string $normalizedBody): bool
    {
        if ($normalizedBody === '') {
            return false;
        }

        foreach (self::TECHNICAL_ERROR_PHRASES as $phrase) {
            if (str_contains($normalizedBody, $phrase)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function shouldSuppressDuplicateQaAutoReply(WhatsAppCloudMessage $message, array $result): bool
    {
        $action = (string) ($result['action'] ?? 'none');
        if (! in_array($action, ['reply', 'handoff', 'ask_follow_up'], true)) {
            return false;
        }

        $rule = $result['rule'] ?? null;
        if ($rule instanceof WhatsAppAutoReplyRule) {
            $cacheKey = $this->qaRuleSentCacheKey($message, $rule);
            if (Cache::has($cacheKey)) {
                return true;
            }
        }

        $replyText = trim((string) ($result['reply'] ?? ''));
        if ($replyText === '') {
            return false;
        }

        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', true)
            ->where('body', $replyText)
            ->where('created_at', '>=', now()->subDay())
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $result
     */
    private function rememberQaRuleAutoReplySent(WhatsAppCloudMessage $message, array $result): void
    {
        $rule = $result['rule'] ?? null;
        if (! $rule instanceof WhatsAppAutoReplyRule) {
            return;
        }

        Cache::add($this->qaRuleSentCacheKey($message, $rule), true, now()->addDay());
    }

    private function qaRuleSentCacheKey(WhatsAppCloudMessage $message, WhatsAppAutoReplyRule $rule): string
    {
        return 'whatsapp_cloud:qa_rule_sent:'.$message->phone_number_id.':'.$message->wa_id.':'.$rule->code;
    }

    private function mediaReceivedHandoffReply(WhatsAppCloudMessage $message): string
    {
        $contextBody = trim($this->combineRecentInboundText($message).' '.trim((string) ($message->body ?? '')));
        $isHindi = $this->languageDetector->detect($contextBody)['code'] === 'hi';
        $autoRead = data_get($message->raw_payload, WhatsAppMediaAutoReadService::PAYLOAD_KEY);
        $attachmentType = is_array($autoRead)
            ? app(WhatsAppMediaOrderExtractor::class)->normalizeAttachmentType($autoRead['attachment_type'] ?? 'other')
            : 'other';
        $messageType = (string) ($message->message_type ?? 'text');
        $isDocument = $messageType === 'document' || str_contains(strtolower((string) $message->media_mime), 'pdf');

        if (! is_array($autoRead)) {
            return $this->warmMediaHandoffWithoutAutoRead($isDocument, $isHindi);
        }

        $serialNumbers = is_array($autoRead['serial_numbers'] ?? null) ? $autoRead['serial_numbers'] : [];

        return match ($attachmentType) {
            'error_screenshot' => $isHindi
                ? 'आपका एरर स्क्रीनशॉट मिल गया है — मैंने इसे हमारी टेक्निकल सपोर्ट टीम को भेज दिया है, वे इसे चेक करके जल्द ही आपको गाइड करेंगे।'
                : 'I saw the error screenshot you shared — I\'ve shared it with our technical support team so they can check the exact error and guide you shortly.',
            'payment_proof' => $isHindi
                ? 'आपका पेमेंट स्क्रीनशॉट मिल गया है — हमारी टीम पेमेंट डिटेल्स वेरिफाई कर रही है और जल्द ही आपको अपडेट करेगी।'
                : 'Got your payment screenshot — our team is verifying the payment details and will update you shortly.',
            'device_serial' => $this->deviceSerialMediaHandoffReply($serialNumbers, $isHindi),
            'invoice_or_order' => $isHindi
                ? 'आपका इनवॉइस/ऑर्डर डॉक्यूमेंट मिल गया है — हमारी टीम इसे चेक करके जल्द ही आपसे संपर्क करेगी।'
                : 'I\'ve received your invoice/order document — our team is reviewing it and will get back to you shortly.',
            default => $this->warmMediaHandoffWithoutAutoRead($isDocument, $isHindi),
        };
    }

    /**
     * @param  list<mixed>  $serialNumbers
     */
    private function deviceSerialMediaHandoffReply(array $serialNumbers, bool $isHindi): string
    {
        $clean = [];
        foreach ($serialNumbers as $serial) {
            if (! is_string($serial) && ! is_int($serial)) {
                continue;
            }
            $token = strtoupper(trim((string) $serial));
            if ($token !== '') {
                $clean[] = $token;
            }
        }
        $clean = array_values(array_unique($clean));

        if (count($clean) === 1) {
            $serial = $clean[0];

            return $isHindi
                ? "आपकी फोटो से डिवाइस का सीरियल नंबर ({$serial}) नोट कर लिया है — हमारी टीम इसे आपके ऑर्डर से चेक करके जल्द ही जवाब देगी।"
                : "I've noted the device serial number ({$serial}) from your photo — our team is checking it against your order and will reply shortly.";
        }

        return $isHindi
            ? 'आपके डिवाइस की फोटो मिल गई है — हमारी टीम सीरियल नंबर चेक करके जल्द ही आपको जवाब देगी।'
            : 'Got the photo of your device — our team is checking the serial number details and will reply shortly.';
    }

    private function warmMediaHandoffWithoutAutoRead(bool $isDocument, bool $isHindi): string
    {
        if ($isDocument) {
            return $isHindi
                ? 'आपका डॉक्यूमेंट मिल गया है — हमारी टीम इसे चेक करके जल्द ही जवाब देगी।'
                : 'Got your document — our team is checking this and will reply shortly.';
        }

        return $isHindi
            ? 'आपकी फोटो मिल गई है — हमारी टीम इसे चेक करके जल्द ही जवाब देगी।'
            : 'Got your photo — our team is checking this and will reply shortly.';
    }

    /**
     * @return null|array{reason: string, reply: string}
     */
    private function resolveSmartMediaReceivedReply(
        WhatsAppCloudMessage $message,
        string $segment,
        ?string $contactName,
    ): ?array {
        $autoRead = data_get($message->raw_payload, WhatsAppMediaAutoReadService::PAYLOAD_KEY);
        if (! is_array($autoRead)) {
            return null;
        }

        $resolved = strtoupper(trim((string) ($autoRead['resolved_order_code'] ?? '')));
        $hasMatchedOrder = $resolved !== '';
        $attachmentType = app(WhatsAppMediaOrderExtractor::class)->normalizeAttachmentType($autoRead['attachment_type'] ?? 'other');
        $isL0 = (bool) ($autoRead['is_l0_device'] ?? false);
        $deviceModel = trim((string) ($autoRead['device_model'] ?? ''));
        $contextBody = trim($this->combineRecentInboundText($message).' '.trim((string) ($message->body ?? '')));
        $isHindi = $this->languageDetector->detect($contextBody)['code'] === 'hi';

        if ($isL0 && ! $hasMatchedOrder) {
            $prefix = $isHindi
                ? 'UIDAI के नए नियमों के अनुसार L0 बायोमेट्रिक डिवाइस अब समर्थित नहीं हैं। आप L1 प्रमाणित डिवाइस खरीद सकते हैं:'
                : 'Under UIDAI rules, L0 biometric devices are no longer supported. You can purchase an L1 certified device here:';

            return [
                'reason' => 'media_l0_upgrade',
                'reply' => trim($prefix."\n\n".$this->configuredQuickReplyBody('buy-fp')),
            ];
        }

        if ($attachmentType === 'invoice_or_order' && $segment === 'non_customer' && ! $hasMatchedOrder) {
            $intro = $isHindi
                ? "हमने इस दस्तावेज़ में कोई RADIUM ऑर्डर नहीं पाया। कृपया अपने मूल विक्रेता से संपर्क करें — उनके पास से आपको मुफ्त सहायता मिल सकती है।\n\nहम Rs. 99 में एक बार की तकनीकी सहायता भी दे सकते हैं:\n".$this->configuredQuickReplyBody('other-invoice-99')
                : "We couldn't find a RADIUM order linked to this document. Please contact your original seller for support.\n\nWe can still help with one-time remote support for Rs. 99:\n".$this->configuredQuickReplyBody('other-invoice-99');

            $rdBody = $this->configuredQuickReplyBody($isHindi ? 'rd-link-hi' : 'rd-link');

            return [
                'reason' => 'media_non_radium_invoice',
                'reply' => trim($intro."\n\n".$rdBody),
            ];
        }

        if ($attachmentType === 'device_serial' && ! $hasMatchedOrder && ! $isL0) {
            $serials = is_array($autoRead['serial_numbers'] ?? null) ? $autoRead['serial_numbers'] : [];
            $serial = '';
            foreach ($serials as $candidate) {
                if (is_string($candidate) || is_int($candidate)) {
                    $token = strtoupper(trim((string) $candidate));
                    if ($token !== '') {
                        $serial = $token;
                        break;
                    }
                }
            }

            if ($deviceModel !== '' || $serial !== '') {
                $firstName = $this->resolveGreetingFirstName((string) $message->wa_id, $contactName);
                $namePart = $firstName !== null ? ($isHindi ? " {$firstName} जी" : " {$firstName}") : '';

                if ($isHindi) {
                    if ($deviceModel !== '' && $serial !== '') {
                        $body = "नमस्ते{$namePart}, आपकी फोटो में {$deviceModel} (सीरियल: {$serial}) दिख रहा है। कृपया बताइए इस डिवाइस में आपको क्या मदद चाहिए?";
                    } elseif ($deviceModel !== '') {
                        $body = "नमस्ते{$namePart}, आपकी फोटो में {$deviceModel} दिख रहा है। कृपया बताइए इस डिवाइस में आपको क्या मदद चाहिए?";
                    } else {
                        $body = "नमस्ते{$namePart}, आपकी फोटो में डिवाइस सीरियल {$serial} दिख रहा है। कृपया बताइए इस डिवाइस में आपको क्या मदद चाहिए?";
                    }
                } else {
                    if ($deviceModel !== '' && $serial !== '') {
                        $body = "Hi{$namePart}, I can see your {$deviceModel} (Serial: {$serial}). Could you please let me know what help you need with this device?";
                    } elseif ($deviceModel !== '') {
                        $body = "Hi{$namePart}, I can see your {$deviceModel}. Could you please let me know what help you need with this device?";
                    } else {
                        $body = "Hi{$namePart}, I can see device serial {$serial} in your photo. Could you please let me know what help you need with this device?";
                    }
                }

                return [
                    'reason' => 'media_device_concern',
                    'reply' => $body,
                ];
            }
        }

        return null;
    }

    private function configuredQuickReplyBody(string $shortcut): string
    {
        foreach (config('whatsapp_cloud.quick_replies', []) as $row) {
            if (! is_array($row)) {
                continue;
            }
            if (($row['shortcut'] ?? '') === $shortcut) {
                return trim((string) ($row['body'] ?? ''));
            }
        }

        return '';
    }

    private function resolveFingerprintAuthTipsReply(string $body, string $normalizedBody): ?string
    {
        if (! $this->matchesFingerprintAuthTroubleReport($normalizedBody)) {
            return null;
        }

        $isHindi = $this->languageDetector->detect($body)['code'] === 'hi'
            || preg_match('/\b(?:nahi|ho raha|finger|fingar|readi|redi)\b/u', $normalizedBody) === 1;

        if ($isHindi) {
            return "कृपया ये आज़माएँ:\n1) स्कैनर का ग्लास साफ़, सूखे कपड़े से धीरे से पोंछें।\n2) हाथ धोकर अच्छी तरह सुखाएँ (अगर उंगलियाँ बहुत सूखी हैं तो थोड़ा लोशन लगाकर बचा हिस्सा पोंछ लें)।\n3) स्कैनर को सीधे काम करने वाले USB पोर्ट में लगाएँ (लूज़ OTG/हब से बचें) और RD Service रीस्टार्ट करें।\n4) अगर अभी भी एरर आए तो एरर का स्क्रीनशॉट भेजें।";
        }

        return "Please try these steps:\n1) Gently clean the scanner glass with a soft dry cloth.\n2) Wash and dry your hands (if fingers are very dry, rub a drop of lotion/oil and wipe off the excess).\n3) Plug the scanner into a direct USB port (avoid loose hubs/OTG cables) and restart RD Service.\n4) If an error still appears, please share a screenshot.";
    }

    private function matchesFingerprintAuthTroubleReport(string $normalizedBody): bool
    {
        if (str_contains($normalizedBody, 'fingerprint not capturing')
            || str_contains($normalizedBody, 'finger scan nahi ho raha')) {
            return true;
        }

        $hasFinger = str_contains($normalizedBody, 'finger') || str_contains($normalizedBody, 'fingar');
        if (! $hasFinger) {
            return false;
        }

        $hasCaptureIssue = str_contains($normalizedBody, 'not ready')
            || str_contains($normalizedBody, 'not redi')
            || str_contains($normalizedBody, 'not capturing')
            || str_contains($normalizedBody, 'fail')
            || str_contains($normalizedBody, 'nahi ho raha');

        if ($hasCaptureIssue) {
            return true;
        }

        $hasReady = str_contains($normalizedBody, 'ready') || str_contains($normalizedBody, 'readi');

        return $hasReady && str_contains($normalizedBody, 'not');
    }

    private function resolveOemServerFollowUpReply(string $normalizedBody, string $waId): ?string
    {
        if (! $this->isOemServerIssueFollowUpMessage($normalizedBody)) {
            return null;
        }

        $latestHuman = WhatsAppCloudMessage::query()
            ->where('wa_id', $waId)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('created_at', '>=', now()->subDay())
            ->orderByDesc('id')
            ->first();

        if ($latestHuman === null || ! $this->mentionsOemServerIssue((string) ($latestHuman->body ?? ''))) {
            return null;
        }

        $isHindi = preg_match('/\b(?:abhi|avi|hai|problem|same)\b/u', $normalizedBody) === 1;

        return $isHindi
            ? 'Hi, abhi OEM server side se temporary issue chal raha hai — jaise hi server normal hota hai ya koi update aata hai, hum aapko turant inform kar denge.'
            : 'Hi, there is still a temporary issue on the OEM server side — as soon as we receive an update or it\'s back to normal, we\'ll inform you right away.';
    }

    private function isOemServerIssueFollowUpMessage(string $normalizedBody): bool
    {
        if (strlen($normalizedBody) > 120) {
            return false;
        }

        foreach (['same problem', 'still same', 'abhi bhi', 'avi v same', 'abhi tak', 'thik hua', 'ok hua'] as $phrase) {
            if (str_contains($normalizedBody, $phrase)) {
                return true;
            }
        }

        return str_contains($normalizedBody, 'same') && str_contains($normalizedBody, 'problem');
    }

    private function mentionsOemServerIssue(string $body): bool
    {
        $normalized = $this->normalizeText($body);
        foreach ([
            'server side',
            'server issue',
            'server down',
            'idemia server',
            'mantra server',
            'morpho server',
            'startek server',
        ] as $phrase) {
            if (str_contains($normalized, $phrase)) {
                return true;
            }
        }

        return false;
    }
}
