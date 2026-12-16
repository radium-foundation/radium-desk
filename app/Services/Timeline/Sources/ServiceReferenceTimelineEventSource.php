<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\TimelineActorKind;
use App\Enums\TimelineEventType;
use App\Models\AuditLog;
use App\Models\Order;
use Illuminate\Support\Collection;

class ServiceReferenceTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        return AuditLog::query()
            ->with('user')
            ->where('auditable_type', $this->order->getMorphClass())
            ->where('auditable_id', $this->order->id)
            ->whereIn('event', ['transaction.assigned', 'service_reference.corrected'])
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

        $actorName = trim((string) ($auditLog->user?->name ?? 'Agent'));
        $actor = new TimelineActor(
            displayName: $actorName !== '' ? $actorName : 'Agent',
            subtitle: 'Agent action',
            isAutomation: false,
            kind: TimelineActorKind::Agent,
        );

        if ($auditLog->event === 'transaction.assigned') {
            $reference = trim((string) ($auditLog->new_values['transaction_id'] ?? ''));

            return new TimelineEvent(
                type: TimelineEventType::AuditEvent,
                occurredAt: $auditLog->created_at,
                title: 'Service Reference assigned',
                actor: $actor,
                dedupeKey: 'service-reference:assigned:'.$auditLog->id,
                summary: $reference !== '' ? $reference : null,
                contextLine: trim($actor->displayName.($reference !== '' ? ' · '.$reference : '')),
                summaryFields: array_values(array_filter([
                    $reference !== '' ? ['label' => 'Service Reference', 'value' => $reference] : null,
                    ['label' => 'Actor', 'value' => $actor->displayName],
                ])),
                filterTags: ['support', 'system'],
            );
        }

        $previous = trim((string) ($auditLog->old_values['transaction_id'] ?? ''));
        $current = trim((string) ($auditLog->new_values['transaction_id'] ?? ''));
        $change = ($previous !== '' ? $previous : '—').' → '.($current !== '' ? $current : '—');

        return new TimelineEvent(
            type: TimelineEventType::AuditEvent,
            occurredAt: $auditLog->created_at,
            title: 'Service Reference updated',
            actor: $actor,
            dedupeKey: 'service-reference:corrected:'.$auditLog->id,
            summary: $change,
            contextLine: $actor->displayName.' · '.$change,
            summaryFields: [
                ['label' => 'Service Reference', 'value' => $change],
                ['label' => 'Actor', 'value' => $actor->displayName],
            ],
            filterTags: ['support', 'system'],
        );
    }
}
