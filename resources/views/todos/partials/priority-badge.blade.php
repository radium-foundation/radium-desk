@props(['priority', 'variant' => 'default'])

@if($variant === 'list')
    @if($priority === \App\Enums\TodoPriority::Normal)
        {{-- Default priority: no list noise --}}
    @elseif($priority === \App\Enums\TodoPriority::High)
        <span class="todo-panel__priority-pill todo-panel__priority-pill--high">{{ $priority->label() }}</span>
    @elseif($priority === \App\Enums\TodoPriority::Urgent)
        <span class="todo-panel__priority-pill todo-panel__priority-pill--urgent">{{ $priority->label() }}</span>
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