<?php

namespace App\Services\Automation;

use App\Data\Automation\ActionHandlerResult;
use App\Data\Automation\PlannedAutomationAction;
use App\Data\NotificationMessage;
use App\Enums\IncidentStatus;
use App\Enums\NotificationType;
use App\Enums\ServiceCaseCloseExceptionReason;
use App\Enums\ServiceCaseClosureSource;
use App\Enums\StatutoryInvoice\ServiceStatutoryInvoiceMintTrigger;
use App\Enums\WaitingReason;
use App\Enums\WhatsAppTemplate;
use App\Enums\WhatsAppTemplateTriggerSource;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use App\Services\AutomationIdentityService;
use App\Services\Cases\ServiceCaseClosureAttributionService;
use App\Services\IncidentWaitingStateService;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\RemarkService;
use App\Services\ServiceCaseStatusService;
use App\Services\StatutoryInvoice\ServiceStatutoryInvoiceIssuer;
use App\Support\AppDateFormatter;
use App\Support\Remarks\RemarkSystemSource;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class CustomerWaitingLifecycleService
{
    public const EVENT_WAITING_STARTED = 'service_case.customer_waiting_started';

    public const EVENT_IDENTITY_RESOLVED = 'service_case.customer_waiting_identity_resolved';

    public const EVENT_AUTO_CLOSED = 'service_case.customer_waiting_auto_closed';

    public const EVENT_ALREADY_CLOSED_WAITING_CLEARED = 'service_case.customer_waiting_closed_cleared';

    public const EVENT_LEGACY_CLEANUP_CLOSED = 'service_case.customer_waiting_cleanup_closed';

    public const LEGACY_CLEANUP_REMARK = <<<'TEXT'
Closed during customer waiting lifecycle migration cleanup.
Customer information was previously requested but response was not received.
Case can be reopened when customer provides required details.
TEXT;

    public const AUTO_CLOSE_REMARK = <<<'TEXT'
Customer information requested.
Follow-up reminder sent.
No response received within 24 hours after reminder.
Closed automatically.
TEXT;

    public function __construct(
        private readonly AuditLogService $auditLogService,
        private readonly AutomationIdentityService $automationIdentity,
        private readonly CustomerWaitingEngagementService $engagementService,
        private readonly IncidentWaitingStateService $waitingStateService,
        private readonly RemarkService $remarkService,
        private readonly ServiceCaseStatusService $serviceCaseStatusService,
        private readonly NotificationDispatcher $notificationDispatcher,
        private readonly ServiceCaseClosureAttributionService $closureAttributions,
    ) {}

    public function auditWaitingStarted(IncidentWaitingState $waitingState, User $actor): void
    {
        $waitingState->loadMissing('incident');

        $incident = $waitingState->incident;

        if ($incident === null || $waitingState->started_at === null) {
            return;
        }

        $this->auditLogService->log(
            userId: $actor->id,
            event: self::EVENT_WAITING_STARTED,
            auditable: $incident,
            oldValues: null,
            newValues: [
                'waiting_reason' => $waitingState->waiting_reason->value,
                'waiting_reason_label' => $waitingState->waiting_reason->label(),
                'customer_waiting_since' => $waitingState->started_at->toIso8601String(),
                'reminder_policy_key' => $waitingState->reminder_policy_key,
                'next_action_at' => $waitingState->next_action_at?->toIso8601String(),
            ],
        );
    }

    public function auditIdentityCorrectionResolved(
        IncidentWaitingState $waitingState,
        User $actor,
        string $source,
    ): void {
        $waitingState->loadMissing('incident');

        $incident = $waitingState->incident;

        if ($incident === null || $waitingState->cleared_at === null) {
            return;
        }

        $this->auditLogService->log(
            userId: $actor->id,
            event: self::EVENT_IDENTITY_RESOLVED,
            auditable: $incident,
            oldValues: [
                'waiting_reason' => $waitingState->waiting_reason->value,
                'waiting_reason_label' => $waitingState->waiting_reason->label(),
                'customer_waiting_since' => $waitingState->started_at?->toIso8601String(),
            ],
            newValues: [
                'waiting_reason' => $waitingState->waiting_reason->value,
                'waiting_reason_label' => $waitingState->waiting_reason->label(),
                'cleared_at' => $waitingState->cleared_at->toIso8601String(),
                'resolution_source' => $source,
            ],
        );
    }

    public function recordFollowupSent(IncidentWaitingState $waitingState, ?Carbon $sentAt = null): void
    {
        if ($waitingState->customer_followup_sent_at !== null) {
            return;
        }

        $waitingState->update([
            'customer_followup_sent_at' => $sentAt ?? Carbon::now(),
            'updated_by' => $this->automationIdentity->systemUser()->id,
        ]);
    }

    public static function autoCloseCutoffAt(Carbon $followupSentAt): Carbon
    {
        $timezone = AppDateFormatter::timezone();
        $sentAt = $followupSentAt->copy()->timezone($timezone);
        [$hour, $minute] = self::businessCutoffParts();
        $sameDayCutoff = $sentAt->copy()->startOfDay()->setTime($hour, $minute);

        if ($sentAt->lt($sameDayCutoff)) {
            return $sameDayCutoff;
        }

        return $sameDayCutoff->addDay();
    }

    public static function isAutoCloseCutoffReached(
        Carbon $followupSentAt,
        ?Carbon $referenceAt = null,
    ): bool {
        $referenceAt ??= Carbon::now();

        return $referenceAt
            ->copy()
            ->timezone(AppDateFormatter::timezone())
            ->gte(self::autoCloseCutoffAt($followupSentAt));
    }

    /**
     * Customer close notifications are only sent for timely auto-closes
     * (same local calendar day as the 18:00 cutoff). Overdue backlog closes silently.
     */
    public static function shouldNotifyCustomerOnAutoClose(
        Carbon $followupSentAt,
        ?Carbon $referenceAt = null,
    ): bool {
        $referenceAt ??= Carbon::now();
        $timezone = AppDateFormatter::timezone();
        $cutoff = self::autoCloseCutoffAt($followupSentAt)->timezone($timezone);

        return $referenceAt->copy()->timezone($timezone)->isSameDay($cutoff);
    }

    public function autoCloseForNoResponse(PlannedAutomationAction $action): ActionHandlerResult
    {
        $waitingState = $action->waitingState->fresh(['incident.order', 'incident.supportAppointments']);

        if ($waitingState === null || ! $waitingState->isActive()) {
            return ActionHandlerResult::failure('Waiting state is no longer active.');
        }

        if ($waitingState->reminder_policy_key !== 'customer_waiting_default') {
            return ActionHandlerResult::failure('Auto-close is only supported for customer waiting policies.');
        }

        if ($waitingState->customer_followup_sent_at === null) {
            return ActionHandlerResult::failure('Follow-up reminder has not been sent yet.');
        }

        $followupSentAt = $waitingState->customer_followup_sent_at;

        if (! self::isAutoCloseCutoffReached($followupSentAt)) {
            return ActionHandlerResult::failure('Business cutoff has not been reached.');
        }

        $incident = $waitingState->incident;

        if ($incident === null) {
            return ActionHandlerResult::failure('Incident context is required for auto-close.');
        }

        if ($incident->status === IncidentStatus::Closed) {
            $actor = $this->automationIdentity->systemUser();

            return DB::transaction(function () use ($waitingState, $incident, $actor): ActionHandlerResult {
                $cleared = $this->waitingStateService->clearActiveIfPresent($incident, $actor);

                $this->auditLogService->log(
                    userId: $actor->id,
                    event: self::EVENT_ALREADY_CLOSED_WAITING_CLEARED,
                    auditable: $incident->fresh(),
                    oldValues: [
                        'status' => IncidentStatus::Closed->value,
                        'waiting_state_id' => $waitingState->id,
                        'waiting_reason' => $waitingState->waiting_reason->value,
                        'cleared_at' => null,
                    ],
                    newValues: [
                        'status' => IncidentStatus::Closed->value,
                        'waiting_state_id' => $waitingState->id,
                        'cleared' => $cleared !== null,
                        'cleared_at' => $cleared?->cleared_at?->toIso8601String(),
                        'message' => 'Already closed - waiting cleared.',
                    ],
                );

                return ActionHandlerResult::success(
                    externalId: 'customer-waiting-already-closed',
                    metadata: [
                        'message' => 'Already closed - waiting cleared.',
                        'waiting_state_id' => $waitingState->id,
                        'cleared' => $cleared !== null,
                    ],
                );
            });
        }

        if ($incident->hasActiveSupportAppointment()) {
            return ActionHandlerResult::failure('Active support appointment scheduled; auto-close skipped.');
        }

        if ($this->engagementService->hasEngagement($incident, $waitingState)) {
            return ActionHandlerResult::failure('Customer engagement detected; auto-close skipped.');
        }

        $actor = $this->automationIdentity->systemUser();
        $shouldNotify = self::shouldNotifyCustomerOnAutoClose($followupSentAt);

        $result = DB::transaction(function () use ($waitingState, $incident, $actor, $followupSentAt, $shouldNotify): ActionHandlerResult {
            $this->remarkService->createSystemRemarkForRemarkable(
                remarkable: $incident,
                actor: $actor,
                body: self::AUTO_CLOSE_REMARK,
                systemSource: RemarkSystemSource::CUSTOMER_WAITING_AUTO_CLOSE,
            );

            $closedIncident = $this->serviceCaseStatusService->updateStatus($incident, IncidentStatus::Closed, $actor);

            $this->closureAttributions->record(
                incident: $closedIncident,
                actor: $actor,
                source: ServiceCaseClosureSource::AutoClosedCustomerInactive,
                ruleCode: null,
                closedAt: $closedIncident->updated_at,
            );

            // Status close already clears waiting; keep idempotent clear for safety.
            $this->waitingStateService->clearActiveIfPresent($incident, $actor);

            $this->auditLogService->log(
                userId: $actor->id,
                event: self::EVENT_AUTO_CLOSED,
                auditable: $incident->fresh(),
                oldValues: [
                    'status' => $incident->status->value,
                    'waiting_reason' => $waitingState->waiting_reason->value,
                ],
                newValues: [
                    'status' => IncidentStatus::Closed->value,
                    'resolution_reason' => ServiceCaseCloseExceptionReason::CustomerNotResponding->value,
                    'resolution_reason_label' => ServiceCaseCloseExceptionReason::CustomerNotResponding->label(),
                    'customer_waiting_since' => $waitingState->started_at?->toIso8601String(),
                    'customer_followup_sent_at' => $followupSentAt->toIso8601String(),
                    'waiting_reason' => $waitingState->waiting_reason->value,
                    'waiting_reason_label' => $waitingState->waiting_reason->label(),
                    'customer_notified' => $shouldNotify,
                ],
            );

            return ActionHandlerResult::success(
                externalId: 'customer-waiting-auto-closed',
                metadata: [
                    'resolution_reason' => ServiceCaseCloseExceptionReason::CustomerNotResponding->value,
                    'customer_followup_sent_at' => $followupSentAt->toIso8601String(),
                    'customer_notified' => $shouldNotify,
                ],
            );
        });

        if ($result->success) {
            $closed = $incident->fresh(['order']);
            $order = $closed?->order;
            if ($order instanceof Order) {
                app(ServiceStatutoryInvoiceIssuer::class)
                    ->issueAfterWorkflowCommit(
                        $order,
                        $actor,
                        ServiceStatutoryInvoiceMintTrigger::CustomerWaitingAutoClose,
                    );
            }

            if ($shouldNotify) {
                $this->notifyCustomerOfAutoClose($closed ?? $incident, $actor);
            }
        }

        return $result;
    }

    private function notifyCustomerOfAutoClose(Incident $incident, User $actor): void
    {
        $order = $incident->order;

        if ($order === null) {
            return;
        }

        try {
            $this->notificationDispatcher->send(
                NotificationType::ServiceCaseClosed,
                new NotificationMessage(
                    type: NotificationType::ServiceCaseClosed,
                    customer: $order,
                    incident: $incident,
                    template: WhatsAppTemplate::RepairCompleted->value,
                    metadata: [
                        'source' => 'customer_waiting_auto_close',
                        'trigger_source' => WhatsAppTemplateTriggerSource::Automation->value,
                    ],
                    actor: $actor,
                ),
            );
        } catch (Throwable $exception) {
            Log::warning('customer_waiting.auto_close_notification_failed', [
                'incident_id' => $incident->id,
                'exception' => $exception::class,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public function lifecycleHistory(Incident $incident): ?array
    {
        $latestWaitingState = $incident->waitingStates()
            ->orderByDesc('started_at')
            ->first();

        if ($latestWaitingState === null) {
            return null;
        }

        $autoClosedAudit = AuditLog::query()
            ->where('auditable_type', $incident->getMorphClass())
            ->where('auditable_id', $incident->id)
            ->whereIn('event', [self::EVENT_AUTO_CLOSED, self::EVENT_LEGACY_CLEANUP_CLOSED])
            ->latest('created_at')
            ->first();

        return [
            'waiting_reason_label' => $latestWaitingState->waiting_reason->label(),
            'customer_waiting_since' => $latestWaitingState->started_at,
            'customer_followup_sent_at' => $latestWaitingState->customer_followup_sent_at,
            'cleared_at' => $latestWaitingState->cleared_at,
            'auto_closed' => $autoClosedAudit !== null,
            'resolution_reason' => $autoClosedAudit?->new_values['resolution_reason'] ?? null,
            'resolution_reason_label' => $autoClosedAudit?->new_values['resolution_reason_label'] ?? null,
            'auto_closed_at' => $autoClosedAudit?->created_at,
        ];
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function businessCutoffParts(): array
    {
        $cutoffTime = (string) config('workforce_calendar.default_work_end', '18:00');
        $parts = explode(':', $cutoffTime);

        return [
            (int) ($parts[0] ?? 18),
            (int) ($parts[1] ?? 0),
        ];
    }

    /**
     * @return list<WaitingReason>
     */
    public static function customerInputReasons(): array
    {
        return [
            WaitingReason::SerialNumber,
            WaitingReason::Photos,
            WaitingReason::CustomerApproval,
            WaitingReason::CustomerNotResponding,
            WaitingReason::Other,
        ];
    }

    public static function lifecycleDeploymentAt(): Carbon
    {
        return Carbon::parse(
            (string) config('waiting_states.lifecycle_deployment_at', '2026-07-07 00:00:00'),
            AppDateFormatter::timezone(),
        );
    }
}
