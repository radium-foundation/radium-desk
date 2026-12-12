@extends('layouts.app')

@section('title', 'Notifications')

@php
    use App\Support\Notifications\NotificationCategoryMapper;

    $buildFilterUrl = static function (bool $unreadOnly, string $category): string {
        $params = array_filter([
            'unread' => $unreadOnly ? '1' : null,
            'category' => $category !== 'all' ? $category : null,
        ]);

        return route('notifications.index', $params);
    };

    $dateGroups = [
        'today' => collect(),
        'yesterday' => collect(),
        'earlier' => collect(),
    ];

    foreach ($notifications as $notification) {
        $created = $notification->created_at?->timezone(config('app.timezone'));

        if ($created?->isToday()) {
            $dateGroups['today']->push($notification);
        } elseif ($created?->isYesterday()) {
            $dateGroups['yesterday']->push($notification);
        } else {
            $dateGroups['earlier']->push($notification);
        }
    }

    $dateGroupLabels = [
        'today' => 'Today',
        'yesterday' => 'Yesterday',
        'earlier' => 'Earlier',
    ];

    $categoryPills = [
        'all' => 'All',
        NotificationCategoryMapper::CATEGORY_ACTION_NEEDED => 'Action Needed',
        NotificationCategoryMapper::CATEGORY_CASES_INBOX => 'Cases & Inbox',
        NotificationCategoryMapper::CATEGORY_OTHER => 'System',
    ];

    $isFilteredEmpty = $notifications->isEmpty() && ($unreadOnly || $category !== 'all');
@endphp

@section('content')
    <div class="notif-inbox-shell mx-auto"
         style="max-width: 860px;"
         data-notifications-inbox
         data-read-all-url="{{ route('notifications.read-all') }}">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
            <div class="d-flex flex-wrap align-items-center gap-2">
                <h4 class="fw-semibold mb-0">Notifications</h4>
                <span class="notif-inbox-unread-pill" data-notifications-unread-pill>
                    @if($unreadCount > 0)
                        {{ $unreadCount }} unread
                    @else
                        All caught up
                    @endif
                </span>
            </div>
            @if($unreadCount > 0)
                <form method="POST" action="{{ route('notifications.read-all') }}" data-notifications-mark-all-form>
                    @csrf
                    <button type="submit"
                            class="btn btn-sm notif-inbox-mark-all-btn"
                            data-notifications-mark-all-button>
                        Mark all read
                    </button>
                </form>
            @endif
        </div>

        <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
            <div class="notif-inbox-segments" role="group" aria-label="Notification category filter">
                @foreach($categoryPills as $pillKey => $pillLabel)
                    <a href="{{ $buildFilterUrl($unreadOnly, $pillKey) }}"
                       @class([
                           'notif-inbox-segment',
                           'notif-inbox-segment--active' => $category === $pillKey,
                       ])>
                        {{ $pillLabel }}
                        @if(($categoryUnreadCounts[$pillKey] ?? 0) > 0)
                            <span class="notif-inbox-segment-badge"
                                  data-notifications-category-badge="{{ $pillKey }}">{{ $categoryUnreadCounts[$pillKey] }}</span>
                        @endif
                    </a>
                @endforeach
            </div>
            <a href="{{ $buildFilterUrl(! $unreadOnly, $category) }}"
               @class([
                   'notif-inbox-unread-toggle',
                   'notif-inbox-unread-toggle--active' => $unreadOnly,
               ])
               data-notifications-unread-toggle>
                Unread only
            </a>
        </div>

        @if($notifications->isEmpty())
            <div class="notif-inbox-empty">
                <div class="notif-inbox-empty__icon" aria-hidden="true">
                    <i class="bi bi-bell"></i>
                </div>
                <div class="notif-inbox-empty__title">
                    @if($unreadOnly)
                        You're all caught up
                    @else
                        No notifications yet
                    @endif
                </div>
                @if($isFilteredEmpty)
                    <a href="{{ route('notifications.index') }}" class="notif-inbox-empty__link">
                        Show all notifications
                    </a>
                @endif
            </div>
        @else
            <div class="notif-inbox-card">
                @foreach($dateGroupLabels as $groupKey => $groupLabel)
                    @if($dateGroups[$groupKey]->isNotEmpty())
                        <div class="notif-inbox-date-group" data-notif-date-group="{{ $groupKey }}">
                            <div class="notif-inbox-date-header">{{ $groupLabel }}</div>
                            @foreach($dateGroups[$groupKey] as $notification)
                                @php
                                    $isUnread = $notification->read_at === null;
                                    $rowCategory = $categoryMapper->categoryForType($notification->type);
                                    $categoryIcon = $categoryMapper->iconClassForCategory($rowCategory);
                                    $iconOnly = str_replace([' text-warning', ' text-primary', ' text-secondary'], '', $categoryIcon);
                                @endphp
                                <div @class([
                                    'notif-inbox-row notification-list-item',
                                    'notification-list-item--unread' => $isUnread,
                                    'notif-inbox-row--unread' => $isUnread,
                                    'notif-inbox-row--' . $rowCategory => $isUnread,
                                ])
                                     data-notification-id="{{ $notification->id }}"
                                     data-notification-read-url="{{ route('notifications.read', $notification->id) }}">
                                    <div class="notif-inbox-row__inner">
                                        <span class="notif-inbox-row__icon notif-inbox-row__icon--{{ $rowCategory }}" aria-hidden="true">
                                            <i class="bi {{ $iconOnly }}"></i>
                                        </span>
                                        <div class="notif-inbox-row__body">
                                            <a href="{{ route('notifications.show', $notification->id) }}"
                                               class="notif-row-link stretched-link"
                                               aria-label="{{ $notification->data['title'] ?? 'Notification' }}"></a>
                                            <div class="notif-inbox-row__title-line">
                                                <span @class([
                                                    'notif-inbox-row__title',
                                                    'fw-semibold' => $isUnread,
                                                    'fw-medium text-secondary' => ! $isUnread,
                                                ]) data-notif-row-title>{{ $notification->data['title'] ?? 'Notification' }}</span>
                                                @if($isUnread)
                                                    <span class="notif-row-unread-dot" data-notification-unread-dot aria-hidden="true"></span>
                                                @endif
                                            </div>
                                            <div class="notif-row-message">{{ $notification->data['message'] ?? '' }}</div>
                                        </div>
                                        <div class="notif-inbox-row__meta">
                                            <time class="notif-inbox-row__time" datetime="{{ $notification->created_at?->toIso8601String() }}">
                                                {{ $notification->created_at?->diffForHumans() }}
                                            </time>
                                            @if($isUnread)
                                                <form method="POST"
                                                      action="{{ route('notifications.read', $notification->id) }}"
                                                      class="notif-row-mark-read"
                                                      data-notification-mark-read-form>
                                                    @csrf
                                                    <button type="submit"
                                                            class="btn btn-sm notif-inbox-mark-read-btn"
                                                            data-notification-mark-read-button
                                                            title="Mark as read"
                                                            aria-label="Mark as read">
                                                        <i class="bi bi-check2" aria-hidden="true"></i>
                                                    </button>
                                                </form>
                                            @endif
                                        </div>
                                    </div>
                                </div>
                            @endforeach
                        </div>
                    @endif
                @endforeach
            </div>
        @endif

        @if($notifications->hasPages())
            <div class="notif-inbox-pagination mt-3">
                {{ $notifications->links() }}
            </div>
        @endif
    </div>
@endsection

@push('scripts')
    @vite('resources/js/pages/notifications-inbox.js')
@endpush