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

            <section class="wa-inbox-chat" aria-label="Email thread">
                @if($activeThread)
                    <header class="wa-inbox-chat-header">
                        <div>
                            <div class="fw-bold">{{ $activeThread['subject'] }}</div>
                            <div class="text-muted small">
                                {{ $activeThread['from_name'] ?: $activeThread['from_email'] }}
                                @if(filled($activeThread['from_name'] ?? null) && filled($activeThread['from_email'] ?? null))
                                    &lt;{{ $activeThread['from_email'] }}&gt;
                                @endif
                            </div>
                            @if(! empty($activeThread['whatsapp']))
                                <a href="{{ $activeThread['whatsapp']['url'] }}" class="badge text-bg-success text-decoration-none mt-1">{{ $activeThread['whatsapp']['label'] }}</a>
                            @endif
                        </div>
                        <div class="d-flex flex-wrap gap-2 align-items-center justify-content-end">
                            <div class="dropdown">
                                <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">Owner</button>
                                <ul class="dropdown-menu dropdown-menu-sm">
                                    <li><button type="button" class="dropdown-item email-inbox-owner-pick" data-owner="">Unassigned</button></li>
                                    @foreach($assignableOwners as $ownerOption)
                                        <li>
                                            <button type="button" class="dropdown-item email-inbox-owner-pick {{ (int) ($activeThread['owner']['user_id'] ?? 0) === (int) $ownerOption['id'] ? 'active' : '' }}"
                                                    data-owner="{{ $ownerOption['id'] }}"
                                                    title="{{ $ownerOption['name'] }}">{{ $ownerFirstName($ownerOption) }}</button>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary email-inbox-bucket-btn" data-bucket="auto">Auto</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary email-inbox-bucket-btn" data-bucket="spam">Spam</button>
                            @php
                                $customer360IncidentId = $activeThread['desk']['incident_id'] ?? null;
                                $customer360OrderPk = $activeThread['desk']['order_pk'] ?? null;
                                $customer360Reference = $activeThread['desk']['order_id'] ?? null;
                                $customer360FetchUrl = null;
                                if ($customer360IncidentId) {
                                    $customer360FetchUrl = route('dashboard.service-cases.customer-360', ['incident' => $customer360IncidentId]);
                                } elseif ($customer360OrderPk) {
                                    $customer360FetchUrl = route('dashboard.orders.customer-360', ['order' => $customer360OrderPk]);
                                }
                            @endphp
                            @if(filled($customer360IncidentId) || filled($customer360FetchUrl))
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn"
                                        id="emailOpenCustomer360"
                                        @if(filled($customer360IncidentId)) data-incident-id="{{ $customer360IncidentId }}" @endif
                                        @if(filled($customer360FetchUrl)) data-customer-360-fetch-url="{{ $customer360FetchUrl }}" @endif
                                        @if(filled($customer360Reference)) data-reference-label="{{ $customer360Reference }}" @endif
                                        title="Open Customer 360"
                                        aria-label="Open Customer 360">
                                    <svg class="wa-inbox-icon-360" width="24" height="20" viewBox="0 0 28 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                                        <text x="14" y="8.5" text-anchor="middle" font-size="7.25" font-weight="700" fill="currentColor" font-family="system-ui, -apple-system, sans-serif">360°</text>
                                        <path d="M4.5 17.25a10.25 10.25 0 0 1 19 0" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                                        <path d="M21.25 15.25 23.75 17.5 21.5 19.75" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
                                    </svg>
                                </button>
                            @endif
                        </div>
                    </header>

                    <div class="wa-inbox-messages email-inbox-messages" id="emailInboxMessages">
                        @if(! empty($activeThread['is_zeptomail']))
                            <article class="email-inbox-stream-card email-inbox-stream-card--outbound email-inbox-zeptomail-detail w-100">
                                <p class="mb-2"><span class="badge rounded-pill text-bg-secondary">ZeptoMail</span>
                                    <span class="badge email-inbox-zeptomail-status ms-1">{{ $activeThread['zeptomail']['status_label'] ?? 'Sent' }}</span>
                                </p>
                                <dl class="row small mb-3 email-inbox-zeptomail-meta">
                                    <dt class="col-sm-3">From</dt>
                                    <dd class="col-sm-9">{{ $activeThread['from_name'] ?: $activeThread['from_email'] }} &lt;{{ $activeThread['from_email'] }}&gt;</dd>
                                    <dt class="col-sm-3">To</dt>
                                    <dd class="col-sm-9">{{ $activeThread['to_name'] ?: $activeThread['to_email'] }} &lt;{{ $activeThread['to_email'] }}&gt;</dd>
                                    <dt class="col-sm-3">Subject</dt>
                                    <dd class="col-sm-9">{{ $activeThread['subject'] }}</dd>
                                </dl>
                                <ul class="list-unstyled small mb-0 email-inbox-zeptomail-timeline">
                                    @foreach($activeThread['zeptomail']['timeline'] ?? [] as $step)
                                        <li class="d-flex justify-content-between gap-2 py-1 border-bottom">
                                            <span>{{ $step['label'] }}</span>
                                            <span class="text-muted">{{ ! empty($step['at']) ? $formatInboxTime($step['at']) : '—' }}</span>
                                        </li>
                                    @endforeach
                                </ul>
                                @if(! empty($activeThread['zeptomail']['bounce_reason']))
                                    <div class="alert alert-warning small mt-3 mb-0">{{ $activeThread['zeptomail']['bounce_reason'] }}</div>
                                @endif
                            </article>
                        @endif
                        @foreach($activeThread['messages'] as $message)
                            @if($message['type'] === 'inbound')
                                <article class="email-inbox-stream-card email-inbox-stream-card--inbound">
                                    <div class="small text-muted mb-1">{{ $message['from_name'] ?: $message['from_email'] }} · {{ $formatInboxTime($message['occurred_at']) }}</div>
                                    <div class="email-inbox-body">
                                        @if(! empty($message['body_html']))
                                            {!! $message['body_html'] !!}
                                        @else
                                            {!! nl2br(e((string) ($message['body_text'] ?? ''))) !!}
                                        @endif
                                    </div>
                                    @foreach($message['attachments'] ?? [] as $attachment)
                                        @if(! empty($attachment['attachment_id']))
                                            @php
                                                $attachName = (string) ($attachment['filename'] ?? 'Attachment');
                                                $attachExt = strtolower(pathinfo($attachName, PATHINFO_EXTENSION));
                                                $attachMime = strtolower((string) ($attachment['mime_type'] ?? ''));
                                                $attachBase = str_replace('__ID__', $attachment['attachment_id'], $message['attachment_download_base']);
                                                $attachInline = $attachBase.(str_contains($attachBase, '?') ? '&' : '?').'inline=1';
                                                $attachIsImage = str_starts_with($attachMime, 'image/')
                                                    || in_array($attachExt, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
                                                $attachIsPdf = $attachMime === 'application/pdf' || $attachExt === 'pdf';
                                            @endphp
                                            @if($attachIsImage)
                                                <button type="button"
                                                        class="email-inbox-attach-chip border-0 bg-transparent p-0"
                                                        data-email-image-lightbox
                                                        data-image-src="{{ $attachInline }}"
                                                        data-download-url="{{ $attachBase }}"
                                                        data-filename="{{ $attachName }}">
                                                    📎 {{ $attachName }}
                                                </button>
                                            @elseif($attachIsPdf)
                                                <a class="email-inbox-attach-chip" href="{{ $attachInline }}" target="_blank" rel="noopener">
                                                    📎 {{ $attachName }}
                                                </a>
                                            @else
                                                <a class="email-inbox-attach-chip" href="{{ $attachBase }}" download>
                                                    📎 {{ $attachName }}
                                                </a>
                                            @endif
                                        @else
                                            <span class="email-inbox-attach-chip opacity-50" title="Download unavailable">📎 {{ $attachment['filename'] ?? 'Attachment' }}</span>
                                        @endif
                                    @endforeach
                                </article>
                            @elseif($message['type'] === 'outbound')
                                <article class="email-inbox-stream-card email-inbox-stream-card--outbound">
                                    <div class="small text-muted mb-1">{{ $message['agent_name'] }} · {{ $formatInboxTime($message['occurred_at']) }}</div>
                                    <div class="email-inbox-body">
                                        @if(! empty($message['body_html']))
                                            {!! $message['body_html'] !!}
                                        @else
                                            {!! nl2br(e((string) ($message['body_text'] ?? ''))) !!}
                                        @endif
                                    </div>
                                    @foreach($message['attachments'] ?? [] as $attachment)
                                        <span class="email-inbox-attach-chip">📎 {{ $attachment['filename'] ?? 'Attachment' }}</span>
                                    @endforeach
                                </article>
                            @else
                                <article class="email-inbox-stream-card email-inbox-stream-card--note">
                                    <div class="small fw-semibold mb-1">Internal Note · {{ $message['agent_name'] }}</div>
                                    <div>{{ $message['body_text'] }}</div>
                                </article>
                            @endif
                        @endforeach
                    </div>

                    @if(in_array($activeThread['bucket'], ['customers', 'others'], true))
                        <footer class="wa-inbox-composer email-inbox-composer border-top" id="emailInboxComposer">
                            <div class="email-inbox-composer-row email-inbox-composer-row--header">
                                <div class="btn-group btn-group-sm" role="group">
                                    <button type="button" class="btn btn-outline-secondary active" data-composer-tab="reply">Reply</button>
                                    <button type="button" class="btn btn-outline-secondary" data-composer-tab="note">Note</button>
                                </div>
                                <span class="small text-muted">From: {{ $replyMailbox }}</span>
                            </div>
                            <textarea id="emailInboxComposerBody" class="form-control email-inbox-composer-textarea" rows="4" placeholder="Write a reply… Type / for canned templates"></textarea>
                            <div class="email-inbox-composer-row email-inbox-composer-row--actions">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <label class="btn btn-sm btn-outline-secondary mb-0">
                                        Attach
                                        <input type="file" id="emailInboxAttachInput" class="d-none" multiple
                                               accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip">
                                    </label>
                                    <div id="emailInboxAttachChips" class="d-flex flex-wrap gap-1"></div>
                                    <div class="dropdown">
                                        <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown">/ Templates</button>
                                        <ul class="dropdown-menu">
                                            @foreach($templates as $template)
                                                <li><button type="button" class="dropdown-item email-inbox-template-pick" data-template="{{ $template['key'] }}">{{ $template['label'] }}</button></li>
                                            @endforeach
                                        </ul>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-primary btn-sm" id="emailInboxSendBtn">Send Reply</button>
                            </div>
                            <input type="hidden" id="emailInboxNoteUrl" value="{{ route('email-inbox.threads.notes', ['threadId' => $activeThreadId]) }}">
                            <input type="hidden" id="emailInboxOwnerUrl" value="{{ route('email-inbox.threads.owner', ['threadId' => $activeThreadId]) }}">
                            <input type="hidden" id="emailInboxBucketUrl" value="{{ route('email-inbox.threads.bucket', ['threadId' => $activeThreadId]) }}">
                        </footer>
                    @endif
                @else
                    <div class="wa-inbox-empty-state p-5 text-muted">Select a thread to read and reply.</div>
                @endif
            </section>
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