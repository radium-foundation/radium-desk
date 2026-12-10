@extends('layouts.app')

@section('title', 'Email Inbox')

@push('vite')
    @vite(['resources/js/pages/email-inbox.js'])
@endpush

@section('content')
    @php
        $inboxQuery = static function (array $extra = []) use ($search, $tab, $needsReply, $ownerFilter, $activeThreadId, $searchExpanded): array {
            return array_filter(array_merge([
                'q' => $search !== '' ? $search : null,
                'search' => $searchExpanded ? '1' : null,
                'tab' => $tab,
                'needs_reply' => $needsReply ? '1' : '0',
                'owner' => ($ownerFilter ?? 'all') !== 'all' ? $ownerFilter : null,
                'thread_id' => $activeThreadId,
            ], $extra));
        };
    @endphp

    <nav aria-label="breadcrumb" class="mb-2">
        <ol class="breadcrumb mb-0 small">
            <li class="breadcrumb-item"><a href="{{ route('dashboard') }}">Home</a></li>
            <li class="breadcrumb-item">Desk</li>
            <li class="breadcrumb-item active" aria-current="page">Email Inbox</li>
        </ol>
    </nav>

    <div class="wa-inbox-page email-inbox-page" id="email-inbox-page"
         data-csrf="{{ csrf_token() }}"
         data-active-thread="{{ $activeThreadId }}"
         data-reply-url="{{ $activeThread && ! empty($activeThread['reply_incoming_message_id']) ? route('email-inbox.messages.reply', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']]) : '' }}">
        <div class="wa-inbox-shell">
            <aside class="wa-inbox-threads" aria-label="Email threads">
                <nav class="wa-inbox-tabs" aria-label="Thread categories">
                    @foreach(['customers' => 'Customers', 'others' => 'Others', 'auto' => 'Auto', 'spam' => 'Spam'] as $tabKey => $tabLabel)
                        <a href="{{ route('email-inbox.index', $inboxQuery(['tab' => $tabKey, 'thread_id' => null])) }}"
                           @class(['wa-inbox-tab', 'is-active' => $tab === $tabKey])>
                            {{ $tabLabel }} ({{ (int) ($tabCounts[$tabKey] ?? 0) }})
                        </a>
                    @endforeach
                </nav>
                <div class="wa-inbox-toolbar d-flex flex-wrap align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-link text-secondary px-1" id="emailInboxSearchToggle" aria-expanded="{{ $searchExpanded ? 'true' : 'false' }}" title="Search">🔍</button>
                    <a href="{{ route('email-inbox.index', $inboxQuery(['needs_reply' => $needsReply ? '0' : '1'])) }}"
                       @class(['wa-inbox-needs-reply', 'email-inbox-needs-reply', 'is-active' => $needsReply])>
                        Needs Reply
                        @if($needsReplyTotal > 0)<sup>{{ $needsReplyTotal }}</sup>@endif
                    </a>
                    <div class="dropdown ms-auto">
                        @php
                            $ownerLabel = 'All Agents';
                            if ($ownerFilter === 'unassigned') {
                                $ownerLabel = 'Unassigned';
                            } elseif ($ownerFilter !== 'all' && ctype_digit((string) $ownerFilter)) {
                                $ownerLabel = (string) (collect($assignableOwners)->firstWhere('id', (int) $ownerFilter)['name'] ?? 'Agent');
                            }
                        @endphp
                        <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" data-bs-toggle="dropdown" aria-expanded="false">
                            Owner: {{ $ownerLabel }}
                        </button>
                        <ul class="dropdown-menu dropdown-menu-sm">
                            <li><a class="dropdown-item {{ $ownerFilter === 'all' ? 'active' : '' }}" href="{{ route('email-inbox.index', $inboxQuery(['owner' => null])) }}">All Agents</a></li>
                            <li><a class="dropdown-item {{ $ownerFilter === 'unassigned' ? 'active' : '' }}" href="{{ route('email-inbox.index', $inboxQuery(['owner' => 'unassigned'])) }}">Unassigned</a></li>
                            @foreach($assignableOwners as $ownerOption)
                                <li>
                                    <a class="dropdown-item {{ (string) $ownerFilter === (string) $ownerOption['id'] ? 'active' : '' }}"
                                       href="{{ route('email-inbox.index', $inboxQuery(['owner' => (string) $ownerOption['id']])) }}">
                                        {{ $ownerOption['name'] }}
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
                    <input type="hidden" name="needs_reply" value="{{ $needsReply ? '1' : '0' }}">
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
                                    </span>
                                    <span class="wa-inbox-thread-status">
                                        @if(! empty($thread['needs_reply']))
                                            <span class="{{ $dotClass }}" title="{{ $thread['sla_dot_tooltip'] ?? 'Needs reply' }}" aria-hidden="true"></span>
                                        @endif
                                        <span class="wa-inbox-owner-chip">{{ $thread['owner_initials'] ?? 'UA' }}</span>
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
                                                    data-owner="{{ $ownerOption['id'] }}">{{ $ownerOption['name'] }}</button>
                                        </li>
                                    @endforeach
                                </ul>
                            </div>
                            <button type="button" class="btn btn-sm btn-outline-secondary email-inbox-bucket-btn" data-bucket="auto">Auto</button>
                            <button type="button" class="btn btn-sm btn-outline-secondary email-inbox-bucket-btn" data-bucket="spam">Spam</button>
                            @if(! empty($activeThread['customer_360_url']))
                                <a href="{{ $activeThread['customer_360_url'] }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">360°</a>
                            @endif
                        </div>
                    </header>

                    <div class="wa-inbox-messages email-inbox-messages" id="emailInboxMessages">
                        @foreach($activeThread['messages'] as $message)
                            @if($message['type'] === 'inbound')
                                <article class="email-inbox-stream-card email-inbox-stream-card--inbound">
                                    <div class="small text-muted mb-1">{{ $message['from_name'] ?: $message['from_email'] }} · {{ $formatInboxTime($message['occurred_at']) }}</div>
                                    <div class="email-inbox-body">{!! $message['body_html'] ?: nl2br(e((string) ($message['body_text'] ?? ''))) !!}</div>
                                    @foreach($message['attachments'] ?? [] as $attachment)
                                        @if(! empty($attachment['attachment_id']))
                                            <a class="email-inbox-attach-chip" href="{{ str_replace('__ID__', $attachment['attachment_id'], $message['attachment_download_base']) }}" target="_blank" rel="noopener">
                                                📎 {{ $attachment['filename'] ?? 'Attachment' }}
                                            </a>
                                        @else
                                            <span class="email-inbox-attach-chip opacity-50" title="Download unavailable">📎 {{ $attachment['filename'] ?? 'Attachment' }}</span>
                                        @endif
                                    @endforeach
                                </article>
                            @elseif($message['type'] === 'outbound')
                                <article class="email-inbox-stream-card email-inbox-stream-card--outbound">
                                    <div class="small text-muted mb-1">{{ $message['agent_name'] }} ({{ $message['mailbox'] }}) · {{ $formatInboxTime($message['occurred_at']) }}</div>
                                    <div class="email-inbox-body">{!! $message['body_html'] ?: nl2br(e((string) ($message['body_text'] ?? ''))) !!}</div>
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
                        <footer class="wa-inbox-composer border-top p-3" id="emailInboxComposer">
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <div class="btn-group btn-group-sm" role="group">
                                    <button type="button" class="btn btn-outline-secondary active" data-composer-tab="reply">Reply</button>
                                    <button type="button" class="btn btn-outline-secondary" data-composer-tab="note">Note</button>
                                </div>
                                <span class="small text-muted">From: {{ $replyMailbox }}</span>
                            </div>
                            <textarea id="emailInboxComposerBody" class="form-control mb-2" rows="4" placeholder="Write a reply… Type / for canned templates"></textarea>
                            <div class="d-flex flex-wrap gap-2 align-items-center justify-content-between">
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
@endsection