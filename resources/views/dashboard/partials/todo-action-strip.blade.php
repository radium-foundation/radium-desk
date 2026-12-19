@php
    $strip = $stats['todo_action_strip'] ?? null;
@endphp

@if(is_array($strip) && (($strip['overdue_count'] ?? 0) > 0 || ($strip['due_today_count'] ?? 0) > 0))
    <section class="card border-0 shadow-sm mb-2 todo-dashboard-strip" aria-label="To-do priorities">
        <div class="card-body py-2 px-3 d-flex flex-column flex-md-row align-items-md-center gap-2">
            <div class="todo-dashboard-strip__badge small fw-semibold text-nowrap">
                @if(($strip['overdue_count'] ?? 0) > 0)
                    <span class="text-danger">{{ number_format($strip['overdue_count']) }} Overdue</span>
                @endif
                @if(($strip['overdue_count'] ?? 0) > 0 && ($strip['due_today_count'] ?? 0) > 0)
                    <span class="text-muted"> · </span>
                @endif
                @if(($strip['due_today_count'] ?? 0) > 0)
                    <span class="text-warning-emphasis">{{ number_format($strip['due_today_count']) }} Due Today</span>
                @endif
            </div>
            <ul class="list-unstyled mb-0 flex-grow-1 small todo-dashboard-strip__tasks">
                @foreach($strip['top_tasks'] ?? [] as $task)
                    <li>
                        <button type="button"
                                class="btn btn-link btn-sm p-0 text-start text-decoration-none"
                                data-todo-modal-open
                                data-todo-url="{{ route('todos.show', $task) }}?panel=1">
                            {{ $task->title }}
                        </button>
                    </li>
                @endforeach
            </ul>
            <a href="{{ route('todos.index') }}"
               class="small text-nowrap"
               data-todo-modal-open
               data-todo-url="{{ route('todos.index') }}">
                View all
            </a>
        </div>
    </section>
@endif