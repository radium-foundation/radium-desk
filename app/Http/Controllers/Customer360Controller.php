<?php

namespace App\Http\Controllers;

use App\Enums\RadiumBoxSyncTrigger;
use App\Http\Requests\Customer360AIWorkbenchAuditRequest;
use App\Http\Requests\Customer360ExecutiveSummaryTranslationRequest;
use App\Models\Incident;
use App\Models\Order;
use App\Models\User;
use App\Services\AI\AIWorkbenchAuditService;
use App\Services\AI\IRAExecutiveSummaryTranslationService;
use App\Services\Customer360\Customer360DrawerProfiler;
use App\Services\Customer360\Customer360HardwareTrackingRefreshService;
use App\Services\Customer360\Customer360HardwareTrackingShareService;
use App\Services\Customer360Service;
use App\Services\IncomingEmail\IncomingEmailConversationService;
use App\Services\IncomingEmail\IncomingEmailWorkspaceReadState;
use App\Services\OutgoingEmail\OutgoingEmailReplyService;
use App\Services\RadiumBox\RadiumBoxAutoSyncTriggerService;
use App\Services\RadiumBox\RadiumBoxOrderEnrichmentService;
use App\Services\Wallet\WalletLedgerReadService;
use App\Support\Customer360\Customer360IncidentResolver;
use App\Support\Finance\WalletLedgerAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class Customer360Controller extends Controller
{
    public function __construct(
        private readonly Customer360Service $customer360Service,
        private readonly AIWorkbenchAuditService $workbenchAuditService,
        private readonly IRAExecutiveSummaryTranslationService $executiveSummaryTranslationService,
        private readonly RadiumBoxOrderEnrichmentService $radiumBoxOrderEnrichmentService,
        private readonly RadiumBoxAutoSyncTriggerService $radiumBoxAutoSyncTriggerService,
        private readonly IncomingEmailConversationService $incomingEmailConversationService,
        private readonly OutgoingEmailReplyService $outgoingEmailReplyService,
        private readonly WalletLedgerReadService $walletLedgerReadService,
        private readonly Customer360HardwareTrackingRefreshService $hardwareTrackingRefreshService,
        private readonly Customer360HardwareTrackingShareService $hardwareTrackingShareService,
        private readonly Customer360IncidentResolver $customer360IncidentResolver,
    ) {}

    public function show(Incident $incident, ?Request $request = null): Response
    {
        $request ??= request();

        $this->authorize('view', $incident);

        $incident->loadMissing('order');
        $this->maybeTriggerRadiumBoxSync($incident);

        $profiler = new Customer360DrawerProfiler;
        $startedAt = microtime(true);

        $historicalInvoice = $request->string('historical_invoice')->trim()->toString();

        $context = [
            'live_incoming_call' => $request->boolean('cw'),
            'call_id' => $request->string('call_id')->toString() ?: null,
            'historical_invoice' => $historicalInvoice !== '' ? $historicalInvoice : null,
        ];

        $data = $profiler->measure(
            'drawer_data',
            fn () => $this->customer360Service->drawerData($incident, $context),
        );
        $html = $profiler->measure('render', fn () => view('customer-360.drawer-content', $data)->render());

        Log::info('customer360.drawer.open', [
            'incident_id' => $incident->id,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            'sections' => $profiler->timings(),
            'conversation_workspace' => (bool) ($data['conversationWorkspace']['active'] ?? false),
        ]);

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function showForOrder(Order $order): Response
    {
        $incident = $this->customer360IncidentResolver->incidentForOrderCustomer360($order);

        if ($incident === null) {
            abort(404, 'No service case found for this order.');
        }

        return $this->show($incident);
    }

    public function hardwareTrackingRefresh(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $result = $this->hardwareTrackingRefreshService->requestRefresh(
            $incident,
            $this->authenticatedUser(),
        );

        $statusCode = match ($result['status']) {
            Customer360HardwareTrackingRefreshService::STATUS_ACCEPTED => 202,
            Customer360HardwareTrackingRefreshService::STATUS_COOLDOWN => 429,
            Customer360HardwareTrackingRefreshService::STATUS_FORBIDDEN => 403,
            default => 422,
        };

        return response()->json($result, $statusCode);
    }

    public function hardwareTrackingEmail(Request $request, Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        try {
            $result = $this->hardwareTrackingShareService->email($incident, $this->authenticatedUser());
        } catch (ValidationException $exception) {
            $status = collect($exception->errors())->has('hardware')
                ? 403
                : 422;

            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?: 'Unable to email the tracking update.',
            ], $status);
        }

        return response()->json($result);
    }

    public function hardwareTrackingWhatsApp(Request $request, Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        try {
            $result = $this->hardwareTrackingShareService->whatsapp($incident, $this->authenticatedUser());
        } catch (ValidationException $exception) {
            $status = collect($exception->errors())->has('hardware')
                ? 403
                : 422;

            return response()->json([
                'success' => false,
                'message' => collect($exception->errors())->flatten()->first() ?: 'Unable to send the tracking update on WhatsApp.',
            ], $status);
        }

        return response()->json($result);
    }

    public function radiumBoxSync(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $incident->loadMissing('order');
        $order = $incident->order;

        if ($order === null) {
            return response()->json([
                'success' => false,
                'message' => 'Service case is not linked to an order.',
            ], 422);
        }

        if ($order->isInquiryOrder()) {
            return response()->json([
                'success' => false,
                'message' => 'RadiumBox enrichment is not available for enquiry cases.',
            ], 422);
        }

        $result = $this->radiumBoxOrderEnrichmentService->manualSync(
            $order,
            $this->authenticatedUser(),
        );

        if (! $result->success) {
            return response()->json([
                'success' => false,
                'message' => $result->message,
            ], 422);
        }

        return response()->json([
            'success' => true,
            'message' => $result->message,
            'device_html' => $this->renderDeviceSection($incident->fresh(['order.deviceModel'])),
        ]);
    }

    public function emailThread(Incident $incident, Request $request): JsonResponse
    {
        $this->authorize('view', $incident);

        $incident->loadMissing('order');

        return response()->json(
            $this->incomingEmailConversationService->threadForIncident(
                $incident,
                $this->authenticatedUser(),
                [
                    'limit' => $request->integer('limit', IncomingEmailConversationService::DEFAULT_LIMIT),
                    'before_at' => $request->query('before_at'),
                    'before_id' => $request->query('before_id'),
                    'before_direction' => $request->query('before_direction'),
                    'since_at' => $request->query('since_at'),
                    'since_id' => $request->query('since_id'),
                    'since_direction' => $request->query('since_direction'),
                ],
            ),
        );
    }

    public function markEmailThreadRead(Incident $incident, Request $request): JsonResponse
    {
        $this->authorize('view', $incident);

        $validated = $request->validate([
            'latest_inbound_id' => ['nullable', 'integer', 'min:1'],
        ]);

        $latestInboundId = (int) ($validated['latest_inbound_id'] ?? 0);

        if ($latestInboundId > 0) {
            app(IncomingEmailWorkspaceReadState::class)->markRead(
                $this->authenticatedUser(),
                $incident,
                $latestInboundId,
            );
        }

        return response()->json([
            'unread_inbound_count' => app(IncomingEmailWorkspaceReadState::class)
                ->unreadInboundCount($incident, $this->authenticatedUser()),
        ]);
    }

    public function sendCaseEmail(Request $request, Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $validated = $request->validate([
            'subject' => ['required', 'string', 'max:998'],
            'body_html' => ['required', 'string'],
            'template_key' => ['nullable', 'string', 'max:64'],
        ]);

        try {
            $outgoing = $this->outgoingEmailReplyService->sendStandalone(
                $this->authenticatedUser(),
                $incident,
                (string) $validated['subject'],
                (string) $validated['body_html'],
                isset($validated['template_key']) ? (string) $validated['template_key'] : null,
            );
        } catch (HttpException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            report($exception);

            return response()->json([
                'message' => 'Failed to send email.',
                'error' => $exception->getMessage(),
            ], 422);
        }

        return response()->json([
            'message' => 'Email sent.',
            'outgoing_email_message' => [
                'id' => $outgoing->id,
                'status' => $outgoing->status->value,
                'subject' => $outgoing->subject,
                'to_email' => $outgoing->to_email,
                'mailbox' => $outgoing->mailbox,
                'template_key' => $outgoing->template_key,
                'in_reply_to_incoming_email_message_id' => $outgoing->in_reply_to_incoming_email_message_id,
                'sent_at' => $outgoing->sent_at?->toIso8601String(),
            ],
        ]);
    }

    public function device(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $payload = $this->customer360Service->devicePayload($incident);

        return response()->json([
            'html' => $this->renderDeviceSectionFromPayload($payload),
            'should_poll_sync' => (bool) ($payload['device']['should_poll_sync'] ?? false),
        ]);
    }

    private function renderDeviceSection(Incident $incident): string
    {
        return $this->renderDeviceSectionFromPayload(
            $this->customer360Service->devicePayload($incident)
        );
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function renderDeviceSectionFromPayload(array $payload): string
    {
        return view('customer-360.partials.device-section', [
            'device' => $payload['device'],
            'sync_history' => $payload['sync_history'],
        ])->render();
    }

    private function authenticatedUser(): User
    {
        $user = request()->user();

        if ($user === null) {
            abort(403);
        }

        return $user;
    }

    public function aiWorkbench(Incident $incident, Request $request): JsonResponse
    {
        $this->authorize('view', $incident);

        $startedAt = microtime(true);

        if ($request->query('scope') === 'workbench') {
            $workbench = $this->customer360Service->refreshAiWorkbench($incident);

            Log::info('customer360.drawer.ai_workbench_refresh', [
                'incident_id' => $incident->id,
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            ]);

            return response()->json([
                'generated_at' => now()->toIso8601String(),
                'html' => view('customer-360.partials.ai-workbench', [
                    'workbench' => $workbench,
                    'incident' => $incident,
                ])->render(),
            ]);
        }

        $payload = $this->customer360Service->aiTabPayload($incident);

        Log::info('customer360.drawer.ai_tab', [
            'incident_id' => $incident->id,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        return response()->json([
            'generated_at' => now()->toIso8601String(),
            'html' => $payload['html'],
        ]);
    }

    public function executiveSummary(Incident $incident): JsonResponse
    {
        $this->authorize('view', $incident);

        $startedAt = microtime(true);
        $payload = $this->customer360Service->executiveSummaryPayload($incident);

        Log::info('customer360.drawer.executive_summary', [
            'incident_id' => $incident->id,
            'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
        ]);

        return response()->json($payload);
    }

    public function auditWorkbench(Incident $incident, Customer360AIWorkbenchAuditRequest $request): JsonResponse
    {
        $this->authorize('view', $incident);

        $validated = $request->validated();
        $metadata = array_filter([
            'content_length' => $validated['content_length'] ?? null,
            'content_hash' => $validated['content_hash'] ?? null,
        ], fn (mixed $value): bool => $value !== null);

        match ($validated['action']) {
            'viewed' => $this->workbenchAuditService->recordViewed(
                $incident,
                $request->user()?->id,
                $validated['artifact_key'],
                $request,
                $metadata,
            ),
            'copied' => $this->workbenchAuditService->recordCopied(
                $incident,
                $request->user()?->id,
                $validated['artifact_key'],
                $request,
                $metadata,
            ),
            'inserted' => $this->workbenchAuditService->recordInserted(
                $incident,
                $request->user()?->id,
                $validated['artifact_key'],
                (string) ($validated['target'] ?? 'editor'),
                $request,
                $metadata,
            ),
        };

        return response()->json(['status' => 'ok']);
    }

    public function translateExecutiveSummary(
        Incident $incident,
        Customer360ExecutiveSummaryTranslationRequest $request,
    ): JsonResponse {
        $this->authorize('view', $incident);

        $validated = $request->validated();

        return response()->json(
            $this->executiveSummaryTranslationService->translatePayloadToHindi($validated),
        );
    }

    public function walletLedger(Incident $incident, Request $request): Response|JsonResponse
    {
        $this->authorize('view', $incident);
        abort_unless(WalletLedgerAccess::allows($request->user()), 403);

        $validated = $request->validate([
            'cursor' => ['nullable', 'string', 'max:512'],
            'type' => ['nullable', 'string', 'in:all,credit,debit,reversal'],
            'business_reference' => ['nullable', 'string', 'max:191'],
        ]);

        $loadTab = $request->query('tab') === '1' && ! $request->filled('cursor');

        try {
            $ledger = $this->walletLedgerReadService->forIncident($incident, $this->authenticatedUser(), $validated);
        } catch (\RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }

        $html = view('customer-360.partials.wallet-tab', [
            'ledger' => $ledger,
            'incident' => $incident,
            'filters' => $validated,
            'loadMoreUrl' => route('dashboard.service-cases.customer-360.wallet-ledger', $incident),
        ])->render();

        if ($loadTab || $request->wantsJson()) {
            return response()->json(['html' => $html]);
        }

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    public function timeline(Incident $incident, Request $request): Response|JsonResponse
    {
        $this->authorize('view', $incident);

        $offset = max(0, (int) $request->query('offset', 0));
        $query = filled($request->query('q')) ? trim((string) $request->query('q')) : null;
        $loadTab = $request->query('tab') === '1' && $offset === 0;

        if ($loadTab && $request->wantsJson()) {
            $startedAt = microtime(true);
            $payload = $this->customer360Service->timelineTabPayload($incident, $offset, $query);

            Log::info('customer360.drawer.timeline_tab', [
                'incident_id' => $incident->id,
                'duration_ms' => round((microtime(true) - $startedAt) * 1000, 2),
            ]);

            return response()->json([
                'html' => $payload['html'],
                'has_more' => $payload['timeline']->hasMore,
                'loaded_count' => $payload['timeline']->loadedCount,
            ]);
        }

        $payload = $this->customer360Service->timelinePayload($incident, $offset, $query);

        if ($request->wantsJson()) {
            return response()->json([
                'html' => $payload['html'],
                'has_more' => $payload['timeline']->hasMore,
                'loaded_count' => $payload['timeline']->loadedCount,
            ]);
        }

        $html = view('customer-360.partials.timeline-page', [
            'viewModel' => $payload['timeline'],
            'businessTimeline' => $payload['business'] ?? false,
            'loadMoreUrl' => route('dashboard.service-cases.customer-360.timeline', $incident),
            'timelineQuery' => $query,
        ])->render();

        return response($html, 200, ['Content-Type' => 'text/html; charset=UTF-8']);
    }

    private function maybeTriggerRadiumBoxSync(Incident $incident): void
    {
        $order = $incident->order;

        if ($order === null) {
            return;
        }

        $this->radiumBoxAutoSyncTriggerService->maybeDispatch(
            $order,
            RadiumBoxSyncTrigger::Customer360Open,
        );
    }
}
