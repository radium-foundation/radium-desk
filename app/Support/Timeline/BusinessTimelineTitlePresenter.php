<?php

namespace App\Support\Timeline;

use App\Data\TimelineEvent;
use App\Enums\BusinessMilestoneType;
use App\Enums\TimelineActorKind;
use Illuminate\Support\Str;

final class BusinessTimelineTitlePresenter
{
    /**
     * @param  list<TimelineEvent>  $events
     * @return array{title: string, summary: string}
     */
    public function present(BusinessMilestoneType $type, array $events, bool $isCluster): array
    {
        $primary = $events[0] ?? null;
        $count = count($events);

        if ($primary === null) {
            return ['title' => $type->label().'.', 'summary' => ''];
        }

        if (! ($isCluster && $count > 1) && strcasecmp(trim($primary->title), 'Serial auto-corrected') === 0) {
            $summary = trim((string) ($primary->summary ?: $primary->detail ?: ''));

            return [
                'title' => 'Serial auto-corrected',
                'summary' => $summary,
            ];
        }

        if (str_starts_with($primary->dedupeKey, ExternalCustomerCommunicationPresenter::DEDUPE_PREFIX)) {
            return [
                'title' => trim($primary->title),
                'summary' => trim((string) ($primary->contextLine ?: $primary->summary)),
            ];
        }

        if (str_starts_with($primary->dedupeKey, 'statutory-invoice-whatsapp:')) {
            return [
                'title' => $this->actorPrefixedTitle($primary, 'Statutory invoice sent on WhatsApp'),
                'summary' => $this->singleSummary($type, $primary),
            ];
        }

        if (str_starts_with($primary->dedupeKey, 'hardware-tracking-whatsapp:')) {
            return [
                'title' => $this->actorPrefixedTitle($primary, 'Hardware tracking update sent on WhatsApp'),
                'summary' => $this->singleSummary($type, $primary),
            ];
        }

        if (str_starts_with($primary->dedupeKey, 'product-review-request:')) {
            return [
                'title' => $this->actorPrefixedTitle($primary, trim($primary->title)),
                'summary' => $this->singleSummary($type, $primary),
            ];
        }

        if (! ($isCluster && $count > 1) && $this->presentsOnItsOwnRow($primary)) {
            return $this->ownRowPresentation($primary);
        }

        if ($isCluster && $count > 1) {
            return [
                'title' => $this->clusterTitle($type, $count, $events),
                'summary' => $this->clusterSummary($type, $events),
            ];
        }

        return [
            'title' => $this->singleTitle($type, $primary),
            'summary' => $this->singleSummary($type, $primary),
        ];
    }

    /**
     * @param  list<TimelineEvent>  $events
     */
    private function clusterTitle(BusinessMilestoneType $type, int $count, array $events): string
    {
        return match ($type) {
            BusinessMilestoneType::OutboundWhatsApp => $count.' WhatsApp reminders',
            BusinessMilestoneType::OutboundEmail => $count.' support emails',
            BusinessMilestoneType::OutboundCall => $count.' calls',
            BusinessMilestoneType::OwnershipChange,
            BusinessMilestoneType::EngineerAssignment => $count.' ownership updates',
            BusinessMilestoneType::InternalNote => $count.' internal notes',
            BusinessMilestoneType::CustomerReply => $count.' customer replies',
            BusinessMilestoneType::CustomerContact => $count.' customer contacts',
            BusinessMilestoneType::SystemUpdate => $count.' system updates',
            default => $count.' '.$type->label().' events',
        };
    }

    /**
     * @param  list<TimelineEvent>  $events
     */
    private function clusterSummary(BusinessMilestoneType $type, array $events): string
    {
        $latest = $events[0];

        return match ($type) {
            BusinessMilestoneType::OutboundWhatsApp,
            BusinessMilestoneType::OutboundEmail => $this->templateOrSubject($latest) ?: 'Latest: '.$this->cleanTitle($latest->title),
            BusinessMilestoneType::OwnershipChange,
            BusinessMilestoneType::EngineerAssignment => 'Latest: '.$this->cleanTitle($latest->title),
            default => $this->cleanTitle($latest->title),
        };
    }

    private function presentsOnItsOwnRow(TimelineEvent $event): bool
    {
        $title = strtolower($event->title);
        if (str_contains($event->dedupeKey, 'service-reference:')
            || str_contains($title, 'service reference')
            || str_contains($title, 'transaction id')) {
            return true;
        }

        return str_contains($event->dedupeKey, 'device-model-assigned:')
            || str_contains(strtolower($event->title), 'device model updated');
    }

