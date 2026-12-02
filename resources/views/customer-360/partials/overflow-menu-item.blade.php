@php
    use App\Support\Customer360\Customer360OverflowMenuLucideIcon;

    $itemType = $item['type'] ?? 'link';
    $itemClasses = ['c360-quick-toolbar-more-item'];

    if ($item['destructive'] ?? false) {
        $itemClasses[] = 'c360-quick-toolbar-more-item--destructive';
    }

    if (($item['accent'] ?? '') === 'warning') {
        $itemClasses[] = 'c360-quick-toolbar-more-item--warning';
    }
@endphp

@if($itemType === 'trigger')
    <button type="button"
            @class($itemClasses)
            role="menuitem"
            data-workspace-trigger="{{ $item['trigger'] }}"
            data-workspace-incident-id="{{ $incident->id }}"
            data-workspace-context="customer"
            @if(filled($item['workspaceActionType'] ?? null)) data-workspace-action-type="{{ $item['workspaceActionType'] }}" @endif
            @if(filled($item['shortcut'] ?? null)) data-c360-shortcut-action="{{ $item['shortcut'] }}" @endif>
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </button>
@elseif($itemType === 'communication')
    <button type="button"
            @class($itemClasses)
            role="menuitem"
            data-workspace-trigger="communication-action"
            data-workspace-communication-action-key="{{ $item['communicationActionKey'] }}"
            data-workspace-incident-id="{{ $incident->id }}"
            data-workspace-context="customer">
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </button>
@elseif($itemType === 'tab')
    <button type="button"
            @class($itemClasses)
            role="menuitem"
            data-c360-overflow-tab="{{ $item['tab'] }}"
            @if(filled($item['anchor'] ?? null)) data-c360-overflow-anchor="{{ $item['anchor'] }}" @endif>
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </button>
@elseif($itemType === 'contact-email')
    <button type="button"
            @class($itemClasses)
            role="menuitem"
            data-c360-shortcut-action="email"
            data-c360-email-open
            data-c360-email-incident-id="{{ $item['emailIncidentId'] ?? $incident->id }}"
            data-c360-email-thread-url="{{ $item['emailThreadUrl'] ?? '' }}"
            data-c360-email-read-url="{{ $item['emailThreadReadUrl'] ?? '' }}">
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
            @if(($item['emailUnreadCount'] ?? 0) > 0)
                <span class="c360-email-unread-badge"
                      data-c360-email-unread-badge
                      aria-label="{{ $item['emailUnreadCount'] }} unread emails">
                    {{ $item['emailUnreadCount'] > 9 ? '9+' : $item['emailUnreadCount'] }}
                </span>
            @endif
        </span>
    </button>
@elseif($itemType === 'contact-whatsapp')
    <a href="{{ $item['href'] }}"
       @class($itemClasses)
       role="menuitem"
       target="_blank"
       rel="noopener noreferrer"
       data-c360-shortcut-action="whatsapp">
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </a>
@elseif($itemType === 'contact-call')
    <a href="{{ $item['href'] }}"
       @class($itemClasses)
       role="menuitem"
       data-c360-shortcut-action="call">
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </a>
@elseif($itemType === 'status')
    <span @class([...$itemClasses, 'c360-quick-toolbar-more-item--status'])
          role="menuitem"
          aria-disabled="true">
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </span>
@else
    <a href="{{ $item['href'] }}"
       @class($itemClasses)
       role="menuitem"
       @if(str_starts_with((string) ($item['href'] ?? ''), 'http')) target="_blank" rel="noopener noreferrer" @endif>
        <span class="c360-quick-toolbar-more-item-main">
            {!! Customer360OverflowMenuLucideIcon::render($item['icon']) !!}
            <span>{{ $item['label'] }}</span>
        </span>
    </a>
@endif
