@php
    /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator<\App\Models\Todo> $todos */
    /** @var array{status: string, scope: string, due: string, assignee_id: string} $filters */
    $assignableUsers = $assignableUsers ?? collect();
    $managerFilterUsers = $managerFilterUsers ?? collect();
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
            <input type="hidden" name="priority" value="{{ \App\Enums\TodoPriority::Normal->value }}">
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
                <select name="due_preset" class="todo-panel__quick-add-select" aria-label="Due date">
                    <option value="none">No due</option>
                    <option value="today">Today</option>
                    <option value="tomorrow">Tomorrow</option>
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
                $isDueToday = ! $isOverdue
                    && $todo->status === \App\Enums\TodoStatus::Open
                    && $todo->due_at !== null
                    && $todo->due_at->isToday();
                $showPriorityInMeta = $todo->priority !== \App\Enums\TodoPriority::Normal;
            @endphp
            <div
                class="todo-panel__row todo-panel__row--split {{ $isSubdued ? 'is-subdued' : '' }} {{ $isOverdue ? 'is-overdue' : '' }}"
                role="listitem"
            >
                <div class="todo-panel__row-check">
                    @if($todo->status === \App\Enums\TodoStatus::Open)
                        @can('complete', $todo)
                            <form method="POST" action="{{ route('todos.complete', $todo) }}" class="m-0" data-todo-quick-toggle>
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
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
                            <span>{{ $todo->assignee?->name ?? 'Unassigned' }}</span>
                            @if($todo->due_at)
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                                <span @class([
                                    'todo-panel__due',
                                    'todo-panel__due--overdue' => $isOverdue,
                                    'todo-panel__due--today' => $isDueToday,
                                ])>
                                    @if($isOverdue)
                                        <i class="bi bi-clock" aria-hidden="true"></i>
                                        Overdue · {{ display_app_datetime_24($todo->due_at) }}
                                    @else
                                        Due {{ display_app_datetime_24($todo->due_at) }}
                                    @endif
                                </span>
                            @endif
                            @if($pendingReminder?->remind_at)
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                                <span>Remind {{ display_app_datetime_24($pendingReminder->remind_at) }}</span>
                            @endif
                            @if($showPriorityInMeta)
                                <span class="todo-panel__meta-sep" aria-hidden="true">·</span>
                                @include('todos.partials.priority-badge', ['priority' => $todo->priority, 'variant' => 'list'])
                            @endif
                        </div>
                    </div>
                </a>
                <div class="todo-panel__row-status">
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