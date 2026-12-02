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
use App\Services\StatutoryInvoice\StatutoryInvoiceShareAuditTrail;
use Illuminate\Support\Collection;

class StatutoryInvoiceShareTimelineEventSource implements TimelineEventSource
{
    public function __construct(
        private readonly Order $order,
        private readonly AutomationIdentityService $automationIdentity,
    ) {}

    public function collect(?int $limit = null): Collection
    {
        $this->order->loadMissing('incidents');
        $incidentIds = $this->order->incidents->pluck('id')->filter()->values();

        if ($incidentIds->isEmpty()) {
            return collect();
        }

        $query = AuditLog::query()
            ->with('user')
            ->whereIn('event', [
                StatutoryInvoiceShareAuditTrail::EVENT_EMAIL_SENT,
                StatutoryInvoiceShareAuditTrail::EVENT_WHATSAPP_SENT,
            ])
            ->where('auditable_type', (new Incident)->getMorphClass())
            ->whereIn('auditable_id', $incidentIds)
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

        $invoiceNumber = trim((string) ($auditLog->new_values['invoice_number'] ?? ''));
        $actor = $this->resolveActor($auditLog);
        $whatsapp = $auditLog->event === StatutoryInvoiceShareAuditTrail::EVENT_WHATSAPP_SENT;

        return new TimelineEvent(
            type: $whatsapp ? TimelineEventType::WhatsAppTemplateSent : TimelineEventType::OutgoingEmail,
            occurredAt: $auditLog->created_at,
            title: $whatsapp ? 'Statutory invoice sent on WhatsApp' : 'Statutory invoice emailed',
            actor: $actor,
            dedupeKey: ($whatsapp ? 'statutory-invoice-whatsapp:' : 'statutory-invoice-email:').$auditLog->id,
            summary: $invoiceNumber !== '' ? $invoiceNumber : null,
            summaryFields: $invoiceNumber !== ''
                ? [['label' => 'Invoice', 'value' => $invoiceNumber]]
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
