<?php

namespace App\Services\WhatsAppCloud;

use App\Models\Order;
use App\Models\WhatsAppAutoReplyRule;
use App\Models\WhatsAppCloudContact;
use App\Models\WhatsAppCloudMessage;
use App\Services\Inbox\InboxReplyLanguageDetector;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;

class WhatsAppCloudQaAutoReplyService
{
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
    ];

    /** @var list<string> */
    private const VAGUE_GREETINGS = [
        'hi',
        'hello',
        'hey',
        'hii',
        'namaste',
        'good morning',
        'good afternoon',
        'good evening',
    ];

    public function __construct(
        private readonly WhatsAppCloudCustomerPhoneMatcher $phoneMatcher,
        private readonly WhatsAppCloudOfflineAutoReplyService $offlineAutoReplyService,
        private readonly InboxReplyLanguageDetector $languageDetector,
    ) {}

    /**
     * @return array{
     *     action: string,
     *     reason?: string,
     *     reply?: string,
     *     rule?: WhatsAppAutoReplyRule,
     *     after_reply_action?: string,
     * }
     */
    public function evaluate(
        string $body,
        string $messageType = 'text',
        string $segment = 'non_customer',
        bool $onlyApproved = true,
    ): array {
        $handoffText = $this->handoffTextForBody($body);

        if (in_array($messageType, self::MEDIA_TYPES, true)) {
            return [
                'action' => 'handoff',
                'reason' => 'media_received',
                'reply' => $handoffText,
            ];
        }

        $normalizedBody = $this->normalizeText($body);

        if ($this->isVagueGreeting($normalizedBody)
            && $this->hasApprovedRulesForSegment($segment, $onlyApproved)) {
            return [
                'action' => 'ask_follow_up',
                'reason' => 'vague_greeting',
                'reply' => (string) config('whatsapp_cloud.qa_auto_reply_greeting_en'),
            ];
        }

        $matchedRule = $this->matchApprovedRule($normalizedBody, $segment, $onlyApproved);
        if ($matchedRule === null) {
            if ($this->matchesSensitiveOrOrderId($normalizedBody, $segment)) {
                return [
                    'action' => 'handoff',
                    'reason' => 'sensitive_or_existing_order',
                    'reply' => $handoffText,
                ];
            }

            return [
                'action' => 'none',
                'reason' => 'no_match',
            ];
        }

        $reply = $this->pickReplyForRule($matchedRule, $body);

        if ($matchedRule->after_reply_action === 'hand_off_to_human') {
            return [
                'action' => 'handoff',
                'rule' => $matchedRule,
                'reply' => $reply,
            ];
        }

        return [
            'action' => 'reply',
            'rule' => $matchedRule,
            'reply' => $reply,
            'after_reply_action' => $matchedRule->after_reply_action,
        ];
    }

    public function processInboundMessage(WhatsAppCloudMessage $message): bool
    {
        if (! config('whatsapp_cloud.enabled') || ! config('whatsapp_cloud.qa_auto_reply_enabled')) {
            return false;
        }

        if ($message->direction !== 'inbound') {
            return false;
        }

        if (WhatsAppCloudContact::query()
            ->where('wa_id', $message->wa_id)
            ->where('is_spam', true)
            ->exists()) {
            return false;
        }

        if (! $this->offlineAutoReplyService->hasLiveSupportAgent()
            && config('whatsapp_cloud.offline_auto_reply_enabled')) {
            return false;
        }

        if ($this->hasRecentHumanOutbound($message)) {
            return false;
        }

        if ($this->hasHumanOutboundSinceInbound($message)) {
            return false;
        }

        if ($this->shouldDeferBurstToNewerInbound($message)) {
            return false;
        }

        $segment = $this->resolveSegment($message);

        if (config('whatsapp_cloud.qa_auto_reply_phase') === 'phase_1' && $segment === 'existing_customer') {
            return false;
        }

        if ($this->autoReplyCountLast24Hours($message) >= (int) config('whatsapp_cloud.qa_auto_reply_max_per_thread_24h', 2)) {
            return false;
        }

        $bodyForMatching = $this->combineRecentInboundText($message);

        $result = $this->evaluate(
            $bodyForMatching,
            (string) ($message->message_type ?? 'text'),
            $segment,
            onlyApproved: true,
        );

        if (($result['action'] ?? 'none') === 'none') {
            return false;
        }

        if (($result['action'] ?? '') === 'handoff') {
            $lockKey = "whatsapp_cloud:qa_handoff:{$message->phone_number_id}:{$message->wa_id}";
            if (! Cache::add($lockKey, true, now()->addHours(24))) {
                return false;
            }
        }

        app(WhatsAppCloudClient::class)->sendText(
            $message->wa_id,
            (string) ($result['reply'] ?? ''),
            isAutoReply: true,
            preserveWaId: true,
        );

        if (isset($result['rule']) && $result['rule'] instanceof WhatsAppAutoReplyRule) {
            $result['rule']->increment('hit_count');
            $result['rule']->forceFill(['last_hit_at' => now()])->save();
        }

        return true;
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
            ->exists();

        return $exists ? 'existing_customer' : 'non_customer';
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

        return $bestScore > 0 ? $bestRule : null;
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

    private function matchesSensitiveOrOrderId(string $normalizedBody, string $segment): bool
    {
        foreach (self::SENSITIVE_KEYWORDS as $keyword) {
            if (str_contains($normalizedBody, $keyword)) {
                return true;
            }
        }

        if ($segment === 'non_customer' && preg_match('/\b(RDS|RBP|RB)\d{3,}\b/i', $normalizedBody) === 1) {
            return true;
        }

        return false;
    }

    private function isVagueGreeting(string $normalizedBody): bool
    {
        if ($normalizedBody === '') {
            return false;
        }

        return in_array($normalizedBody, self::VAGUE_GREETINGS, true);
    }

    /**
     * @param  Builder<WhatsAppAutoReplyRule>  $query
     */
    private function applyConfigPhaseFilter($query): void
    {
        $phase = (string) config('whatsapp_cloud.qa_auto_reply_phase', 'phase_1');
        if ($phase === 'phase_1') {
            $query->where('phase', 'phase_1');
        }
    }

    private function normalizeText(string $text): string
    {
        $text = mb_strtolower(trim($text));
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return $text;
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
        return WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'outbound')
            ->where('is_auto_reply', false)
            ->where('created_at', '>=', now()->subDay())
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

        $inbounds = WhatsAppCloudMessage::query()
            ->where('wa_id', $message->wa_id)
            ->where('direction', 'inbound')
            ->where('message_type', 'text')
            ->where('created_at', '>=', $windowStart)
            ->where('created_at', '<=', $anchor)
            ->where('id', '<=', $message->id)
            ->orderBy('id')
            ->get();

        $chunks = [];
        foreach ($inbounds as $inbound) {
            $body = trim((string) ($inbound->body ?? ''));
            if ($body !== '') {
                $chunks[] = $body;
            }
        }

        return trim(implode(' ', $chunks));
    }
}
