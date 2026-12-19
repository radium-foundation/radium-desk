<?php

namespace App\Services\Todos;

use App\Enums\TodoPriority;
use App\Enums\TodoStatus;
use App\Models\Todo;
use App\Models\User;
use App\Notifications\TodoEscalatedNotification;
use App\Services\AuditLogService;
use Database\Seeders\RolePermissionSeeder;
class TodoEscalationService
{
    public function __construct(
        private readonly AuditLogService $auditLogService,
    ) {}

    /**
     * @return array{escalated: int}
     */
    public function checkEscalations(): array
    {
        if (! config('todos.escalation_enabled', false)) {
            return ['escalated' => 0];
        }

        $escalated = 0;
        $unstartedHours = max(1, (int) config('todos.unstarted_escalation_hours', 4));
        $overdueHours = max(1, (int) config('todos.overdue_escalation_hours', 24));
        $unstartedCutoff = now()->subHours($unstartedHours);
        $overdueCutoff = now()->subHours($overdueHours);

        Todo::query()
            ->with(['creator', 'assignee'])
            ->whereIn('status', TodoStatus::activeValues())
            ->whereColumn('created_by', '!=', 'assigned_to')
            ->whereNull('escalated_at')
            ->where(function ($query) use ($unstartedCutoff, $overdueCutoff): void {
                $query->where(function ($highOpen) use ($unstartedCutoff): void {
                    $highOpen
                        ->where('status', TodoStatus::Open->value)
                        ->whereIn('priority', [TodoPriority::High->value, TodoPriority::Urgent->value])
                        ->where('created_at', '<=', $unstartedCutoff);
                })->orWhere(function ($overdue) use ($overdueCutoff): void {
                    $overdue
                        ->whereNotNull('due_at')
                        ->where('due_at', '<=', $overdueCutoff);
                });
            })
            ->orderBy('id')
            ->chunkById(50, function ($todos) use (&$escalated): void {
                foreach ($todos as $todo) {
                    if ($this->escalate($todo)) {
                        $escalated++;
                    }
                }
            });

        return ['escalated' => $escalated];
    }

    private function escalate(Todo $todo): bool
    {
        if ($todo->escalated_at !== null) {
            return false;
        }

        $reason = $this->escalationReason($todo);

        if ($reason === null) {
            return false;
        }

        $todo->fill(['escalated_at' => now()])->save();
        $todo = $todo->fresh(['creator', 'assignee']) ?? $todo;

        $recipients = $this->escalationRecipients($todo);

        foreach ($recipients as $recipient) {
            $recipient->notify(new TodoEscalatedNotification($todo, $reason));
        }

        $this->auditLogService->log(
            userId: null,
            event: TodoService::EVENT_ESCALATED,
            auditable: $todo,
            newValues: [
                'escalated_at' => $todo->escalated_at?->toIso8601String(),
                'reason' => $reason,
            ],
        );

        return true;
    }

    private function escalationReason(Todo $todo): ?string
    {
        $unstartedHours = max(1, (int) config('todos.unstarted_escalation_hours', 4));
        $overdueHours = max(1, (int) config('todos.overdue_escalation_hours', 24));

        if ($todo->status === TodoStatus::Open
            && $todo->priority->isElevated()
            && $todo->created_at !== null
            && $todo->created_at->lte(now()->subHours($unstartedHours))
        ) {
            return 'High-priority delegated task still unstarted.';
        }

        if ($todo->due_at !== null && $todo->due_at->lte(now()->subHours($overdueHours))) {
            return 'Delegated task overdue beyond escalation threshold.';
        }

        return null;
    }

    /**
     * @return list<User>
     */
    private function escalationRecipients(Todo $todo): array
    {
        $recipients = [];

        if ($todo->creator !== null && $todo->creator->is_active) {
            $recipients[] = $todo->creator;
        }

        if ($recipients !== [] && (int) $todo->created_by !== (int) $todo->assigned_to) {
            return $recipients;
        }

        $fallback = User::query()
            ->role(RolePermissionSeeder::ROLE_SUPERADMIN)
            ->where('is_active', true)
            ->orderBy('id')
            ->first();

        if ($fallback !== null) {
            $recipients[] = $fallback;
        }

        return $recipients;
    }
}