@extends('layouts.app')

@section('title', 'Notifications')

@php
    $buildFilterUrl = static function (bool $unreadOnly, string $category): string {
        $params = array_filter([
            'unread' => $unreadOnly ? '1' : null,
            'category' => $category !== 'all' ? $category : null,
        ]);

        return route('notifications.index', $params);
    };
@endphp

@section('content')
    <div class="d-flex flex-column flex-md-row justify-content-between align-items-md-center gap-2 mb-3"
         data-notifications-inbox
         data-read-all-url="{{ route('notifications.read-all') }}">
        <div>
            <h1 class="h4 mb-0">Notifications</h1>
            <p class="text-muted small mb-0">Your in-app updates for assigned work and service case activity.</p>
        </div>
        @if($unreadCount > 0)
            <form method="POST" action="{{ route('notifications.read-all') }}" data-notifications-mark-all-form>
                @csrf
                <button type="submit" class="btn btn-outline-primary btn-sm" data-notifications-mark-all-button>
                    <i class="bi bi-check2-all me-1"></i> Mark all as read
                </button>
            </form>
        @endif
    </div>

    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <div class="btn-group btn-group-sm" role="group" aria-label="Read status filter">
            <a href="{{ $buildFilterUrl(false, $category) }}"
               @class(['btn', $unreadOnly ? 'btn-outline-secondary' : 'btn-secondary'])>
                All
            </a>
            <a href="{{ $buildFilterUrl(true, $category) }}"
               @class(['btn', $unreadOnly ? 'btn-secondary' : 'btn-outline-secondary'])>
                Unread ({{ $unreadCount }})
            </a>
        </div>
        <div class="btn-group btn-group-sm flex-wrap" role="group" aria-label="Notification category filter">
            <a href="{{ $buildFilterUrl($unreadOnly, 'all') }}"
               @class(['btn', $category === 'all' ? 'btn-primary' : 'btn-outline-primary'])>
                All Categories
            </a>
            <a href="{{ $buildFilterUrl($unreadOnly, \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_ACTION_NEEDED) }}"
               @class(['btn', $category === \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_ACTION_NEEDED ? 'btn-primary' : 'btn-outline-primary'])>
                Action Needed
            </a>
            <a href="{{ $buildFilterUrl($unreadOnly, \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_CASES_INBOX) }}"
               @class(['btn', $category === \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_CASES_INBOX ? 'btn-primary' : 'btn-outline-primary'])>
                Cases &amp; Inbox
            </a>
            <a href="{{ $buildFilterUrl($unreadOnly, \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_OTHER) }}"
               @class(['btn', $category === \App\Support\Notifications\NotificationCategoryMapper::CATEGORY_OTHER ? 'btn-primary' : 'btn-outline-primary'])>
                System
            </a>
        </div>
    </div>

    <div class="card border-0 shadow-sm">
        <div class="card-body p-0">
            @if($notifications->isEmpty())
                <div class="p-4 text-center text-muted">
                    <i class="bi bi-bell fs-3 d-block mb-2"></i>
                    No notifications yet.
                </div>
            @else
                <div class="list-group list-group-flush">
                    @foreach($notifications as $notification)
                        @php
                            $isUnread = $notification->read_at === null;
                            $categoryIcon = $categoryMapper->iconClassForType($notification->type);
                        @endphp
                        <div @class([
                            'list-group-item list-group-item-action notification-list-item',
                            'notification-list-item--unread' => $isUnread,
                        ])
                             data-notification-id="{{ $notification->id }}"
                             data-notification-read-url="{{ route('notifications.read', $notification->id) }}">
                            <div class="d-flex flex-column flex-md-row justify-content-between gap-2">
                                <div class="flex-grow-1">
                                    <div class="d-flex align-items-start gap-2">
                                        @if($isUnread)
                                            <span class="notification-unread-dot mt-2" data-notification-unread-dot aria-hidden="true"></span>
                                        @endif
                                        <i class="bi {{ $categoryIcon }} flex-shrink-0 mt-1" aria-hidden="true"></i>
                                        <div>
                                            <div class="fw-semibold">{{ $notification->data['title'] ?? 'Notification' }}</div>
                                            <div class="small text-muted">{{ $notification->data['message'] ?? '' }}</div>
                                            <div class="small text-muted mt-1">{{ $notification->created_at?->diffForHumans() }}</div>
                                        </div>
                                    </div>
                                </div>
                                <div class="d-flex flex-wrap gap-2 align-items-start">
                                    <a href="{{ route('notifications.show', $notification->id) }}" class="btn btn-sm btn-primary">
                                        Open
                                    </a>
                                    @if($isUnread)
                                        <form method="POST" action="{{ route('notifications.read', $notification->id) }}" data-notification-mark-read-form>
                                            @csrf
                                            <button type="submit" class="btn btn-sm btn-outline-secondary" data-notification-mark-read-button>
                                                Mark read
                                            </button>
                                        </form>
                                    @endif
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
            @endif
        </div>
        @if($notifications->hasPages())
            <div class="card-footer bg-white">
                {{ $notifications->links() }}
            </div>
        @endif
    </div>
@endsection

@push('scripts')
    @vite('resources/js/pages/notifications-inbox.js')
@endpush