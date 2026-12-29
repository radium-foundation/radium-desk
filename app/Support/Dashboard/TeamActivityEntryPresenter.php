<?php

namespace App\Support\Dashboard;

use App\Data\RecentActivityItem;
use App\Data\TeamActivityEntry;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Str;

class TeamActivityEntryPresenter
{
    /** @var array<int, string|null> */
    private array $assigneeNamesByUserId = [];

    public function __construct(
        private readonly TeamActivityLabelFormatter $labelFormatter,
    ) {}

    /**
     * @param  iterable<int, AuditLog>  $audits
     */
    public function preloadAssigneeNamesForAudits(iterable $audits): void
    {
        $ids = [];

        foreach ($audits as $audit) {
            if (! $audit instanceof AuditLog) {
                continue;
            }

            if (! in_array($audit->event, ['service_case.assigned', 'service_case.reassigned'], true)) {
                continue;
            }

            $newValues = is_array($audit->new_values) ? $audit->new_values : [];

            if (filled($newValues['assigned_to_user_id'] ?? null)) {
                $ids[] = (int) $newValues['assigned_to_user_id'];
            }
        }

        $ids = array_values(array_unique(array_filter($ids, static fn (int $id): bool => $id > 0)));

        if ($ids === []) {
            return;
        }

        $missing = array_values(array_filter(
            $ids,
            fn (int $id): bool => ! array_key_exists($id, $this->assigneeNamesByUserId),
        ));

        if ($missing === []) {
            return;
        }

        $names = User::query()
            ->whereIn('id', $missing)
            ->pluck('name', 'id');

        foreach ($missing as $id) {
            $name = $names[$id] ?? null;
            $this->assigneeNamesByUserId[$id] = is_string($name) && $name !== '' ? $name : null;
        }
    }

    /**
     * @param  array<int, RecentActivityItem>  $itemsByAuditId
     */
    public function fromAudit(AuditLog $audit, array $itemsByAuditId): ?TeamActivityEntry
    {
        $item = $itemsByAuditId[(int) $audit->id] ?? null;

        if (! $item instanceof RecentActivityItem || $audit->created_at === null) {
            return null;
        }

        $label = $this->labelFormatter->labelFor($audit, $item);

        $showEmbeddedReference = str_starts_with($label, 'Assigned ')
            || str_starts_with($label, 'Reassigned ')
            || str_starts_with($label, 'Escalated ');

        return new TeamActivityEntry(
            at: $audit->created_at,
            time: $audit->created_at->format('H:i'),
            label: $label,
            reference: $showEmbeddedReference ? null : ($item->incidentLabel() ?: null),
            incidentId: $item->entityIncidentId,
            serviceCaseReference: $item->incidentReference,
            orderReference: $item->orderReference,
            description: $this->descriptionFor($audit, $item),
        );
    }

    private function descriptionFor(AuditLog $audit, RecentActivityItem $item): ?string
    {
        $newValues = is_array($audit->new_values) ? $audit->new_values : [];
        $oldValues = is_array($audit->old_values) ? $audit->old_values : [];

        $description = match ($audit->event) {
            'created' => filled($newValues['body'] ?? null)
                ? Str::limit((string) $newValues['body'], 120)
                : null,
            'deleted' => filled($oldValues['body'] ?? null)
                ? Str::limit((string) $oldValues['body'], 120)
                : null,
            'service_case.status_changed' => filled($newValues['status'] ?? null)
                ? 'Status → '.(string) $newValues['status']
                : null,
            'service_case.assigned', 'service_case.reassigned' => $this->assignmentDescription($newValues),
            'serial.assigned', 'serial.corrected_by_ira' => $this->serialUpdateDescription($oldValues, $newValues, $item),
            'whatsapp.template_sent' => filled($newValues['template_key'] ?? null)
                ? 'Template: '.(string) $newValues['template_key']
                : null,
            'incoming_email.promoted_to_service_case' => 'Historical email linked to new service case',
            'approval_numbers.submitted' => isset($newValues['count'])
                ? (int) $newValues['count'].' approval number(s) saved'
                : 'Approval numbers saved',
            'approval_numbers.deleted' => 'Approval number removed',
            'refund.approved', 'refund.rejected', 'refund.completed' => filled($item->customerName)
                ? (string) $item->customerName
                : null,
            'service_case.automation.validation_passed' => 'Automation validation completed successfully',
            default => filled($item->customerName) ? (string) $item->customerName : null,
        };

        if ($description !== null && $description !== '') {
            return $description;
        }

        if (filled($item->customerName)) {
            return (string) $item->customerName;
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $newValues
     */
    private function assignmentDescription(array $newValues): ?string
    {
        if (! filled($newValues['assigned_to_user_id'] ?? null)) {
            return null;
        }

        $userId = (int) $newValues['assigned_to_user_id'];
        $name = $this->assigneeNamesByUserId[$userId] ?? null;

        if (is_string($name) && $name !== '') {
            return 'Assigned to '.$name;
        }

        return 'Assigned to user #'.$userId;
    }

    /**
     * @param  array<string, mixed>  $oldValues
     * @param  array<string, mixed>  $newValues
     */
    private function serialUpdateDescription(array $oldValues, array $newValues, RecentActivityItem $item): ?string
    {
        $newSerial = filled($newValues['serial_number'] ?? null)
            ? trim((string) $newValues['serial_number'])
            : '';
        $oldSerial = filled($oldValues['serial_number'] ?? null)
            ? trim((string) $oldValues['serial_number'])
            : '';

        if ($newSerial !== '' && $oldSerial !== '' && $oldSerial !== $newSerial) {
            return $oldSerial.' → '.$newSerial;
        }

        if ($newSerial !== '') {
            return 'Serial: '.$newSerial;
        }

        return filled($item->customerName) ? (string) $item->customerName : null;
    }
}
