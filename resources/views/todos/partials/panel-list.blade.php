@php
    /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator<\App\Models\Todo> $todos */
    /** @var array{status: string, scope: string, due: string, assignee_id: string} $filters */
    $assignableUsers = $assignableUsers ?? collect();
    $managerFilterUsers = $managerFilterUsers ?? collect();
    $teamAccountability = $teamAccountability ?? collect();
    $lastListGroup = null;
    $resolveListGroup = static function (\App\Models\Todo $todo): string {
        if (! $todo->isActive()) {
            return 'closed';
        }

        if ($todo->isOverdue()) {
            return 'overdue';
        }

        if ($todo->isDueToday()) {
            return 'today';
        }

        return 'upcoming';
    };
    $listGroupLabels = [
        'overdue' => 'Overdue',
        'today' => 'Due Today',
        'upcoming' => 'Upcoming / Other',
    ];
    $buildFilterUrl = static function (array $filters, array $overrides = []): string {
        $params = array_filter(array_merge($filters, $overrides), static fn ($value) => $value !== null && $value !== '');

        return route('todos.index', $params);
    };
    $activeDue = $filters['due'] ?? '';
@endphp

<div
    class="todo-panel"
    data-todo-panel="list"
    data-todo-list-total="{{ $todos->total() }}"