    /**
     * @return array{title: string, summary: string}
     */
    private function ownRowPresentation(TimelineEvent $event): array
    {
        if (str_contains($event->dedupeKey, 'device-model-assigned:')
            || str_contains(strtolower($event->title), 'device model updated')) {
            return [
                'title' => $this->actorPrefixedTitle($event, 'Device model updated'),
                'summary' => $this->arrowOrValue($event),
            ];
        }

        $title = strtolower($event->title);
        $isUpdate = str_contains($title, 'update') || str_contains($title, 'correct');
        $isAssignment = ! $isUpdate && (
            str_contains($title, 'assign')
            || str_contains($title, 'transaction id')
        );
        $action = $isAssignment
            ? 'Service Reference assigned'
            : 'Service Reference updated';

        return [
            'title' => $this->actorPrefixedTitle($event, $action),
            'summary' => $this->arrowOrValue($event),
        ];
    }

    private function arrowOrValue(TimelineEvent $event): string
    {
        foreach ([$event->summary, $event->detail, $event->contextLine] as $candidate) {
            $candidate = trim((string) $candidate);
            if ($candidate === '' || ! str_contains($candidate, '→')) {
                continue;
            }

            $parts = preg_split('/\s·\s/u', $candidate) ?: [$candidate];
            $last = trim((string) end($parts));

            return str_contains($last, '→') ? $last : $candidate;
        }

        foreach ($event->summaryFields as $field) {
            $label = strtolower((string) ($field['label'] ?? ''));
            $value = trim((string) ($field['value'] ?? ''));
            if ($value === '' || str_contains($label, 'actor')) {
                continue;
            }

            if (str_contains($value, '→') || str_contains($label, 'service reference') || str_contains($label, 'device model')) {
                return $value;
            }
        }

        $summary = trim((string) ($event->summary ?: $event->detail ?: ''));
        if ($summary === '') {
            return '';
        }

        $parts = preg_split('/\s·\s/u', $summary) ?: [$summary];

        return trim((string) end($parts));
    }

    private function singleTitle(BusinessMilestoneType $type, TimelineEvent $event): string
    {
        if (str_starts_with($event->dedupeKey, 'statutory-invoice-email:')) {
            $invoiceNumber = $this->invoiceNumberFromEvent($event);

            return $this->actorPrefixedTitle(
                $event,
                'Emailed invoice'.($invoiceNumber !== '' ? ' '.$invoiceNumber : ''),
            );
        }

        $actor = trim($event->actor->displayName);
        $clean = $this->cleanTitle($event->title);

        return match ($type) {
            BusinessMilestoneType::CaseCreated => 'Customer created service request.',
            BusinessMilestoneType::Appointment => $this->appointmentTitle($clean),
            BusinessMilestoneType::OutboundWhatsApp => $this->actorPrefixedTitle(
                $event,
                $this->outboundActionLabel($actor, 'WhatsApp', $clean),
            ),
            BusinessMilestoneType::OutboundEmail => $this->actorPrefixedTitle(
                $event,
                $this->outboundActionLabel($actor, 'support email', $clean),
            ),
            BusinessMilestoneType::OutboundCall => $this->actorPrefixedTitle(
                $event,
                trim($this->callTitle($actor, $clean, outbound: true), '.'),
            ),
            BusinessMilestoneType::CustomerContact => $this->callTitle($actor, $clean, outbound: false),
            BusinessMilestoneType::CustomerReply => $this->replyTitle($event, $clean),
            BusinessMilestoneType::WaitingStarted => 'Waiting started.',
            BusinessMilestoneType::WaitingCleared => 'Waiting cleared.',
            BusinessMilestoneType::PaymentReceived => $this->paymentTitle($event),
            BusinessMilestoneType::Refund => $this->actorPrefixedTitle(
                $event,
                $this->refundActionLabel($clean),
            ),
            BusinessMilestoneType::SerialPending => 'Serial number still pending.',
            BusinessMilestoneType::SerialVerified => 'Serial number verified.',
            BusinessMilestoneType::SlaBreached => 'SLA breached.',
            BusinessMilestoneType::Escalation => 'Case escalated.',
            BusinessMilestoneType::Closure => $this->actorPrefixedTitle($event, 'Case closed'),
            BusinessMilestoneType::RepairStarted => 'Repair started.',
            BusinessMilestoneType::RepairCompleted => 'Repair completed.',
            BusinessMilestoneType::EngineerAssignment,
            BusinessMilestoneType::OwnershipChange => $this->actorPrefixedTitle(
                $event,
                rtrim($this->assignmentTitle($clean), '.'),
            ),
            BusinessMilestoneType::InternalNote => $this->actorPrefixedTitle($event, 'Internal note added'),
            default => Str::finish($clean !== '' ? $clean : $type->label(), '.'),
        };
    }

