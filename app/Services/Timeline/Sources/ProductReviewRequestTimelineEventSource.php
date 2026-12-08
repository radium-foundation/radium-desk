<?php

namespace App\Services\Timeline\Sources;

use App\Contracts\Timeline\TimelineEventSource;
use App\Data\TimelineActor;
use App\Data\TimelineEvent;
use App\Enums\TimelineActorKind;
use App\Enums\TimelineEventType;
use App\Models\AuditLog;
use App\Models\Incident;
use App\Models\Order;
use App\Services\AutomationIdentityService;
use App\Services\Customer360\ProductReviewRequestAuditTrail;
use Illuminate\Support\Collection;

class ProductReviewRequestTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        $this->order->loadMissing('incidents');
        $incidentIds = $this->order->incidents->pluck('id')->filter()->values();

        $query = AuditLog::query()
            ->with('user')
            ->whereIn('event', [
                ProductReviewRequestAuditTrail::EVENT_SENT,
                ProductReviewRequestAuditTrail::EVENT_COPIED,
            ])
            ->where(function ($builder) use ($incidentIds): void {
                $builder->where(function ($orderQuery): void {
                    $orderQuery
                        ->where('auditable_type', $this->order->getMorphClass())
                        ->where('auditable_id', $this->order->getKey());
                });

                if ($incidentIds->isNotEmpty()) {
                    $builder->orWhere(function ($incidentQuery) use ($incidentIds): void {
                        $incidentQuery
                            ->where('auditable_type', (new Incident)->getMorphClass())
                            ->whereIn('auditable_id', $incidentIds);
                    });
                }
            })
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($limit !== null) {
            $query->limit($limit);
        }

        return $query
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

        $channel = (string) ($auditLog->new_values['channel'] ?? '');
        $product = trim((string) ($auditLog->new_values['product_name'] ?? ''));
        $google = ($auditLog->new_values['target'] ?? 'product') === 'google';
        $actor = $this->resolveActor($auditLog);

        $title = match (true) {
            $google && $channel === 'copy' => 'Google review link copied',
            $google => 'Google review link opened on WhatsApp',
            $channel === 'email' => 'Product review request emailed',
            $channel === 'whatsapp' => 'Product review request opened on WhatsApp',
            default => 'Product review link copied',
        };

        $type = match ($channel) {
            'whatsapp' => TimelineEventType::WhatsAppTemplateSent,
            default => TimelineEventType::Notification,
        };

        return new TimelineEvent(
            type: $type,
            occurredAt: $auditLog->created_at,
            title: $title,
            actor: $actor,
            dedupeKey: 'product-review-request:'.$auditLog->id,
            summary: $product !== '' ? $product : null,
            summaryFields: $product !== ''
                ? [['label' => 'Product', 'value' => $product]]
                : [],
            filterTags: ['notifications', 'communication'],
        );
    }

    private function resolveActor(AuditLog $auditLog): TimelineActor
    {
        $resolved = $this->automationIdentity->resolve($auditLog->user);

        return new TimelineActor(
            displayName: $resolved->displayName,
            subtitle: $resolved->subtitle,
            isAutomation: $resolved->isAutomation,
            kind: $resolved->isAutomation ? TimelineActorKind::Automation : TimelineActorKind::Agent,
        );
    }
}
