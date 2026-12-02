@props([
    'incident',
    'overflowMenuGroups' => [],
    'emailUnreadCount' => 0,
])

@php
    $overflowMenuGroups = $overflowMenuGroups ?? [];
    $hasOverflowMenu = collect($overflowMenuGroups)->contains(
        fn (array $group): bool => ($group['items'] ?? []) !== [],
    );
@endphp

@if($hasOverflowMenu)
<nav {{ $attributes->merge(['class' => 'c360-quick-toolbar c360-quick-toolbar--compact c360-quick-toolbar--inline']) }}
     data-customer-360-section="quick-actions"
     data-c360-quick-toolbar
     aria-label="Customer 360 actions">
    <div class="c360-quick-toolbar-actions">
        <div class="c360-quick-toolbar-more-wrap" data-c360-quick-more-wrap>
            <button type="button"
                    class="c360-quick-toolbar-btn c360-quick-toolbar-btn--actions c360-quick-toolbar-btn--inline"
                    data-c360-quick-more-toggle
                    aria-expanded="false"
                    aria-haspopup="true"
                    aria-controls="c360-quick-more-{{ $incident->id }}"
                    aria-label="Actions menu">
                <i class="bi bi-lightning-charge" aria-hidden="true"></i>
                <span>Actions</span>
                <i class="bi bi-chevron-down c360-quick-toolbar-btn-chevron" aria-hidden="true"></i>
                @if(($emailUnreadCount ?? 0) > 0)
                    <span class="c360-email-unread-badge c360-quick-toolbar-actions-badge"
                          data-c360-email-unread-badge
                          aria-label="{{ $emailUnreadCount }} unread emails">
                        {{ $emailUnreadCount > 9 ? '9+' : $emailUnreadCount }}
                    </span>
                @endif
            </button>
            <div class="c360-quick-toolbar-more-menu"
                 id="c360-quick-more-{{ $incident->id }}"
                 data-c360-quick-more-menu
                 role="menu"
                 hidden>
                @include('customer-360.partials.overflow-menu', [
                    'overflowMenuGroups' => $overflowMenuGroups,
                    'incident' => $incident,
                ])
            </div>
        </div>
    </div>
</nav>
@endif