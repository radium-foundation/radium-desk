<?php

namespace App\Services;

use App\Enums\IncidentStatus;
use App\Enums\WaitingReason;
use App\Models\Incident;
use App\Models\IncidentWaitingState;
use App\Models\Order;
use App\Models\User;
use App\Services\Dashboard\DashboardSnapshotStore;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Log;

class StuckSerialWaitingRepairService
{
    public const SOURCE = 'stuck_serial_waiting_repair';

    public const AUDIT_EVENT = 'serial_waiting.repaired';

    public function __construct(
        private readonly ServiceCaseAssignmentEligibilityService $assignmentEligibility,
        private readonly IncidentWaitingStateService $waitingStateService,
        private readonly OrderIdentityLifecycleService $identityLifecycle,
        private readonly AuditLogService $auditLogService,
        private readonly DashboardBroadcastService $dashboardBroadcastService,
        private readonly DashboardSnapshotStore $dashboardSnapshotStore,
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    /**
     * @return array{
     *     dry_run: bool,
     *     scanned: int,
     *     eligible: int,
     *     repaired: int,
     *     skipped: int,
     *     order_ids: list<string>,
     *     configuration_error: ?string
     * }
     */
    public function repair(bool $apply = false): array
    {
        $scanned = 0;
        $eligible = 0;
        $repaired = 0;
        $skipped = 0;
        $orderIds = [];
        $actor = null;

        $waitingStates = IncidentWaitingState::query()
            ->active()
            ->where('waiting_reason', WaitingReason::SerialNumber)
            ->whereHas(
                'incident',
                fn ($query) => $query->whereIn('status', array_map(
                    static fn (IncidentStatus $status): string => $status->value,
                    IncidentStatus::operationallyActive(),
                )),
            )
            ->with(['incident.order', 'incident.activeWaitingState'])
            ->orderBy('id')
            ->get();

        foreach ($waitingStates as $waitingState) {
            $scanned++;
            $incident = $waitingState->incident;
            $order = $incident?->order;

            if (! $this->isEligible($incident, $order, $waitingState)) {
                $skipped++;

                continue;
            }

            /** @var Incident $incident */
            /** @var Order $order */
            $eligible++;
            $orderIds[] = (string) $order->order_id;

            if (! $apply) {
                continue;
            }

            $actor = $this->resolveActor($actor);

            if ($actor === null) {
                return [
                    'dry_run' => false,
                    'scanned' => $scanned,
                    'eligible' => $eligible,
                    'repaired' => $repaired,
                    'skipped' => $skipped,
                    'order_ids' => $orderIds,
                    'configuration_error' => $this->configurationErrorMessage(),
                ];
            }

            $this->waitingStateService->clearIdentityCorrectionWaitingWhenValidationPasses(
                order: $order,
                actor: $actor,
                source: self::SOURCE,
                allowLocalIdentityWithoutRadiumBox: true,
            );

            $this->identityLifecycle->afterIdentityChanged(
                order: $order->fresh() ?? $order,
                actor: $actor,
                source: self::SOURCE,
                serialChanged: true,
            );

            $freshIncident = $incident->fresh(['activeWaitingState', 'order', 'assignee.roles', 'supportAppointments']);

            if ($freshIncident === null || $freshIncident->activeWaitingState !== null) {
                $skipped++;
                $eligible--;
                $orderIds = array_values(array_filter(
                    $orderIds,
                    fn (string $orderId): bool => $orderId !== (string) $order->order_id,
                ));

                Log::warning('Stuck serial waiting repair did not clear waiting state.', [
                    'incident_id' => $incident->id,
                    'order_id' => $order->order_id,
                ]);

                continue;
            }

            $this->auditLogService->log(
                userId: $actor->id,
                event: self::AUDIT_EVENT,
                auditable: $freshIncident,
                oldValues: [
                    'waiting_reason' => WaitingReason::SerialNumber->value,
                ],
                newValues: [
                    'waiting_reason' => WaitingReason::SerialNumber->value,
                    'order_id' => $order->order_id,
                    'serial_number' => $order->serial_number,
                    'source' => self::SOURCE,
                ],
            );

            $this->dashboardBroadcastService->serviceCaseQueueMembershipChanged($freshIncident, $actor);
            $repaired++;
        }

        if ($apply && $repaired > 0) {
            $this->dashboardSnapshotStore->forget();
        }

        return [
            'dry_run' => ! $apply,
            'scanned' => $scanned,
            'eligible' => $eligible,
            'repaired' => $repaired,
            'skipped' => $skipped,
            'order_ids' => $orderIds,
            'configuration_error' => null,
        ];
    }

    private function isEligible(
        ?Incident $incident,
        ?Order $order,
        IncidentWaitingState $waitingState,
    ): bool {
        if (! $waitingState->isActive()) {
            return false;
        }

        if ($waitingState->waiting_reason !== WaitingReason::SerialNumber) {
            return false;
        }

        if ($incident === null || ! $incident->isActive() || $order === null) {
            return false;
        }

        if (app(BusinessHoldService::class)->blocksLifecycleAdvancement($incident)) {
            return false;
        }

        return $this->assignmentEligibility->passesLocalIdentityValidationForOrder($order);
    }

    private function resolveActor(?User $actor): ?User
    {
        if ($actor !== null) {
            return $actor;
        }

        try {
            return $this->automationIdentity->systemUser();
        } catch (ModelNotFoundException) {
            return null;
        }
    }

    private function configurationErrorMessage(): string
    {
        $configuredEmail = (string) config('cashfree.system_user_email');

        return sprintf(
            'Automation system user not found. Set CASHFREE_SYSTEM_USER_EMAIL to an existing user email (configured: %s).',
            $configuredEmail !== '' ? $configuredEmail : '(empty)',
        );
    }
}