    private function singleSummary(BusinessMilestoneType $type, TimelineEvent $event): string
    {
        if (filled($event->contextLine)) {
            return trim($event->contextLine);
        }

        $template = $this->templateOrSubject($event);
        if ($template !== null) {
            return $template;
        }

        if (filled($event->summary) && $event->summary !== $event->title) {
            return trim($event->summary);
        }

        foreach ($event->summaryFields as $field) {
            $label = trim((string) ($field['label'] ?? ''));
            $value = trim((string) ($field['value'] ?? ''));
            if ($label !== '' && $value !== '') {
                return $label.': '.$value;
            }
        }

        return match ($type) {
            BusinessMilestoneType::OutboundWhatsApp,
            BusinessMilestoneType::OutboundEmail => 'Sent by '.trim($event->actor->displayName),
            default => '',
        };
    }

    private function appointmentTitle(string $clean): string
    {
        if (str_contains(strtolower($clean), 'book')) {
            return 'Appointment booked.';
        }

        if (str_contains(strtolower($clean), 'overdue')) {
            return 'Appointment overdue.';
        }

        if (str_contains(strtolower($clean), 'complet')) {
            return 'Appointment completed.';
        }

        return $clean !== '' ? Str::finish($clean, '.') : 'Appointment updated.';
    }

    private function outboundActionLabel(string $actor, string $channel, string $clean): string
    {
        if (str_contains(strtolower($clean), 'reminder')) {
            return 'Sent '.$channel.' reminder';
        }

        return 'Sent '.$channel;
    }

    private function actorPrefixedTitle(TimelineEvent $event, string $action): string
    {
        $actor = $this->resolvedActorLabel($event);
        $action = trim($action);
        if (str_ends_with($action, '.')) {
            $action = rtrim($action, '.');
        }

        return $actor.' · '.$action;
    }

    private function resolvedActorLabel(TimelineEvent $event): string
    {
        $name = trim($event->actor->displayName);

        if ($name === '' || $this->isSystemLikeActor($event)) {
            return 'System';
        }

        return $name;
    }

    private function isSystemLikeActor(TimelineEvent $event): bool
    {
        if ($event->actor->isAutomation) {
            return true;
        }

        return in_array($event->actor->kind, [TimelineActorKind::System, TimelineActorKind::Automation], true)
            || strcasecmp($event->actor->displayName, 'System') === 0
            || strcasecmp($event->actor->displayName, 'IRA') === 0;
    }

    private function paymentTitle(TimelineEvent $event): string
    {
        if ($this->isSystemLikeActor($event)) {
            return 'Payment received.';
        }

        return $this->actorPrefixedTitle($event, 'Payment received');
    }

    private function refundActionLabel(string $clean): string
    {
        $label = $clean !== '' ? rtrim($clean, '.') : 'Refund updated';

        return strtolower($label) === 'refund completed' ? 'Refund completed' : $label;
    }

    private function invoiceNumberFromEvent(TimelineEvent $event): string
    {
        foreach ($event->summaryFields as $field) {
            if (strcasecmp((string) ($field['label'] ?? ''), 'Invoice') === 0) {
                return trim((string) ($field['value'] ?? ''));
            }
        }

        return trim((string) ($event->summary ?? ''));
    }

    private function callTitle(string $actor, string $clean, bool $outbound): string
    {
        if ($outbound) {
            $who = $actor !== '' && strcasecmp($actor, 'Customer') !== 0 ? $actor : 'Support';

            return $who.' called the customer.';
        }

        if ($actor !== '' && strcasecmp($actor, 'Customer') !== 0) {
            return 'Customer spoke with '.$actor.'.';
        }

        return $clean !== '' ? Str::finish($clean, '.') : 'Customer contact recorded.';
    }

    private function replyTitle(TimelineEvent $event, string $clean): string
    {
        if (str_starts_with(strtolower($event->dedupeKey), 'incoming_email:')) {
            return 'Customer replied by email';
        }

        if ($event->type->value === 'whatsapp') {
            return 'Customer replied on WhatsApp.';
        }

        return $clean !== '' ? Str::finish($clean, '.') : 'Customer replied.';
    }

    private function assignmentTitle(string $clean): string
    {
        if (preg_match('/assigned to\s+(.+)$/i', $clean, $matches) === 1) {
            return 'Assigned to '.trim($matches[1], " \t.").'.';
        }

        return $clean !== '' ? Str::finish($clean, '.') : 'Ownership updated.';
    }

    private function cleanTitle(string $title): string
    {
        $title = trim(str_replace(['📝 ', '⚠ ', '✖ ', '✓ '], '', $title));

        return preg_replace('/\s+/', ' ', $title) ?? $title;
    }

    private function templateOrSubject(TimelineEvent $event): ?string
    {
        foreach ($event->summaryFields as $field) {
            $label = strtolower((string) ($field['label'] ?? ''));
            $value = trim((string) ($field['value'] ?? ''));
            if ($value === '') {
                continue;
            }
            if (str_contains($label, 'template') || str_contains($label, 'subject')) {
                return $value;
            }
        }

        if (filled($event->summary) && ! str_contains(strtolower($event->summary), 'http')) {
            return trim((string) $event->summary);
        }

        return null;
    }
}
