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
                if ($needsReply && ! in_array($effectiveTab, ['auto', 'spam'], true)) {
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
    @endphp

    <div class="wa-inbox-page email-inbox-page" id="email-inbox-page"
         data-csrf="{{ csrf_token() }}"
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
         data-template-preview-url="{{ $activeThread && ! empty($activeThread['reply_incoming_message_id']) ? route('dashboard.incoming-email-messages.reply-preview', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']]) : '' }}">
        <div class="email-inbox-live-banner-wrap px-2 pt-1">
            <div id="emailInboxLiveBanner" class="email-inbox-live-banner" hidden>
                <button type="button" class="btn btn-sm btn-outline-primary rounded-pill" id="emailInboxLiveBannerRefresh">
                    New email arrived — Refresh
                </button>
            </div>
        </div>
        <div class="wa-inbox-shell">
            <aside class="wa-inbox-threads" aria-label="Email threads">
                <nav class="wa-inbox-tabs" aria-label="Thread categories">
                    @foreach(['customers' => 'Customers', 'others' => 'Others', 'auto' => 'Auto', 'spam' => 'Spam'] as $tabKey => $tabLabel)
                        <a href="{{ route('email-inbox.index', $inboxQuery(['tab' => $tabKey, 'thread_id' => null, 'needs_reply' => '0'])) }}"
                           @class(['wa-inbox-tab', 'is-active' => $tab === $tabKey])>
                            {{ $tabLabel }} ({{ (int) ($tabCounts[$tabKey] ?? 0) }})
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
                    <a href="{{ route('email-inbox.index', $inboxQuery(['needs_reply' => $needsReply ? '0' : '1', 'tab' => 'customers', 'thread_id' => null])) }}"
                       @class(['wa-inbox-needs-reply', 'email-inbox-needs-reply', 'is-active' => $needsReply])>
                        Needs Reply
                        @if($needsReply && $needsReplyTotal > 0)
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
                    <input type="search" name="q" value="{{ $search }}" class="form-control form-control-sm" placeholder="Search subject, sender…" autocomplete="off">
                </form>
                <ul class="wa-inbox-thread-list list-unstyled mb-0">
                    @forelse($threads as $thread)
                        @if(! empty($thread['section_divider']))
                            <li class="wa-inbox-thread-section-divider" aria-hidden="true">{{ $thread['section_divider'] }}</li>
                        @endif
                        @php
                            $isActive = $activeThreadId === $thread['thread_id'];
                            $dotClass = 'wa-inbox-unread-dot';
                            if (! empty($thread['sla_dot_class'])) {
                                $dotClass .= ' '.$thread['sla_dot_class'];
                            }
                            $href = route('email-inbox.index', $inboxQuery(['thread_id' => $thread['thread_id']]));
                        @endphp
                        <li>
                            <a href="{{ $href }}" @class(['wa-inbox-thread', 'wa-inbox-thread-item', 'is-active' => $isActive])>
                                <div class="wa-inbox-thread-top">
                                    <span class="wa-inbox-thread-title">{{ $thread['display_title'] }}</span>
                                    <span class="wa-inbox-thread-time">{{ $formatInboxTime($thread['sort_at']) }}</span>
                                </div>
                                @if(filled($thread['display_subtitle'] ?? null))
                                    <div class="wa-inbox-thread-desk text-muted small">{{ $thread['display_subtitle'] }}</div>
                                @endif
                                <div class="wa-inbox-thread-bottom">
                                    <span class="wa-inbox-thread-preview">
                                        @if(! empty($thread['has_attachments']))<span aria-hidden="true">📎 </span>@endif
                                        {{ Str::limit($thread['preview'], 72) }}
                                        @if(! empty($thread['is_zeptomail']))
                                            <span class="wa-inbox-delivery-status-pill">{{ $thread['zeptomail_status_label'] ?? 'Sent' }}</span>
                                        @endif
                                    </span>
                                    <span class="wa-inbox-thread-status">
                                        @if(! empty($thread['needs_reply']))
                                            <span class="{{ $dotClass }}" title="{{ $thread['sla_dot_tooltip'] ?? 'Needs reply' }}" aria-hidden="true"></span>
                                        @endif
                                        @if(empty($thread['is_zeptomail']))
                                            <span class="wa-inbox-owner-chip">{{ $thread['owner_initials'] ?? 'UA' }}</span>
                                        @endif
                                    </span>
                                </div>
                            </a>
                        </li>
                    @empty
                        <li class="wa-inbox-empty p-3 text-muted small">No threads in this tab.</li>
                    @endforelse
                </ul>
            </aside>

            @include('email-inbox.partials.thread-pane')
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