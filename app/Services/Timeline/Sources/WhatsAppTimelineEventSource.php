<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Data\WhatsAppConversationSnapshot;
use App\Enums\TimelineEventType;
use App\Enums\WhatsAppConversationStatus;
use App\Models\Order;
use App\Services\Interakt\InteraktDeepLinkService;
use App\Services\Interakt\WhatsAppConversationAggregator;
use App\Services\WhatsAppCloud\WhatsAppCloudCustomerPhoneMatcher;
use App\Support\AppDateFormatter;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class WhatsAppTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
        private readonly WhatsAppConversationAggregator $aggregator,
        private readonly InteraktDeepLinkService $deepLinkService,
        private readonly WhatsAppCloudCustomerPhoneMatcher $whatsAppCloudPhoneMatcher,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        if (! filled($this->order->customer_phone)) {
            return collect();
        }

        $phone = (string) $this->order->customer_phone;
        $snapshot = $this->aggregator->forPhone($phone);
        $cloudSummary = $this->whatsAppCloudPhoneMatcher->activitySummary($phone);

        if ($snapshot === null && $cloudSummary === null) {
            return collect();
        }

        return collect([$this->mapMerged($phone, $snapshot, $cloudSummary)]);
    }

    /**
     * @param  null|array{
     *     messages_exchanged_count: int,
     *     last_activity_at: \Carbon\CarbonInterface,
     *     last_direction: string,
     *     last_body: string|null,
     *     wa_id: string,
     * }  $cloudSummary
     */
    private function mapMerged(
        string $phone,
        ?WhatsAppConversationSnapshot $snapshot,
        ?array $cloudSummary,
    ): TimelineEvent {
        $interaktCount = $snapshot?->messagesExchangedCount ?? 0;
        $cloudCount = $cloudSummary['messages_exchanged_count'] ?? 0;
        $messagesExchangedCount = $interaktCount + $cloudCount;

        $interaktActivity = $snapshot?->lastActivityAt;
        $cloudActivity = $cloudSummary['last_activity_at'] ?? null;
        $occurredAt = $this->newerActivity($interaktActivity, $cloudActivity);

        $useCloudAsLatest = $cloudActivity !== null
            && ($interaktActivity === null || Carbon::parse($cloudActivity)->greaterThan($interaktActivity));

        $conversationStatus = $useCloudAsLatest
            ? $this->cloudConversationStatus($cloudSummary['last_direction'] ?? '')
            : ($snapshot?->conversationStatus ?? WhatsAppConversationStatus::WaitingForCustomer);

        $lastTemplateName = $useCloudAsLatest ? null : $snapshot?->lastTemplateName;

        $summaryFields = [
            [
                'label' => 'Last Activity',
                'value' => AppDateFormatter::timelineDatetime($occurredAt) ?? '—',
            ],
            [
                'label' => 'Messages',
                'value' => $messagesExchangedCount.' exchanged',
            ],
            [
                'label' => 'Current Status',
                'value' => $conversationStatus->label(),
            ],
        ];

        if (filled($lastTemplateName)) {
            $summaryFields[] = [
                'label' => 'Template',
                'value' => $lastTemplateName,
            ];
        }

        $cloudEnabled = (bool) config('whatsapp_cloud.enabled');

        return new TimelineEvent(
            type: TimelineEventType::WhatsApp,
            occurredAt: $occurredAt,
            title: 'WhatsApp',
            actor: $this->resolveActor($snapshot, $cloudSummary, $useCloudAsLatest),
            dedupeKey: 'whatsapp:summary:'.$phone,
            statusLabel: $conversationStatus->label(),
            statusVariant: $conversationStatus->statusVariant(),
            summaryFields: $summaryFields,
            actionLabel: $cloudEnabled ? 'Open in WhatsApp Inbox' : 'Open in Interakt',
            actionUrl: $cloudEnabled
                ? $this->whatsAppCloudPhoneMatcher->inboxUrlForPhone($phone)
                : $this->deepLinkService->conversationUrl($snapshot),
        );
    }

    private function cloudConversationStatus(string $lastDirection): WhatsAppConversationStatus
    {
        return $lastDirection === 'inbound'
            ? WhatsAppConversationStatus::WaitingForAgent
            : WhatsAppConversationStatus::WaitingForCustomer;
    }

    private function newerActivity(
        ?Carbon $interaktActivity,
        mixed $cloudActivity,
    ): Carbon {
        if ($cloudActivity instanceof \DateTimeInterface
            && ($interaktActivity === null || Carbon::parse($cloudActivity)->greaterThan($interaktActivity))) {
            return Carbon::parse($cloudActivity);
        }

        return $interaktActivity ?? Carbon::parse($cloudActivity);
    }

    /**
     * @param  null|array{
     *     messages_exchanged_count: int,
     *     last_activity_at: \Carbon\CarbonInterface,
     *     last_direction: string,
     *     last_body: string|null,
     *     wa_id: string,
     * }  $cloudSummary
     */
    private function resolveActor(
        ?WhatsAppConversationSnapshot $snapshot,
        ?array $cloudSummary,
        bool $useCloudAsLatest,
    ): TimelineActor {
        if ($useCloudAsLatest && $cloudSummary !== null) {
            return ($cloudSummary['last_direction'] ?? '') === 'inbound'
                ? new TimelineActor('Customer')
                : new TimelineActor('Radium Desk');
        }

        if ($snapshot === null) {
            return new TimelineActor('Radium Desk');
        }

        return match ($snapshot->lastSender) {
            'customer' => new TimelineActor('Customer'),
            'template' => new TimelineActor('Template', $snapshot->lastTemplateName),
            default => new TimelineActor('Radium Desk'),
        };
    }
}