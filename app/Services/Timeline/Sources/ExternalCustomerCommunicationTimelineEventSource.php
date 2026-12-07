<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\ExternalCustomerCommunicationChannel;
use App\Enums\ExternalCustomerCommunicationStatus;
use App\Enums\OutgoingEmailMessageStatus;
use App\Enums\TimelineActorKind;
use App\Models\ExternalCustomerCommunication;
use App\Models\Order;
use App\Models\OutgoingEmailMessage;
use App\Models\WhatsAppTemplateDispatch;
use App\Services\Integrations\ExternalCustomerCommunicationOrderReferences;
use App\Support\Timeline\ExternalCustomerCommunicationPresenter;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ExternalCustomerCommunicationTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
        private readonly ExternalCustomerCommunicationOrderReferences $references,
        private readonly ExternalCustomerCommunicationPresenter $presenter,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        $keys = $this->references->forOrder($this->order);

        if ($keys === []) {
            return collect();
        }

        $rows = ExternalCustomerCommunication::query()
            ->whereIn('order_reference', $keys)
            ->orderByDesc('sent_at')
            ->orderByDesc('id')
            ->get();

        $emails = $this->deskEmails();
        $whatsapps = $this->deskWhatsAppDispatches();

        $events = $rows
            ->reject(fn (ExternalCustomerCommunication $row): bool => $this->duplicatesDeskMessage($row, $emails, $whatsapps))
            ->map(fn (ExternalCustomerCommunication $row): TimelineEvent => $this->mapRow($row))
            ->values();

        if ($limit !== null) {
            return $events->take($limit)->values();
        }

        return $events;
    }

    /**
     * @return Collection<int, OutgoingEmailMessage>
     */
    private function deskEmails(): Collection
    {
        $this->order->loadMissing('incidents');
        $incidentIds = $this->order->incidents->pluck('id')->filter()->values();

        return OutgoingEmailMessage::query()
            ->where('status', OutgoingEmailMessageStatus::Sent)
            ->where(function (Builder $builder) use ($incidentIds): void {
                $builder->where('order_id', $this->order->id);

                if ($incidentIds->isNotEmpty()) {
                    $builder->orWhereIn('incident_id', $incidentIds);
                }
            })
            ->get(['subject', 'to_email', 'sent_at']);
    }

    /**
     * @return Collection<int, WhatsAppTemplateDispatch>
     */
    private function deskWhatsAppDispatches(): Collection
    {
        return WhatsAppTemplateDispatch::query()
            ->where('order_id', $this->order->id)
            ->get([
                'template_key',
                'template_name',
                'template_display_name',
                'customer_phone',
                'dispatched_at',
            ]);
    }

    /**
     * @param  Collection<int, OutgoingEmailMessage>  $emails
     * @param  Collection<int, WhatsAppTemplateDispatch>  $whatsapps
     */
    private function duplicatesDeskMessage(
        ExternalCustomerCommunication $row,
        Collection $emails,
        Collection $whatsapps,
    ): bool {
        $sentAt = $row->sent_at;

        if ($sentAt === null) {
            return false;
        }

        if ($row->channel === ExternalCustomerCommunicationChannel::Email) {
            return $emails->contains(function (OutgoingEmailMessage $message) use ($row, $sentAt): bool {
                if ($message->sent_at === null || abs($message->sent_at->diffInSeconds($sentAt)) > 60) {
                    return false;
                }

                return strcasecmp(trim((string) $message->subject), trim($row->subject_or_template)) === 0
                    && strcasecmp(trim((string) $message->to_email), trim($row->recipient)) === 0;
            });
        }

        return $whatsapps->contains(function (WhatsAppTemplateDispatch $dispatch) use ($row, $sentAt): bool {
            if ($dispatch->dispatched_at === null || abs($dispatch->dispatched_at->diffInSeconds($sentAt)) > 60) {
                return false;
            }

            $subject = trim($row->subject_or_template);
            $nameMatches = false;

            foreach ([
                trim((string) $dispatch->template_display_name),
                trim((string) $dispatch->template_name),
                trim((string) $dispatch->template_key),
            ] as $name) {
                if ($name !== '' && strcasecmp($name, $subject) === 0) {
                    $nameMatches = true;
                    break;
                }
            }

            if (! $nameMatches) {
                return false;
            }

            $phone = trim((string) $dispatch->customer_phone);
            $recipient = trim($row->recipient);

            return $phone === '' || $recipient === '' || strcasecmp($phone, $recipient) === 0;
        });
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
