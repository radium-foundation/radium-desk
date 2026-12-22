<?php

namespace App\Services\Bonvoice;

use App\Enums\BonvoiceCallAlertType;
use App\Enums\RadiumBoxSyncTrigger;
use App\Models\BonvoiceCallAlert;
use App\Models\BonvoiceCallEvent;
use App\Models\Order;
use App\Models\User;
use App\Notifications\IncomingCallAssistNotification;
use App\Services\Alerts\IncomingCallTelegramMessageBuilder;
use App\Services\Alerts\OperatorAlertCatalog;
use App\Services\Alerts\OperatorAlertDispatcher;
use App\Services\ConversationWorkspace\ConversationWorkspaceBootstrapService;
use App\Services\DashboardBroadcastService;
use App\Services\HybridRealtime\HybridRealtimeNotificationBroadcaster;
use App\Services\RadiumBox\RadiumBoxAutoSyncTriggerService;
use App\Support\Bonvoice\BonvoiceIncomingCallInteractionBuilder;
use App\Support\BonvoiceCallStatuses;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use Throwable;

class BonvoiceLiveCallAssistService
{
    public function __construct(
        private readonly BonvoiceAgentResolver $agentResolver,
        private readonly BonvoiceInboundCustomerResolver $customerResolver,
        private readonly RadiumBoxAutoSyncTriggerService $radiumBoxAutoSyncTriggerService,
        private readonly DashboardBroadcastService $dashboardBroadcastService,
        private readonly OperatorAlertDispatcher $operatorAlertDispatcher,
        private readonly OperatorAlertCatalog $operatorAlertCatalog,
        private readonly IncomingCallTelegramMessageBuilder $incomingCallTelegramMessageBuilder,
        private readonly HybridRealtimeNotificationBroadcaster $hybridRealtimeBroadcaster,
        private readonly BonvoiceIncomingCallLatency $incomingCallLatency,
        private readonly ConversationWorkspaceBootstrapService $conversationWorkspaceBootstrap,
    ) {}

    public function maybeNotify(BonvoiceCallEvent $event): ?BonvoiceCallAlert
    {
        if (! $this->isInbound($event)) {
            return null;
        }

        if (! BonvoiceCallStatuses::isLiveAssistEligibleCall($event->status, $event->call_type)) {
            return null;
        }

        if (BonvoiceCallAlert::query()->where('call_id', $event->call_id)->exists()) {
            return null;
        }

        $this->incomingCallLatency->setCallId($event->call_id);

        /** @var array{agent: ?User, match: ?array{alert_type: BonvoiceCallAlertType, customer_phone: ?string, order_id: ?int, order_label: ?string, incident_id: ?int}} $resolved */
        $resolved = $this->incomingCallLatency->measure(
            BonvoiceIncomingCallLatency::STAGE_RESOLVE,
            function () use ($event): array {
                $agent = $this->agentResolver->resolveUserForCall($event);

                if ($agent === null) {
                    return ['agent' => null, 'match' => null];
                }

                return [
                    'agent' => $agent,
                    'match' => $this->customerResolver->resolve($event->customer_phone),
                ];
            },
        );

        $agent = $resolved['agent'];
        $match = $resolved['match'];

        if ($agent === null || $match === null) {
            return null;
        }

        try {
            $alert = BonvoiceCallAlert::query()->create([
                'bonvoice_call_event_id' => $event->id,
                'call_id' => $event->call_id,
                'user_id' => $agent->id,
                'alert_type' => $match['alert_type'],
                'customer_phone' => $match['customer_phone'],
                'order_id' => $match['order_id'],
                'incident_id' => $match['incident_id'],
                'notified_at' => now(),
            ]);
        } catch (QueryException $exception) {
            if ($this->isDuplicateCallAlert($exception)) {
                return null;
            }

            throw $exception;
        }

        $alert->loadMissing(['order', 'incident']);

        $this->maybeTriggerRadiumBoxSync($match);

        $this->hybridRealtimeBroadcaster->broadcastIncomingCall($agent, $alert);
        $this->incomingCallLatency->measure(
            BonvoiceIncomingCallLatency::STAGE_SIDE_PATHS,
            fn () => $this->sendNotificationSafely($agent, $alert),
        );

        return $alert;
    }

