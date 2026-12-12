@php
    /** @var \Illuminate\Contracts\Pagination\LengthAwarePaginator<\App\Models\Todo> $todos */
    /** @var array{status: string, scope: string, due: string, assignee_id: string} $filters */
    $assignableUsers = $assignableUsers ?? collect();
    $managerFilterUsers = $managerFilterUsers ?? collect();
    $buildFilterUrl = static function (array $filters, array $overrides = []): string {
        $params = array_filter(array_merge($filters, $overrides), static fn ($value) => $value !== null && $value !== '');

        return route('todos.index', $params);
    };
@endphp

<div class="todo-panel" data-todo-panel="list">
    @can('create', \App\Models\Todo::class)
        <form method="POST" action="{{ route('todos.store') }}" class="todo-panel__quick-add" data-todo-quick-add>
            @csrf
            <input type="hidden" name="quick" value="1">
            <input type="hidden" name="panel" value="1">
            <input type="hidden" name="priority" value="{{ \App\Enums\TodoPriority::Normal->value }}">
            <div class="input-group input-group-sm">
                <input
                    type="text"
                    name="title"
                    class="form-control @error('title') is-invalid @enderror"
                    placeholder="Quick add a to-do…"
                    maxlength="255"
                    required
                    aria-label="To-do title"
                >
                <select name="due_preset" class="form-select" style="max-width: 6.5rem;" aria-label="Due date">
                    <option value="none">No due</option>
                    <option value="today">Today</option>
                    <option value="tomorrow">Tomorrow</option>
                </select>
                @can('todos.assign')
                    <select name="assigned_to" class="form-select" style="max-width: 7.5rem;" aria-label="Assignee">
                        <option value="">Me</option>
                        @foreach($assignableUsers as $userOption)
                            <option value="{{ $userOption->id }}">{{ $userOption->name }}</option>
                        @endforeach
                    </select>
                @endcan
                <button type="submit" class="btn btn-primary">Add</button>
            </div>
            @error('title')
                <div class="small text-danger mt-1">{{ $message }}</div>
            @enderror
        </form>
    @endcan

    <div class="todo-panel__toolbar">
        <div class="todo-panel__chip-row btn-group btn-group-sm flex-wrap" role="group" aria-label="Due date filters">
            <a href="{{ $buildFilterUrl($filters, ['due' => '']) }}"
               @class(['btn', ($filters['due'] ?? '') === '' ? 'btn-secondary' : 'btn-outline-secondary'])>
                All
            </a>
            <a href="{{ $buildFilterUrl($filters, ['due' => 'overdue']) }}"
               @class(['btn', ($filters['due'] ?? '') === 'overdue' ? 'btn-danger' : 'btn-outline-danger'])>
                Overdue
            </a>
            <a href="{{ $buildFilterUrl($filters, ['due' => 'today']) }}"
               @class(['btn', ($filters['due'] ?? '') === 'today' ? 'btn-warning' : 'btn-outline-warning'])>
                Today
            </a>
        </div>

        <form method="GET" action="{{ route('todos.index') }}" class="todo-panel__filters d-flex flex-wrap gap-2 align-items-center" data-todo-panel-nav>
            <input type="hidden" name="due" value="{{ $filters['due'] ?? '' }}">
            <select name="status" class="form-select form-select-sm" aria-label="Status" onchange="this.form.requestSubmit()">
                <option value="" @selected(($filters['status'] ?? '') === '')>Open</option>
                @foreach(\App\Enums\TodoStatus::cases() as $statusOption)
                    <option value="{{ $statusOption->value }}" @selected(($filters['status'] ?? '') === $statusOption->value)>
                        {{ $statusOption->label() }}
                    </option>
                @endforeach
                <option value="all" @selected(($filters['status'] ?? '') === 'all')>All</option>
            </select>
            <select name="scope" class="form-select form-select-sm" aria-label="Scope" onchange="this.form.requestSubmit()">
                <option value="" @selected(($filters['scope'] ?? '') === '')>Mine</option>
                <option value="assigned" @selected(($filters['scope'] ?? '') === 'assigned')>Assigned to me</option>
                <option value="created" @selected(($filters['scope'] ?? '') === 'created')>Created by me</option>
            </select>
            @can('todos.manage')
                <select name="assignee_id" class="form-select form-select-sm" aria-label="Assignee filter" onchange="this.form.requestSubmit()">
                    <option value="" @selected(($filters['assignee_id'] ?? '') === '')>All assignees</option>
                    @foreach($managerFilterUsers as $userOption)
                        <option value="{{ $userOption->id }}" @selected((string) ($filters['assignee_id'] ?? '') === (string) $userOption->id)>
                            {{ $userOption->name }}
                        </option>
                    @endforeach
                </select>
            @endcan
        </form>

        <a href="{{ route('todos.create') }}" class="btn btn-sm btn-outline-primary" data-todo-panel-nav>
            <i class="bi bi-plus-lg" aria-hidden="true"></i>
            <span class="d-none d-md-inline">New</span>
        </a>
    </div>

    <div class="todo-panel__list" role="list">
        @forelse($todos as $todo)
            @php
                $pendingReminder = $todo->pendingReminder();
                $isSubdued = in_array($todo->status, [\App\Enums\TodoStatus::Completed, \App\Enums\TodoStatus::Cancelled], true);
            @endphp
            <div
                class="todo-panel__row todo-panel__row--split {{ $isSubdued ? 'is-subdued' : '' }} {{ $todo->isOverdue() ? 'is-overdue' : '' }}"
                role="listitem"
            >
                <div class="todo-panel__row-check">
                    @if($todo->status === \App\Enums\TodoStatus::Open)
                        @can('complete', $todo)
                            <form method="POST" action="{{ route('todos.complete', $todo) }}" class="m-0" data-todo-quick-toggle>
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <button type="submit" class="btn btn-link btn-sm p-0 text-secondary" aria-label="Mark complete" title="Mark complete">
                                    <i class="bi bi-square" aria-hidden="true"></i>
                                </button>
                            </form>
                        @endcan
                    @elseif($todo->status === \App\Enums\TodoStatus::Completed)
                        @can('update', $todo)
                            <form method="POST" action="{{ route('todos.reopen', $todo) }}" class="m-0" data-todo-quick-toggle>
                                @csrf
                                <input type="hidden" name="quick" value="1">
                                <input type="hidden" name="panel" value="1">
                                <button type="submit" class="btn btn-link btn-sm p-0 text-success" aria-label="Reopen to-do" title="Reopen">
                                    <i class="bi bi-check-square-fill" aria-hidden="true"></i>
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
                        <div class="todo-panel__row-title">
                            {{ $todo->title }}
                            @if($todo->isOverdue())
                                <span class="badge text-bg-danger">Overdue</span>
                            @endif
                        </div>
                        <div class="todo-panel__row-meta">
                            @include('todos.partials.priority-badge', ['priority' => $todo->priority])
                            <span>{{ $todo->assignee?->name ?? 'Unassigned' }}</span>
                            @if($todo->due_at)
                                <span>Due {{ display_app_datetime_24($todo->due_at) }}</span>
                            @endif
                            @if($pendingReminder?->remind_at)
                                <span>Remind {{ display_app_datetime_24($pendingReminder->remind_at) }}</span>
                            @endif
                        </div>
                    </div>
                </a>
                <div class="todo-panel__row-status">
                    @include('todos.partials.status-badge', ['status' => $todo->status])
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