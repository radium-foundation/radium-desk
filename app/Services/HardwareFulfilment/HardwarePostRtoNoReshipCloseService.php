<?php

namespace App\Services\HardwareFulfilment;

use App\Enums\HardwareFulfilmentState;
use App\Models\HardwareFulfilment;
use App\Models\Order;
use App\Models\User;
use App\Services\AuditLogService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class HardwarePostRtoNoReshipCloseService
{
    public const AUDIT_EVENT = 'hw.fulfilment.post_rto_close';

    public const EVENT_REASON = 'hardware_post_rto_closed_no_reship';

    public function __construct(
        private readonly HardwarePostRtoActionEligibility $eligibility,
        private readonly HardwareFulfilmentWorkflowService $workflow,
        private readonly AuditLogService $audit,
        private readonly HardwareFulfilmentServiceCaseSyncService $serviceCaseSync,
        private readonly HardwareSupportOrderIdentitySyncService $supportOrderIdentitySync,
    ) {}

    public function close(User $actor, HardwareFulfilment $fulfilment, string $reason): HardwareFulfilment
    {
        $reason = trim($reason);
        if ($reason === '') {
            throw ValidationException::withMessages([
                'close_reason' => 'A short reason is required before closing without reship.',
            ]);
        }

        $reason = mb_substr($reason, 0, 2000);

        return DB::transaction(function () use ($actor, $fulfilment, $reason): HardwareFulfilment {
            $locked = HardwareFulfilment::query()
                ->whereKey($fulfilment->id)
                ->lockForUpdate()
                ->firstOrFail();

            $this->eligibility->assertEligible($locked);

            $closedAt = now();
            $metadata = $locked->metadata ?? [];
            $metadata['post_rto_resolution'] = 'closed_no_reship';
            $metadata['closed_by'] = $actor->id;
            $metadata['closed_at'] = $closedAt->toIso8601String();
            $metadata['close_reason'] = $reason;

            $locked->forceFill(['metadata' => $metadata])->save();

            $closed = $this->workflow->transition(
                $locked,
                HardwareFulfilmentState::RtoClosedNoReship,
                actorType: 'user',
                actorId: $actor->id,
                payload: [
                    'reason' => self::EVENT_REASON,
                    'close_reason' => $reason,
                    'closed_at' => $closedAt->toIso8601String(),
                    'stock_unchanged' => true,
                ],
            );

            $this->audit->log(
                userId: $actor->id,
                event: self::AUDIT_EVENT,
                auditable: $closed,
                oldValues: [
                    'state' => $locked->state?->value,
                ],
                newValues: [
                    'state' => HardwareFulfilmentState::RtoClosedNoReship->value,
                    'close_reason' => $reason,
                    'closed_at' => $closedAt->toIso8601String(),
                ],
            );

            $this->syncSupportCaseRemarksAfterClose($actor, $closed, $reason);

            return $closed->fresh() ?? $closed;
        });
    }

    private function syncSupportCaseRemarksAfterClose(User $actor, HardwareFulfilment $fulfilment, string $reason): void
    {
        $supportOrder = $this->serviceCaseSync->resolveSupportOrder($fulfilment);
        if (! $supportOrder instanceof Order) {
            return;
        }

        foreach ($this->supportOrderIdentitySync->openIncidentsForOrder($supportOrder) as $incident) {
            $this->supportOrderIdentitySync->recordPostRtoNoReshipCloseRemark(
                incident: $incident,
                actor: $actor,
                closeReason: $reason,
            );
        }
    }
}