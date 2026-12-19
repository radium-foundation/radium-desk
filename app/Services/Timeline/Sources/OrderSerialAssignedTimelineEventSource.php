<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\TimelineActorKind;
use App\Enums\TimelineEventType;
use App\Models\AuditLog;
use App\Models\Order;
use App\Services\AutomationIdentityService;
use Illuminate\Support\Collection;

class OrderSerialAssignedTimelineEventSource implements TimelineEventSource
{
    /** @var list<string> */
    public const EVENTS = [
        'serial.assigned',
        'order.identity.corrected',
    ];

    public function __construct(
        private readonly Order $order,
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        return AuditLog::query()
            ->with('user')
            ->where('auditable_type', $this->order->getMorphClass())
            ->where('auditable_id', $this->order->id)
            ->whereIn('event', self::EVENTS)
            ->orderByDesc('created_at')
            ->when($limit !== null, fn ($query) => $query->limit($limit))
            ->get()
            ->map(fn (AuditLog $auditLog): ?TimelineEvent => $this->mapAuditLog($auditLog))
            ->filter()
            ->values();
    }

    private function mapAuditLog(AuditLog $auditLog): ?TimelineEvent
    {
        if ($auditLog->created_at === null) {
            return null;
        }

        $newSerial = trim((string) ($auditLog->new_values['serial_number'] ?? ''));
        $previousSerial = trim((string) ($auditLog->old_values['serial_number'] ?? ''));
        $actor = $this->actorFor($auditLog);

        return new TimelineEvent(
            type: TimelineEventType::AuditEvent,
            occurredAt: $auditLog->created_at,
            title: 'Serial number updated',
            actor: $actor,
            dedupeKey: 'audit:'.$auditLog->id,
            summary: $newSerial !== '' ? $newSerial : null,
            summaryFields: array_values(array_filter([
                $newSerial !== '' ? ['label' => 'New serial', 'value' => $newSerial] : null,
                $previousSerial !== '' ? ['label' => 'Previous serial', 'value' => $previousSerial] : null,
            ])),
            filterTags: ['serial', 'system'],
        );
    }

    private function actorFor(AuditLog $auditLog): TimelineActor
    {
        $user = $auditLog->user;

        if ($this->automationIdentity->isAutomationActor($user)) {
            $resolved = $this->automationIdentity->resolve($user);

            return new TimelineActor(
                displayName: $resolved->displayName,
                subtitle: $resolved->subtitle,
                isAutomation: true,
                kind: TimelineActorKind::Automation,
            );
        }

        $displayName = trim((string) ($user?->name ?: $user?->firstName() ?: 'Agent'));

        return new TimelineActor(
            displayName: $displayName,
            subtitle: 'Agent action',
            isAutomation: false,
            kind: TimelineActorKind::Agent,
        );
    }
}
