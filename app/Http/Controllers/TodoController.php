<?php

namespace App\Http\Controllers;

use App\Enums\ReminderStatus;
use App\Enums\TodoStatus;
use App\Http\Requests\AssignTodoRequest;
use App\Http\Requests\StoreTodoRequest;
use App\Http\Requests\UpdateTodoRequest;
use App\Models\Todo;
use App\Models\User;
use App\Services\Todos\TodoService;
use App\Support\Todos\TodoPanelRenderer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use App\Support\Todos\TodoTeamAccountability;

class TodoController extends Controller
{
    public function __construct(
        private readonly TodoService $todoService,
        private readonly TodoPanelRenderer $panelRenderer,
    ) {
        $this->authorizeResource(Todo::class, 'todo');
    }

    public function index(Request $request): View|Response
    {
        $data = $this->indexData($request);

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->list($data, badgeUser: $request->user());
        }

        return view('todos.index', $data);
    }

    public function create(Request $request): View|Response
    {
        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->createForm($request);
        }

        return view('todos.create', [
            'assignableUsers' => $this->panelRenderer->assignableUsers($request->user()),
        ]);
    }

    public function store(StoreTodoRequest $request): RedirectResponse|Response|JsonResponse
    {
        $todo = $this->todoService->create(
            actor: $request->user(),
            data: $request->todoData(),
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-created');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-created');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-created');
    }

    public function show(Request $request, Todo $todo): View|Response
    {
        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo);
        }

        $todo->load(['creator', 'assignee', 'reminders']);

        return view('todos.show', [
            'todo' => $todo,
            'assignableUsers' => $this->panelRenderer->assignableUsers($request->user()),
            'pendingReminder' => $todo->reminders
                ->first(fn ($reminder) => $reminder->status === ReminderStatus::Pending),
        ]);
    }

    public function edit(Request $request, Todo $todo): View|Response
    {
        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->editForm($request, $todo);
        }

        $todo->load(['reminders']);

        return view('todos.edit', [
            'todo' => $todo,
            'assignableUsers' => $this->panelRenderer->assignableUsers($request->user()),
            'pendingReminder' => $todo->reminders
                ->first(fn ($reminder) => $reminder->status === ReminderStatus::Pending),
        ]);
    }

    public function update(UpdateTodoRequest $request, Todo $todo): RedirectResponse|Response
    {
        $todo = $this->todoService->update(
            actor: $request->user(),
            todo: $todo,
            data: $request->todoData(),
        );

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-updated');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-updated');
    }

    public function destroy(Request $request, Todo $todo): RedirectResponse|Response
    {
        $this->todoService->delete(
            actor: $request->user(),
            todo: $todo,
        );

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->list($this->indexData($request), flashStatus: 'todo-deleted', badgeUser: $request->user());
        }

        return redirect()
            ->route('todos.index')
            ->with('status', 'todo-deleted');
    }

    public function complete(Request $request, Todo $todo): RedirectResponse|Response|JsonResponse
    {
        $this->authorize('complete', $todo);

        $validated = $request->validate([
            'completion_note' => ['nullable', 'string', 'max:1000'],
        ]);

        $todo = $this->todoService->complete(
            actor: $request->user(),
            todo: $todo,
            completionNote: $validated['completion_note'] ?? null,
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-completed');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-completed');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-completed');
    }

    public function reopen(Request $request, Todo $todo): RedirectResponse|Response|JsonResponse
    {
        $this->authorize('update', $todo);

        $todo = $this->todoService->reopen(
            actor: $request->user(),
            todo: $todo,
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-reopened');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-reopened');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-reopened');
    }

    public function cancel(Request $request, Todo $todo): RedirectResponse|Response
    {
        $this->authorize('cancel', $todo);

        $todo = $this->todoService->cancel(
            actor: $request->user(),
            todo: $todo,
        );

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-cancelled');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-cancelled');
    }

    public function start(Request $request, Todo $todo): RedirectResponse|Response|JsonResponse
    {
        $this->authorize('start', $todo);

        $todo = $this->todoService->start(
            actor: $request->user(),
            todo: $todo,
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-started');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-started');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-started');
    }

    public function snooze(Request $request, Todo $todo): RedirectResponse|Response|JsonResponse
    {
        $this->authorize('update', $todo);

        $validated = $request->validate([
            'snooze' => ['nullable', 'string', Rule::in(['1h', '3h', 'tomorrow_10am'])],
            'remind_at' => ['nullable', 'date'],
        ]);

        $remindAt = isset($validated['remind_at'])
            ? \Illuminate\Support\Carbon::parse($validated['remind_at'], (string) config('app.timezone'))
            : null;

        $todo = $this->todoService->snooze(
            actor: $request->user(),
            todo: $todo,
            remindAt: $remindAt,
            preset: $validated['snooze'] ?? null,
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-snoozed');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-snoozed');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-snoozed');
    }

    public function nudge(Request $request, Todo $todo): RedirectResponse|Response|JsonResponse
    {
        $this->authorize('nudge', $todo);

        $todo = $this->todoService->nudge(
            actor: $request->user(),
            todo: $todo,
        );

        if ($this->wantsQuickPanelResponse($request)) {
            return $this->quickPanelResponse($request, 'todo-nudged');
        }

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-nudged');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-nudged');
    }

    public function assign(AssignTodoRequest $request, Todo $todo): RedirectResponse|Response
    {
        $assignee = User::query()->findOrFail((int) $request->validated('assigned_to'));

        $todo = $this->todoService->assign(
            actor: $request->user(),
            todo: $todo,
            assignee: $assignee,
        );

        if ($this->wantsTodoPanel($request)) {
            return $this->panelRenderer->detail($request, $todo, 'todo-assigned');
        }

        return redirect()
            ->route('todos.show', $todo)
            ->with('status', 'todo-assigned');
    }

    /**
     * @return array{
     *     todos: \Illuminate\Contracts\Pagination\LengthAwarePaginator,
     *     filters: array{status: string, scope: string, due: string, assignee_id: string},
     *     assignableUsers: \Illuminate\Support\Collection<int, User>,
     *     managerFilterUsers: \Illuminate\Support\Collection<int, User>
     * }
     */
    private function indexData(Request $request): array
    {
        $user = $request->user();
        $filters = TodoPanelRenderer::filtersFromRequest($request);

        $todos = TodoPanelRenderer::applyIndexScopes(
            Todo::query()->with(['creator', 'assignee', 'reminders']),
            $request,
            $user,
        )
            ->orderByRaw(
                'CASE WHEN status IN (?, ?) THEN 0 ELSE 1 END',
                [TodoStatus::Open->value, TodoStatus::InProgress->value],
            )
            ->orderByRaw('CASE WHEN due_at IS NULL THEN 1 ELSE 0 END ASC')
            ->orderBy('due_at')
            ->latest('id')
            ->paginate(20)
            ->withQueryString();

        return [
            'todos' => $todos,
            'filters' => $filters,
            'assignableUsers' => $this->panelRenderer->assignableUsers($user),
            'managerFilterUsers' => $this->panelRenderer->managerFilterUsers($user),
            'dueSegmentCounts' => TodoPanelRenderer::dueSegmentCounts($request, $user),
            'teamAccountability' => $user->can('todos.manage')
                ? TodoTeamAccountability::rows()
                : collect(),
        ];
    }

    private function wantsTodoPanel(Request $request): bool
    {
        return TodoPanelRenderer::wantsPanel($request);
    }

    private function wantsQuickPanelResponse(Request $request): bool
    {
        return $this->wantsTodoPanel($request) && $request->boolean('quick');
    }

    private function quickPanelResponse(Request $request, ?string $flashStatus): Response|JsonResponse
    {
        $user = $request->user();
        $counts = \App\Support\Todos\TodoNavbarBadgeCounts::forUser($user);

        if ($request->expectsJson()) {
            return response()->json([
                'ok' => true,
                'status' => $flashStatus,
                'open_count' => $counts['open_count'],
                'overdue_count' => $counts['overdue_count'],
            ]);
        }

        return $this->panelRenderer->list(
            $this->indexData($request),
            $flashStatus,
            badgeUser: $user,
        );
    }
}