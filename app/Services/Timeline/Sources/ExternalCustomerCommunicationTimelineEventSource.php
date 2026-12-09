<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Enums\TimelineActorKind;
use App\Models\ExternalCustomerCommunication;
use App\Models\Order;
use App\Services\Integrations\ExternalCustomerCommunicationDeskDuplicateMatcher;
use App\Support\Timeline\ExternalCustomerCommunicationPresenter;
use Illuminate\Support\Collection;

class ExternalCustomerCommunicationTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
        private readonly ExternalCustomerCommunicationDeskDuplicateMatcher $duplicates,
        private readonly ExternalCustomerCommunicationPresenter $presenter,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        $events = $this->duplicates->visibleRows($this->order)
            ->map(fn (ExternalCustomerCommunication $row): TimelineEvent => $this->mapRow($row))
            ->values();

        if ($limit !== null) {
            return $events->take($limit)->values();
        }

        return $events;
    }

    private function mapRow(ExternalCustomerCommunication $row): TimelineEvent
    {
        $narrative = $this->presenter->narrative($row);
        $sent = $row->status === ExternalCustomerCommunicationStatus::Sent;

        return new TimelineEvent(
            type: $row->channel->timelineType(),
            occurredAt: $row->sent_at ?? $row->created_at ?? now(),
            title: $this->presenter->badge($row),
            actor: new TimelineActor(
                displayName: $row->source_site->value,
                kind: TimelineActorKind::System,
            ),
            dedupeKey: $this->presenter->dedupeKey($row),
            summary: $narrative,
            detail: filled($row->failure_reason) ? trim((string) $row->failure_reason) : $narrative,
            statusLabel: $row->status->timelineLabel(),
            statusVariant: $row->status->statusVariant(),
            contextLine: $narrative,
            summaryFields: $this->presenter->summaryFields($row),
            filterTags: ['customer', 'notifications', 'communication'],
            communicationChannels: [[
                'label' => $this->presenter->badge($row),
                'success' => $sent,
                'detail' => $narrative,
            ]],
            indicatorVariant: $sent ? 'success' : 'danger',
        );
    }
}
