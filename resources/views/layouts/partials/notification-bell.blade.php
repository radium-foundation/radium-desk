@php
    $categoryMapper ??= new \App\Support\Notifications\NotificationCategoryMapper();
@endphp
<div class="dropdown me-2">
    <button
        type="button"
        class="btn btn-light border position-relative notification-bell-btn"
        data-bs-toggle="dropdown"
        aria-expanded="false"
        aria-label="Notifications"
    >
        <i class="bi bi-bell" aria-hidden="true"></i>
        @if($notificationUnreadBadge)
            <span class="badge rounded-pill bg-danger notification-count-badge topbar-icon-count-badge">
                {{ $notificationUnreadBadge }}
            </span>
        @endif
    </button>
    <div class="dropdown-menu dropdown-menu-end shadow notification-dropdown">
        <div class="dropdown-header d-flex align-items-center justify-content-between gap-2 py-2">
            <span class="fw-semibold">Notifications</span>
            @if(($notificationUnreadCount ?? 0) > 0)
                <button
                    type="button"
                    class="btn btn-link btn-sm p-0 text-decoration-none notification-mark-all-read"
                    data-notification-mark-all-read
                >
                    Mark all read
                </button>
            @endif
        </div>

        @forelse($latestNotifications as $notification)
            @php
                $isUnread = $notification->read_at === null;
                $categoryIcon = $categoryMapper->iconClassForType($notification->type);
            @endphp
            <a href="{{ route('notifications.show', $notification->id) }}"
               @class([
                   'dropdown-item notification-dropdown-item py-2',
                   'notification-dropdown-item--unread' => $isUnread,
               ])>
                <div class="d-flex align-items-start gap-2">
                    <i class="bi {{ $categoryIcon }} flex-shrink-0 mt-1" aria-hidden="true"></i>
                    <div class="min-w-0 flex-grow-1 notification-dropdown-item__text">
                        <div class="fw-semibold small notification-dropdown-item__title">{{ $notification->data['title'] ?? 'Notification' }}</div>
                        <div class="text-muted small notification-dropdown-item__message">{{ $notification->data['message'] ?? '' }}</div>
                        <div class="text-muted small">{{ $notification->created_at?->diffForHumans() }}</div>
                    </div>
                </div>
            </a>
        @empty
            <div
                class="dropdown-item-text text-muted small py-3 text-center"
                data-notification-bell-empty
            >
                All caught up
            </div>
        @endforelse

        <div class="dropdown-divider mb-0"></div>
        <a href="{{ route('notifications.index') }}" class="dropdown-item text-center small fw-semibold py-2">
            View all notifications
        </a>
    </div>
</div>