    public function maybeBroadcastAnsweredAutoOpen(
        BonvoiceCallEvent $event,
        ?string $previousStatus,
        ?string $previousCallType = null,
    ): void {
        if (! config('bonvoice.auto_open_customer360')) {
            return;
        }

        if (! BonvoiceCallStatuses::isInbound($event->direction)) {
            return;
        }

        if (! BonvoiceCallStatuses::transitionedToAnswered(
            $previousStatus,
            $event->status,
            $previousCallType,
            $event->call_type,
        )) {
            return;
        }

        if ($previousStatus === null && $previousCallType === null) {
            return;
        }

        $alert = BonvoiceCallAlert::query()
            ->where('call_id', $event->call_id)
            ->with(['order', 'incident', 'user'])
            ->first();

        if ($alert === null) {
            if (config('app.debug')) {
                Log::debug('bonvoice.auto_open_customer360.skipped_no_alert', [
                    'call_id' => $event->call_id,
                ]);
            }

            return;
        }

        $agent = $alert->user ?? $this->agentResolver->resolveUserForCall($event);

        if ($agent === null) {
            return;
        }

        if ($alert->alert_type === BonvoiceCallAlertType::UnknownCaller) {
            $bootstrapped = $this->conversationWorkspaceBootstrap
                ->ensureIncidentForUnknownAnsweredCall($alert, $event, $agent);

            if ($bootstrapped === null) {
                if (config('app.debug')) {
                    Log::debug('bonvoice.auto_open_customer360.skipped_unknown_customer', [
                        'call_id' => $event->call_id,
                    ]);
                }

                return;
            }

            $alert = $bootstrapped;
        }

        if ($alert->incident_id === null) {
            if (config('app.debug')) {
                Log::debug('bonvoice.auto_open_customer360.skipped_no_incident', [
                    'call_id' => $event->call_id,
                ]);
            }

            return;
        }

        $conversationWorkspace = $this->conversationWorkspaceBootstrap
            ->shouldOpenConversationWorkspace($alert);

        $interaction = BonvoiceIncomingCallInteractionBuilder::fromAlert(
            $alert,
            'answered',
            $conversationWorkspace,
        );

        $this->dashboardBroadcastService->incomingCallInteraction($agent, $interaction);

        if (config('app.debug')) {
            Log::debug('bonvoice.auto_open_customer360.broadcast', [
                'call_id' => $event->call_id,
                'incident_id' => $alert->incident_id,
                'user_id' => $agent->id,
                'conversation_workspace' => $conversationWorkspace,
            ]);
        }
    }

    /**
     * Dismiss the ringing popup when the inbound call ends without answer.
     * Independent of auto-open — popup lifecycle ends with the ringing interaction.
     */
    public function maybeBroadcastMissedPopupDismiss(
        BonvoiceCallEvent $event,
        ?string $previousStatus,
        ?string $previousCallType = null,
    ): void {
        if (! BonvoiceCallStatuses::isInbound($event->direction)) {
            return;
        }

        if (! BonvoiceCallStatuses::transitionedToMissed($previousStatus, $event->status)) {
            return;
        }

        $hadPriorRingingOrAnswer = $previousStatus !== null
            || BonvoiceCallStatuses::isRingingCall($previousStatus, $previousCallType)
            || BonvoiceCallStatuses::isAnsweredCall($previousStatus, $previousCallType);

        if (! $hadPriorRingingOrAnswer) {
            return;
        }

        $alert = BonvoiceCallAlert::query()
            ->where('call_id', $event->call_id)
            ->with(['order', 'incident', 'user'])
            ->first();

        if ($alert === null) {
            return;
        }

        $agent = $alert->user ?? $this->agentResolver->resolveUserForCall($event);

        if ($agent === null) {
            return;
        }

        $interaction = BonvoiceIncomingCallInteractionBuilder::fromAlert($alert, 'missed');

        $this->dashboardBroadcastService->incomingCallInteraction($agent, $interaction);

        if (config('app.debug')) {
            Log::debug('bonvoice.incoming_call_popup.missed_dismiss', [
                'call_id' => $event->call_id,
                'user_id' => $agent->id,
                'status' => $event->status,
            ]);
        }
    }

