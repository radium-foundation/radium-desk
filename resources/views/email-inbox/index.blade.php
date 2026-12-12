@extends('layouts.app')

@section('title', 'Email Inbox')

@push('vite')
    @vite(['resources/js/pages/email-inbox.js'])
@endpush

@section('content')
    @php
        $inboxQuery = static function (array $extra = []) use ($search, $tab, $needsReply, $ownerFilter, $activeThreadId, $searchExpanded): array {
            $effectiveTab = (string) ($extra['tab'] ?? $tab);
            $params = array_merge([
                'q' => $search !== '' ? $search : null,
                'search' => $searchExpanded ? '1' : null,
                'tab' => $effectiveTab,
                'owner' => ($ownerFilter ?? 'all') !== 'all' ? $ownerFilter : null,
                'thread_id' => $activeThreadId,
            ], $extra);

            if (! array_key_exists('needs_reply', $params)) {
                if ($needsReply && ! in_array($effectiveTab, ['auto', 'sent', 'spam'], true)) {
                    $params['needs_reply'] = '1';
                } elseif (! $needsReply && in_array($effectiveTab, ['customers', 'others'], true)) {
                    $params['needs_reply'] = '0';
                }
            }

            return array_filter($params, static fn (mixed $value): bool => $value !== null && $value !== '');
        };
        $ownerFirstName = static function (array $ownerOption): string {
            return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
        };
        $globalSearch = (bool) ($globalSearch ?? ($search !== ''));
    @endphp

    <h1 class="visually-hidden">Email Inbox</h1>

    <div class="wa-inbox-page email-inbox-page" id="email-inbox-page"
         data-csrf="{{ csrf_token() }}"
         data-defer-hydration="{{ ($deferThreadHydration ?? false) ? '1' : '0' }}"
         data-active-thread="{{ $activeThreadId }}"
         data-user-id="{{ auth()->id() }}"
         data-live-signature="{{ $liveSignature }}"
         data-live-signature-url="{{ route('email-inbox.live-signature') }}"
         data-echo-broadcaster="{{ $echoBroadcaster }}"
         data-echo-key="{{ $echoKey }}"
         data-echo-host="{{ $echoHost }}"
         data-echo-port="{{ $echoPort }}"
         data-echo-scheme="{{ $echoScheme }}"
         data-customer-360-url="{{ url('dashboard/service-cases') }}"
         data-reply-url="{{ $activeThread && ! empty($activeThread['reply_incoming_message_id']) ? route('email-inbox.messages.reply', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']]) : '' }}"
         data-template-preview-url="{{ $activeThread && ! empty($activeThread['reply_incoming_message_id']) ? route('email-inbox.messages.reply-preview', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']]) : '' }}">
        <div class="wa-inbox-shell">
            <aside class="wa-inbox-threads" aria-label="Email threads">
                <nav class="wa-inbox-tabs" aria-label="Thread categories">
                    @foreach(['customers', 'others', 'auto', 'sent', 'spam'] as $tabKey)
                        @php
                            $tabHrefParams = $inboxQuery(['tab' => $tabKey, 'thread_id' => null]);
                            if (in_array($tabKey, ['auto', 'sent', 'spam'], true)) {
                                unset($tabHrefParams['needs_reply']);
                            } else {
                                $tabHrefParams['needs_reply'] = '1';
                            }
                        @endphp
                        <a href="{{ route('email-inbox.index', $tabHrefParams) }}"
                           @class(['wa-inbox-tab', 'wa-inbox-tab--icon', 'is-active' => $tab === $tabKey])
                           title="{{ match ($tabKey) {
                               'customers' => 'Customers',
                               'others' => 'Others',
                               'auto' => 'Auto',
                               'sent' => 'Sent',
                               default => 'Spam',
                           } }}"
                           aria-label="{{ match ($tabKey) {
                               'customers' => 'Customers',
                               'others' => 'Others',
                               'auto' => 'Auto',
                               'sent' => 'Sent',
                               default => 'Spam',
                           } }}">
                            @if($tabKey === 'customers')
                                <i class="bi bi-person-check" aria-hidden="true"></i>
                            @elseif($tabKey === 'others')
                                <i class="bi bi-people" aria-hidden="true"></i>
                            @elseif($tabKey === 'sent')
                                <i class="bi bi-send" aria-hidden="true"></i>
                            @elseif($tabKey === 'auto')
                                <svg class="wa-inbox-tab-auto-svg" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">
                                    <path d="M11.6 3.4a5 5 0 0 1 .9 2.7"/>
                                    <path d="M12.5 6.1 14 5.6"/>
                                    <path d="M12.5 6.1l-.4 1.5"/>
                                    <path d="M4.4 12.6a5 5 0 0 1-.9-2.7"/>
                                    <path d="M3.5 9.9 2 10.4"/>
                                    <path d="M3.5 9.9l.4-1.5"/>
                                    <circle cx="8" cy="8" r="2.1"/>
                                    <path d="M8 4.9v.65M8 10.45v.65M4.9 8h.65M10.45 8h.65M5.75 5.75l.46.46M9.79 9.79l.46.46M5.75 10.25l.46-.46M9.79 6.21l.46-.46"/>
                                </svg>
                            @else
                                <i class="bi bi-slash-circle" aria-hidden="true"></i>
                            @endif
                        </a>
                    @endforeach
                </nav>
                <div class="wa-inbox-filter-row wa-inbox-filter-row--compact" id="emailInboxFilterRow">
                    <button type="button"
                            class="wa-inbox-filter-icon-btn {{ $searchExpanded ? 'is-active' : '' }}"
                            id="emailInboxSearchToggle"
                            aria-expanded="{{ $searchExpanded ? 'true' : 'false' }}"
                            aria-controls="emailInboxSearchPanel"
                            title="Search">🔍</button>
                    <button type="button"
                            class="wa-inbox-filter-icon-btn"
                            id="emailInboxManualRefresh"
                            title="Refresh inbox"
                            aria-label="Refresh inbox">↻</button>
                    <a href="{{ route('email-inbox.index', $inboxQuery($globalSearch
                            ? ['needs_reply' => '1', 'tab' => 'customers', 'thread_id' => null, 'q' => null]
                            : ['needs_reply' => $needsReply ? '0' : '1', 'tab' => 'customers', 'thread_id' => null, 'q' => null])) }}"
                       @class(['wa-inbox-needs-reply', 'email-inbox-needs-reply', 'is-active' => $needsReply && ! $globalSearch])>
                        Needs Reply
                        @if($needsReply && $needsReplyTotal !== null && $needsReplyTotal > 0)
                            <sup class="wa-inbox-needs-reply-count" aria-label="{{ (int) $needsReplyTotal }} need reply">{{ (int) $needsReplyTotal }}</sup>
                        @endif
                    </a>
                    <div class="wa-inbox-owner-filter dropdown">
                        @php
                            $ownerLabel = 'All';
                            $ownerFilterTitle = 'All Agents';
                            if ($ownerFilter === 'unassigned') {
                                $ownerLabel = 'Unassigned';
                                $ownerFilterTitle = 'Unassigned';
                            } elseif ($ownerFilter !== 'all' && ctype_digit((string) $ownerFilter)) {
                                $matchedOwner = collect($assignableOwners)->firstWhere('id', (int) $ownerFilter);
                                $ownerLabel = $matchedOwner ? $ownerFirstName($matchedOwner) : 'Agent';
                                $ownerFilterTitle = $matchedOwner['name'] ?? $ownerLabel;
                            }
                        @endphp
                        <button class="wa-inbox-owner-pill wa-inbox-owner-pill--compact dropdown-toggle"
                                type="button"
                                data-bs-toggle="dropdown"
                                aria-expanded="false"
                                title="{{ $ownerFilterTitle }}">
                            Owner: {{ $ownerLabel }}
                        </button>
                        <ul class="dropdown-menu dropdown-menu-sm">
                            <li><a class="dropdown-item {{ $ownerFilter === 'all' ? 'active' : '' }}" href="{{ route('email-inbox.index', $inboxQuery(['owner' => null])) }}">All Agents</a></li>
                            <li><a class="dropdown-item {{ $ownerFilter === 'unassigned' ? 'active' : '' }}" href="{{ route('email-inbox.index', $inboxQuery(['owner' => 'unassigned'])) }}">Unassigned</a></li>
                            @foreach($assignableOwners as $ownerOption)
                                <li>
                                    <a class="dropdown-item {{ (string) $ownerFilter === (string) $ownerOption['id'] ? 'active' : '' }}"
                                       href="{{ route('email-inbox.index', $inboxQuery(['owner' => (string) $ownerOption['id']])) }}"
                                       title="{{ $ownerOption['name'] }}">
                                        {{ $ownerFirstName($ownerOption) }}
                                    </a>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                </div>
                <form method="get" action="{{ route('email-inbox.index') }}"
                      class="wa-inbox-search-panel mb-0 {{ $searchExpanded ? '' : 'is-collapsed' }}"
                      id="emailInboxSearchPanel">
                    <input type="hidden" name="tab" value="{{ $tab }}">
                    @if($needsReply)
                        <input type="hidden" name="needs_reply" value="1">
                    @elseif(in_array($tab, ['customers', 'others'], true))
                        <input type="hidden" name="needs_reply" value="0">
                    @endif
                    @if($ownerFilter !== 'all')
                        <input type="hidden" name="owner" value="{{ $ownerFilter }}">
                    @endif
                    @if($activeThreadId)
                        <input type="hidden" name="thread_id" value="{{ $activeThreadId }}">
                    @endif
                    <div class="wa-inbox-search-wrap">
                        <input type="search"
                               name="q"
                               id="emailInboxSearchInput"
                               value="{{ $search }}"
                               class="form-control form-control-sm"
                               placeholder="Search subject, sender…"
                               autocomplete="off">
                        <button type="button"
                                class="wa-inbox-search-clear {{ $search !== '' ? '' : 'd-none' }}"
                                id="emailInboxSearchClear"
                                aria-label="Clear search"
                                title="Clear search">×</button>
                    </div>
                </form>
                <div id="emailInboxThreadListHost" class="email-inbox-thread-list-host {{ ($deferThreadHydration ?? false) ? 'is-shimmer' : '' }}">
                    @if($deferThreadHydration ?? false)
                        @include('email-inbox.partials.thread-list-skeleton')
                    @else
                        @include('email-inbox.partials.thread-list', [
                            'threads' => $threads,
                            'activeThreadId' => $activeThreadId,
                            'inboxQuery' => $inboxQuery,
                            'formatInboxTime' => $formatInboxTime,
                            'globalSearch' => $globalSearch,
                        ])
                    @endif
                </div>
            </aside>

            @if($showThreadPaneSkeleton ?? false)
                @include('email-inbox.partials.thread-pane-skeleton')
            @else
                @include('email-inbox.partials.thread-pane')
            @endif
        </div>
    </div>

    <div id="emailInboxImageLightbox"
         class="wa-inbox-image-lightbox email-inbox-image-lightbox"
         hidden
         role="dialog"
         aria-modal="true"
         aria-label="Email attachment preview">
        <button type="button" class="wa-inbox-image-lightbox__backdrop" data-email-lightbox-close aria-label="Close preview"></button>
        <div class="wa-inbox-image-lightbox__frame">
            <button type="button" class="wa-inbox-image-lightbox__close" data-email-lightbox-close aria-label="Close">×</button>
            <p class="email-inbox-image-lightbox__filename small text-white mb-2" id="emailInboxLightboxFilename"></p>
            <img src="" alt="Email attachment preview" class="wa-inbox-image-lightbox__img" id="emailInboxLightboxImg">
            <a href="#" class="btn btn-sm btn-light email-inbox-image-lightbox__download" id="emailInboxLightboxDownload" download>Download</a>
        </div>
    </div>

    @include('dashboard.partials.customer-360-drawer-host')
@endsection