>
    @can('create', \App\Models\Todo::class)
        <form method="POST" action="{{ route('todos.store') }}" class="todo-panel__quick-add" data-todo-quick-add>
            @csrf
            <input type="hidden" name="quick" value="1">
            <input type="hidden" name="panel" value="1">
            <div class="todo-panel__quick-add-shell">
                <input
                    type="text"
                    name="title"
                    class="todo-panel__quick-add-input @error('title') is-invalid @enderror"
                    placeholder="Add a task..."
                    maxlength="255"
                    required
                    aria-label="To-do title"
                >
                <select name="priority" class="todo-panel__quick-add-select" aria-label="Priority">
                    @foreach([\App\Enums\TodoPriority::Normal, \App\Enums\TodoPriority::High, \App\Enums\TodoPriority::Urgent] as $priorityOption)
                        <option value="{{ $priorityOption->value }}" @selected($priorityOption === \App\Enums\TodoPriority::Normal)>
                            {{ $priorityOption->label() }}
                        </option>
                    @endforeach
                </select>
                <select name="due_preset" class="todo-panel__quick-add-select" aria-label="Due date">
                    <option value="none">No due</option>
                    <option value="in_2h">In 2 hrs</option>
                    <option value="today">Today 6 PM</option>
                    <option value="tomorrow">Tomorrow 11 AM</option>
                </select>
                @can('todos.assign')
                    <select name="assigned_to" class="todo-panel__quick-add-select" aria-label="Assignee">
                        <option value="">Me</option>
                        @foreach($assignableUsers as $userOption)
                            <option value="{{ $userOption->id }}">{{ $userOption->name }}</option>
                        @endforeach
                    </select>
                @endcan
                <button type="submit" class="todo-panel__quick-add-submit">Add</button>
            </div>
            @error('title')
                <div class="small text-danger mt-1">{{ $message }}</div>
            @enderror
        </form>
    @endcan

    @can('todos.manage')
        @if($teamAccountability->isNotEmpty())
            <details class="todo-panel__team-strip mb-2">
                <summary class="small fw-semibold">Team accountability</summary>
                <div class="table-responsive mt-2">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr class="small text-muted">
                                <th>Member</th>
                                <th>Open</th>
                                <th>In progress</th>
                                <th>Overdue</th>
                                <th>Done (7d)</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach($teamAccountability as $row)
                                <tr>
                                    <td>
                                        <a href="{{ $buildFilterUrl($filters, ['assignee_id' => (string) $row['user']->id]) }}"
                                           data-todo-panel-nav>
                                            {{ $row['user']->name }}
                                        </a>
                                    </td>
                                    <td>{{ $row['open'] }}</td>
                                    <td>{{ $row['in_progress'] }}</td>
                                    <td @class(['text-danger fw-semibold' => ($row['overdue'] ?? 0) > 0])>{{ $row['overdue'] }}</td>
                                    <td>{{ $row['completed_7d'] }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </details>
        @endif
    @endcan

    <div class="todo-panel__filter-strip">
        <div class="todo-panel__segments" role="group" aria-label="Due date filters">
            <a
                href="{{ $buildFilterUrl($filters, ['due' => '']) }}"
                @class(['todo-panel__segment', 'todo-panel__segment--active' => $activeDue === ''])
                data-todo-panel-nav
            >All</a>
            <a
                href="{{ $buildFilterUrl($filters, ['due' => 'overdue']) }}"
                @class([
                    'todo-panel__segment',
                    'todo-panel__segment--active' => $activeDue === 'overdue',
                    'todo-panel__segment--overdue-active' => $activeDue === 'overdue',
                ])
                data-todo-panel-nav
            >Overdue</a>
            <a
                href="{{ $buildFilterUrl($filters, ['due' => 'today']) }}"
                @class(['todo-panel__segment', 'todo-panel__segment--active' => $activeDue === 'today'])
                data-todo-panel-nav
            >Today</a>
        </div>

        <form method="GET" action="{{ route('todos.index') }}" class="todo-panel__filters" data-todo-panel-nav>
            <input type="hidden" name="due" value="{{ $filters['due'] ?? '' }}">
            <select name="status" class="todo-panel__filter-select" aria-label="Status" onchange="this.form.requestSubmit()">
                <option value="" @selected(($filters['status'] ?? '') === '')>Open</option>
                @foreach(\App\Enums\TodoStatus::cases() as $statusOption)
                    <option value="{{ $statusOption->value }}" @selected(($filters['status'] ?? '') === $statusOption->value)>
                        {{ $statusOption->label() }}
                    </option>
                @endforeach
                <option value="all" @selected(($filters['status'] ?? '') === 'all')>All</option>
            </select>
            <select name="scope" class="todo-panel__filter-select" aria-label="Scope" onchange="this.form.requestSubmit()">
                <option value="" @selected(($filters['scope'] ?? '') === '')>Mine</option>
                <option value="assigned" @selected(($filters['scope'] ?? '') === 'assigned')>Assigned to me</option>
                <option value="created" @selected(($filters['scope'] ?? '') === 'created')>Created by me</option>
            </select>
            @can('todos.manage')
                <select name="assignee_id" class="todo-panel__filter-select" aria-label="Assignee filter" onchange="this.form.requestSubmit()">
                    <option value="" @selected(($filters['assignee_id'] ?? '') === '')>All assignees</option>
                    @foreach($managerFilterUsers as $userOption)
                        <option value="{{ $userOption->id }}" @selected((string) ($filters['assignee_id'] ?? '') === (string) $userOption->id)>
                            {{ $userOption->name }}
                        </option>
                    @endforeach
                </select>
            @endcan
        </form>

        <a href="{{ route('todos.create') }}" class="todo-panel__details-link" data-todo-panel-nav>
            + Details
        </a>
    </div>

    <div class="todo-panel__list-surface" role="list">
        @forelse($todos as $todo)
            @php
                $pendingReminder = $todo->pendingReminder();
                $isSubdued = in_array($todo->status, [\App\Enums\TodoStatus::Completed, \App\Enums\TodoStatus::Cancelled], true);
                $isOverdue = $todo->isOverdue();
                $isDueToday = $todo->isDueToday();
                $showPriorityInMeta = $todo->priority !== \App\Enums\TodoPriority::Normal;
                $listGroup = $resolveListGroup($todo);
                $needsCompletionNote = $todo->isDelegated() && $todo->priority->isElevated();
            @endphp
            @if($listGroup !== $lastListGroup && isset($listGroupLabels[$listGroup]))
                <div @class([
                    'todo-panel__group-label',
                    'todo-panel__group-label--overdue' => $listGroup === 'overdue',
                    'todo-panel__group-label--today' => $listGroup === 'today',
                ])>
                    {{ $listGroupLabels[$listGroup] }}
                </div>
                @php $lastListGroup = $listGroup; @endphp
            @endif
            <div
                class="todo-panel__row todo-panel__row--split {{ $isSubdued ? 'is-subdued' : '' }} {{ $isOverdue ? 'is-overdue' : '' }} {{ $isDueToday ? 'is-due-today' : '' }}"
                role="listitem"
            >
                <div class="todo-panel__row-check">
                    @if($todo->status->isActive())
                        @can('complete', $todo)
                            <form method="POST"
                                  action="{{ route('todos.complete', $todo) }}"
                                  class="m-0"
                                  data-todo-quick-toggle
                                  @if($needsCompletionNote) data-todo-requires-note="1" @endif>
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <input type="hidden" name="completion_note" value="" data-todo-completion-note>
                                <button type="submit" class="todo-panel__check-btn" aria-label="Mark complete" title="Mark complete">
                                    <span class="visually-hidden">Mark complete</span>
                                </button>
                            </form>
                        @endcan
                    @elseif($todo->status === \App\Enums\TodoStatus::Completed)
                        @can('update', $todo)
                            <form method="POST" action="{{ route('todos.reopen', $todo) }}" class="m-0" data-todo-quick-toggle>
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <button type="submit" class="todo-panel__check-btn todo-panel__check-btn--done" aria-label="Reopen to-do" title="Reopen">
                                    <span class="visually-hidden">Reopen</span>
                                </button>
                            </form>
                        @endcan
                    @endif
                </div>
                <a
                    href="{{ route('todos.show', $todo) }}"
                    class="todo-panel__row-link flex-grow-1 text-decoration-none text-body"
                    data-todo-panel-nav
                >
                    <div class="todo-panel__row-main">
                        <div class="todo-panel__row-title">{{ $todo->title }}</div>
                        <div class="todo-panel__row-meta">
                            @if($showPriorityInMeta)
                                @include('todos.partials.priority-badge', ['priority' => $todo->priority, 'variant' => 'list'])
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                            @endif
                            @if($todo->isActive())
                                <span class="todo-panel__status-pill">{{ $todo->status->label() }}</span>
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                            @endif
                            <span>{{ $todo->creator?->name ?? 'Unknown' }} → {{ $todo->assignee?->name ?? 'Unassigned' }}</span>
                            @if($todo->due_at)
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                                <span @class([
                                    'todo-panel__due',
                                    'todo-panel__due--overdue' => $isOverdue,
                                    'todo-panel__due--today' => $isDueToday,
                                ])>
                                    @if($isOverdue)
                                        <i class="bi bi-clock" aria-hidden="true"></i>
                                        Overdue {{ $todo->due_at->diffForHumans(now(), true) }}
                                    @else
                                        Due {{ display_app_datetime_24($todo->due_at) }}
                                    @endif
                                </span>
                            @endif
                            @if($pendingReminder?->remind_at)
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                                <span><i class="bi bi-alarm" aria-hidden="true"></i> {{ display_app_datetime_24($pendingReminder->remind_at) }}</span>
                            @endif
                        </div>
                    </div>
                </a>
                <div class="todo-panel__row-actions d-flex align-items-center gap-1">
                    @if($todo->status === \App\Enums\TodoStatus::Open)
                        @can('start', $todo)
                            <form method="POST" action="{{ route('todos.start', $todo) }}" class="m-0">
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <button type="submit" class="btn btn-outline-primary btn-sm py-0 px-1">Start</button>
                            </form>
                        @endcan
                    @endif
                    @if($todo->isActive())
                        @can('update', $todo)
                            <div class="dropdown">
                                <button type="button" class="btn btn-outline-secondary btn-sm py-0 px-1 dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false">
                                    Snooze
                                </button>
                                <ul class="dropdown-menu dropdown-menu-end">
                                    @foreach(['1h' => '+1h', '3h' => '+3h', 'tomorrow_10am' => 'Tomorrow 10 AM'] as $preset => $label)
                                        <li>
                                            <form method="POST" action="{{ route('todos.snooze', $todo) }}">
                                                @csrf
                                                <input type="hidden" name="snooze" value="{{ $preset }}">
                                                <input type="hidden" name="quick" value="1">
                                                <input type="hidden" name="panel" value="1">
                                                <button type="submit" class="dropdown-item">{{ $label }}</button>
                                            </form>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                        @endcan
                        @can('nudge', $todo)
                            <form method="POST" action="{{ route('todos.nudge', $todo) }}" class="m-0">
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <button type="submit" class="btn btn-outline-warning btn-sm py-0 px-1" title="Nudge assignee">Nudge</button>
                            </form>
                        @endcan
                    @endif
                    @if($todo->status === \App\Enums\TodoStatus::Completed)
                        <span class="todo-panel__status-pill todo-panel__status-pill--completed">{{ $todo->status->label() }}</span>
                    @elseif($todo->status === \App\Enums\TodoStatus::Cancelled)
                        <span class="todo-panel__status-pill todo-panel__status-pill--cancelled">{{ $todo->status->label() }}</span>
                    @else
                        <i class="bi bi-chevron-right todo-panel__row-chevron" aria-hidden="true"></i>
                    @endif
                </div>
            </div>
        @empty
            <div class="todo-panel__empty">
                <p class="mb-1">No to-dos match these filters.</p>
                @can('create', \App\Models\Todo::class)
                    <p class="text-muted small mb-0">Use the quick-add bar above or open the full form.</p>
                @endcan
            </div>
        @endforelse
    </div>

    @if($todos->hasPages())
        <div class="todo-panel__pager" data-todo-panel-nav>
            {{ $todos->onEachSide(0)->links('pagination::simple-bootstrap-5') }}
        </div>
    @endif
</div>