    private function sendNotificationSafely(User $agent, BonvoiceCallAlert $alert): void
    {
        try {
            if ($this->hybridRealtimeBroadcaster->operatorAlertsEnabled() || config('operator_alerts.enabled')) {
                $this->dispatchOperatorAlert($agent, $alert);

                return;
            }

            if (config('desk_notification_routing.ivr_persistent_bell_enabled')) {
                $agent->notify(new IncomingCallAssistNotification($alert));
            }
        } catch (Throwable $exception) {
            Log::error('[BonVoice Live Call Assist] Notification failed', [
                'call_id' => $alert->call_id,
                'user_id' => $agent->id,
                'bonvoice_call_alert_id' => $alert->id,
                'message' => $exception->getMessage(),
                'exception' => $exception::class,
            ]);
        }
    }

    private function dispatchOperatorAlert(User $agent, BonvoiceCallAlert $alert): void
    {
        $historyNotification = new IncomingCallAssistNotification($alert);
        $payload = $historyNotification->toArray($agent);

        $operatorAlert = $this->operatorAlertCatalog->make(
            eventType: OperatorAlertCatalog::EVENT_INCOMING_CALL,
            title: (string) ($payload['title'] ?? 'Incoming Call'),
            message: (string) ($payload['message'] ?? ''),
            actionUrl: (string) ($payload['url'] ?? route('dashboard')),
            entityType: 'call',
            entityId: $alert->call_id,
            deduplicationKey: 'ivr:call:'.$alert->call_id,
            interaction: is_array($payload['interaction'] ?? null) ? $payload['interaction'] : null,
        );

        $persistHistory = (bool) config('desk_notification_routing.ivr_persistent_bell_enabled');

        $this->operatorAlertDispatcher->dispatch(
            alert: $operatorAlert,
            recipients: $agent,
            historyNotification: $historyNotification,
            persistHistory: $persistHistory,
            deliverTelegram: true,
            telegramMessage: $this->incomingCallTelegramMessageBuilder->build(
                $alert,
                $operatorAlert->actionUrl,
            ),
        );
    }

    private function isDuplicateCallAlert(QueryException $exception): bool
    {
        $errorCode = (string) ($exception->errorInfo[1] ?? '');

        return in_array($errorCode, ['1062', '19', '2067', '1555'], true);
    }

    private function isInbound(BonvoiceCallEvent $event): bool
    {
        $direction = strtolower((string) $event->direction);

        return in_array($direction, ['inbound', 'in', 'incoming'], true);
    }

    /**
     * @param  array{
     *     alert_type: BonvoiceCallAlertType,
     *     customer_phone: ?string,
     *     order_id: ?int,
     *     order_label: ?string,
     *     incident_id: ?int,
     * }  $match
     */
    private function maybeTriggerRadiumBoxSync(array $match): void
    {
        $orderId = $match['order_id'] ?? null;

        if ($orderId === null) {
            return;
        }

        $order = Order::query()->find($orderId);

        if ($order === null) {
            return;
        }

        $this->radiumBoxAutoSyncTriggerService->maybeDispatch(
            $order,
            RadiumBoxSyncTrigger::BonvoiceLiveCallMatch,
        );
    }
}
