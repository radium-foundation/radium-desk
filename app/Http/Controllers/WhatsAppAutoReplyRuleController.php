<?php

namespace App\Http\Controllers;

use App\Models\WhatsAppAutoReplyRule;
use App\Services\AuditLogService;
use App\Services\WhatsAppCloud\WhatsAppAutoReplyUnmatchedQueryService;
use App\Services\WhatsAppCloud\WhatsAppAutoReplyUrlAllowlist;
use App\Services\WhatsAppCloud\WhatsAppCloudQaAutoReplyService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class WhatsAppAutoReplyRuleController extends Controller
{
    /**
     * @var list<string>
     */
    private const AFTER_REPLY_ACTIONS = ['wait_for_customer', 'ask_follow_up', 'hand_off_to_human'];

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly WhatsAppAutoReplyUrlAllowlist $autoReplyUrlAllowlist,
    ) {}

    public function index(Request $request, WhatsAppAutoReplyUnmatchedQueryService $unmatchedService): View
    {
        $search = trim((string) $request->query('q', ''));
        $phaseFilter = (string) $request->query('phase', '');
        $segmentFilter = (string) $request->query('segment', '');
        $approvalFilter = (string) $request->query('approval', '');
        $sort = (string) $request->query('sort', 'hits_desc');

        $query = WhatsAppAutoReplyRule::query();
        $this->applyListFilters($query, $search, $phaseFilter, $segmentFilter, $approvalFilter);
        $this->applyListSort($query, $sort);

        $allRules = WhatsAppAutoReplyRule::query()->get();

        return view('whatsapp-cloud.auto-replies.index', [
            'rules' => $query->get(),
            'phaseFilter' => $phaseFilter,
            'segmentFilter' => $segmentFilter,
            'approvalFilter' => $approvalFilter,
            'search' => $search,
            'sort' => $sort,
            'totalRules' => $allRules->count(),
            'approvedRules' => $allRules->where('is_approved', true)->count(),
            'totalHits' => (int) $allRules->sum('hit_count'),
            'zeroHitRules' => $allRules->where('hit_count', 0)->count(),
            'shortLinksEnabled' => (bool) config('short_links.enabled', false),
            'topUnmatched' => $unmatchedService->topUnmatchedLastDays(7, 20),
            'masterEnabled' => (bool) config('whatsapp_cloud.qa_auto_reply_enabled'),
            'supervisedKeepNeedsReply' => (bool) config('whatsapp_cloud.qa_auto_reply_supervised_keep_needs_reply', true),
            'afterReplyActions' => self::AFTER_REPLY_ACTIONS,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validatedRulePayload($request);
        $rule = WhatsAppAutoReplyRule::query()->create($data);

        $this->auditLogService->log(
            userId: $request->user()?->id,
            event: 'whatsapp_auto_reply_rule.created',
            auditable: $rule,
            newValues: $this->auditSnapshot($rule),
            request: $request,
        );

        return redirect()
            ->route('whatsapp-cloud.auto-replies.index')
            ->with('status', 'Auto-reply rule created.');
    }

    public function update(Request $request, WhatsAppAutoReplyRule $rule): RedirectResponse
    {
        $oldValues = $this->auditSnapshot($rule);
        $data = $this->validatedRulePayload($request);
        $rule->fill($data)->save();

        $this->auditLogService->log(
            userId: $request->user()?->id,
            event: 'whatsapp_auto_reply_rule.updated',
            auditable: $rule,
            oldValues: $oldValues,
            newValues: $this->auditSnapshot($rule),
            request: $request,
        );

        return redirect()
            ->route('whatsapp-cloud.auto-replies.index')
            ->with('status', 'Auto-reply rule updated.');
    }

    public function destroy(Request $request, WhatsAppAutoReplyRule $rule): RedirectResponse
    {
        $this->auditLogService->log(
            userId: $request->user()?->id,
            event: 'whatsapp_auto_reply_rule.deleted',
            auditable: $rule,
            oldValues: $this->auditSnapshot($rule),
            request: $request,
        );

        $rule->delete();

        return redirect()
            ->route('whatsapp-cloud.auto-replies.index')
            ->with('status', 'Auto-reply rule deleted.');
    }

    public function toggleApproval(Request $request, WhatsAppAutoReplyRule $rule): RedirectResponse
    {
        $approve = ! $rule->is_approved;
        $oldValues = ['is_approved' => $rule->is_approved];

        $rule->forceFill([
            'is_approved' => $approve,
            'approved_by' => $approve ? $request->user()?->id : null,
            'approved_at' => $approve ? now() : null,
        ])->save();

        $this->auditLogService->log(
            userId: $request->user()?->id,
            event: 'whatsapp_auto_reply_rule.approval_toggled',
            auditable: $rule,
            oldValues: $oldValues,
            newValues: ['is_approved' => $rule->is_approved],
            request: $request,
        );

        return redirect()
            ->route('whatsapp-cloud.auto-replies.index')
            ->with('status', $approve ? 'Rule approved for matching.' : 'Rule unapproved.');
    }

    public function test(Request $request, WhatsAppCloudQaAutoReplyService $qaService): JsonResponse
    {
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:5000'],
            'message_type' => ['nullable', 'string', 'max:32'],
            'segment' => ['nullable', Rule::in(['non_customer', 'existing_customer'])],
            'only_approved' => ['nullable', 'boolean'],
            'wa_id' => ['nullable', 'string', 'max:32'],
            'contact_name' => ['nullable', 'string', 'max:255'],
        ]);

        $segment = (string) ($validated['segment'] ?? 'non_customer');
        $onlyApproved = $request->boolean('only_approved', true);

        $result = $qaService->evaluate(
            $validated['body'],
            (string) ($validated['message_type'] ?? 'text'),
            $segment,
            $onlyApproved,
            waId: isset($validated['wa_id']) ? (string) $validated['wa_id'] : null,
            contactName: isset($validated['contact_name']) ? (string) $validated['contact_name'] : null,
        );

        $rule = $result['rule'] ?? null;

        return response()->json([
            'action' => $result['action'] ?? 'none',
            'reason' => $result['reason'] ?? null,
            'reply' => $result['reply'] ?? null,
            'after_reply_action' => $result['after_reply_action'] ?? null,
            'rule' => $rule ? [
                'id' => $rule->id,
                'code' => $rule->code,
                'category' => $rule->category,
                'is_approved' => $rule->is_approved,
            ] : null,
        ]);
    }

    private function applyListFilters(
        Builder $query,
        string $search,
        string $phaseFilter,
        string $segmentFilter,
        string $approvalFilter,
    ): void {
        if ($phaseFilter !== '') {
            $query->where('phase', $phaseFilter);
        }

        if ($segmentFilter !== '') {
            $query->where('segment', $segmentFilter);
        }

        if ($approvalFilter === 'approved') {
            $query->where('is_approved', true);
        } elseif ($approvalFilter === 'pending') {
            $query->where('is_approved', false);
        }

        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(function (Builder $sub) use ($like): void {
                $sub->where('code', 'like', $like)
                    ->orWhere('category', 'like', $like)
                    ->orWhere('reply_en', 'like', $like)
                    ->orWhere('reply_hi', 'like', $like)
                    ->orWhere('trigger_phrases', 'like', $like);
            });
        }
    }

    private function applyListSort(Builder $query, string $sort): void
    {
        match ($sort) {
            'code_asc' => $query->orderBy('code'),
            'last_hit_desc' => $query->orderByDesc('last_hit_at')->orderByDesc('hit_count'),
            'zero_hits_first' => $query->orderBy('hit_count')->orderBy('code'),
            default => $query->orderByDesc('hit_count')->orderBy('code'),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function validatedRulePayload(Request $request): array
    {
        $validated = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'phase' => ['required', Rule::in(['phase_1', 'phase_2'])],
            'segment' => ['required', Rule::in(['non_customer', 'existing_customer'])],
            'category' => ['required', 'string', 'max:120'],
            'trigger_phrases' => ['required', 'string', 'max:10000'],
            'reply_en' => ['required', 'string', 'max:5000'],
            'reply_hi' => ['nullable', 'string', 'max:5000'],
            'after_reply_action' => ['required', Rule::in(self::AFTER_REPLY_ACTIONS)],
            'team_notes' => ['nullable', 'string', 'max:10000'],
        ]);

        $this->autoReplyUrlAllowlist->assertRepliesOnlyApprovedUrls(
            $validated['reply_en'],
            $validated['reply_hi'] ?? null,
        );

        return [
            'code' => $validated['code'],
            'phase' => $validated['phase'],
            'segment' => $validated['segment'],
            'category' => $validated['category'],
            'trigger_phrases' => $this->parseTriggerPhrases($validated['trigger_phrases']),
            'reply_en' => $validated['reply_en'],
            'reply_hi' => $validated['reply_hi'] ?? null,
            'after_reply_action' => $validated['after_reply_action'],
            'team_notes' => $validated['team_notes'] ?? null,
        ];
    }

    /**
     * @return list<string>
     */
    private function parseTriggerPhrases(string $raw): array
    {
        $parts = preg_split('/[\r\n,]+/', $raw) ?: [];
        $phrases = [];

        foreach ($parts as $part) {
            $phrase = trim($part);
            if ($phrase !== '') {
                $phrases[] = $phrase;
            }
        }

        return array_values(array_unique($phrases));
    }

    /**
     * @return array<string, mixed>
     */
    private function auditSnapshot(WhatsAppAutoReplyRule $rule): array
    {
        return [
            'reply_en' => $rule->reply_en,
            'reply_hi' => $rule->reply_hi,
            'trigger_phrases' => $rule->trigger_phrases,
            'is_approved' => $rule->is_approved,
        ];
    }
}
