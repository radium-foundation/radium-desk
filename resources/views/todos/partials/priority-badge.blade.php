@props(['priority', 'variant' => 'default'])

@if($variant === 'list')
    @if($priority === \App\Enums\TodoPriority::Normal)
        {{-- Default priority: no list noise --}}
    @elseif($priority === \App\Enums\TodoPriority::High)
        <span class="todo-panel__priority-icon todo-panel__priority-icon--high" title="High" aria-label="High priority">
            <svg width="12" height="12" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M3 9.5 6 2.5l3 7H3Z" stroke="currentColor" stroke-width="1.1" stroke-linejoin="round"/>
                <path d="M4.25 7h3.5" stroke="currentColor" stroke-width="1.1" stroke-linecap="round"/>
            </svg>
        </span>
    @elseif($priority === \App\Enums\TodoPriority::Urgent)
        <span class="todo-panel__priority-icon todo-panel__priority-icon--urgent" title="Urgent" aria-label="Urgent priority">
            <svg width="12" height="12" viewBox="0 0 12 12" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <path d="M6.75 1.5a.75.75 0 0 0-1.5 0v4.19L4.03 7.47a.75.75 0 1 0 1.06 1.06l1.72-1.72A.75.75 0 0 0 7 6.5V1.5Z" fill="currentColor"/>
                <path d="M3.5 9.75a2.5 2.5 0 0 0 5 0H3.5Z" stroke="currentColor" stroke-width="1.1" stroke-linejoin="round"/>
            </svg>
        </span>
    @elseif($priority === \App\Enums\TodoPriority::Low)
        <span class="todo-panel__priority-pill todo-panel__priority-pill--low">{{ $priority->label() }}</span>
    @endif
@else
    <span @class([
        'badge',
        'text-bg-secondary' => $priority === \App\Enums\TodoPriority::Low,
        'text-bg-light text-dark border' => $priority === \App\Enums\TodoPriority::Normal,
        'text-bg-danger' => in_array($priority, [\App\Enums\TodoPriority::High, \App\Enums\TodoPriority::Urgent], true),
        'border border-danger' => $priority === \App\Enums\TodoPriority::Urgent,
    ])>
        {{ $priority->label() }}
    </span>
@endif