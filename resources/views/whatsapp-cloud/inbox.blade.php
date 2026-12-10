@extends('layouts.app')

@section('title', 'WhatsApp Inbox')

@section('content')
    @php
        $withinWindow = (bool) ($activeThread['within_24h_window'] ?? false);
        $contactName = $activeThread['contact_name'] ?? null;
        $customerPhone = $activeThread['customer_phone'] ?? null;
        $customer360Url = $activeThread['customer_360_url'] ?? null;
        $findOrderUrl = $activeThread['find_order_url'] ?? null;
        $isSpamThread = (bool) ($activeThread['is_spam'] ?? false);
        $inboxQuery = static function (array $extra = []) use ($search, $tab, $needsReply, $activeWaId): array {
            return array_filter(array_merge([
                'q' => $search !== '' ? $search : null,
                'tab' => $tab,
                'needs_reply' => $needsReply ? '1' : null,
                'wa_id' => $activeWaId,
            ], $extra));
        };
    @endphp

    <div class="wa-inbox-page">
        <div class="wa-inbox-shell">
            <aside class="wa-inbox-threads" aria-label="WhatsApp threads">
                <nav class="wa-inbox-tabs" aria-label="Thread categories">
                    @foreach(['customers' => 'Customers', 'unknown' => 'Unknown', 'spam' => 'Spam'] as $tabKey => $tabLabel)
                        <a href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['tab' => $tabKey, 'wa_id' => null])) }}"
                           @class(['wa-inbox-tab', 'is-active' => $tab === $tabKey])>
                            {{ $tabLabel }} ({{ (int) ($tabCounts[$tabKey] ?? 0) }})
                        </a>
                    @endforeach
                </nav>
                <div class="wa-inbox-toolbar">
                    <form method="get" action="{{ route('whatsapp-cloud.inbox') }}" class="wa-inbox-search flex-grow-1 mb-0">
                        <input type="hidden" name="tab" value="{{ $tab }}">
                        @if($needsReply)
                            <input type="hidden" name="needs_reply" value="1">
                        @endif
                        @if($activeWaId)
                            <input type="hidden" name="wa_id" value="{{ $activeWaId }}">
                        @endif
                        <input type="search"
                               name="q"
                               value="{{ $search }}"
                               class="form-control form-control-sm"
                               placeholder="Search phone or name…"
                               autocomplete="off">
                    </form>
                    <a href="{{ route('whatsapp-cloud.inbox', $inboxQuery(['needs_reply' => $needsReply ? null : '1', 'wa_id' => $activeWaId])) }}"
                       @class(['wa-inbox-needs-reply', 'is-active' => $needsReply])>
                        Needs Reply
                    </a>
                </div>
                <ul class="wa-inbox-thread-list list-unstyled mb-0">
                    @forelse($threads as $thread)
                        @php
                            $isActive = $activeWaId === $thread['wa_id'];
                            $label = filled($thread['contact_name'] ?? null)
                                ? $thread['contact_name']
                                : ('+'.$thread['wa_id']);
                            $threadHref = route('whatsapp-cloud.inbox', array_filter([
                                'wa_id' => $thread['wa_id'],
                                'tab' => $tab,
                                'q' => $search !== '' ? $search : null,
                                'needs_reply' => $needsReply ? '1' : null,
                            ]));
                        @endphp
                        <li>
                            <a href="{{ $threadHref }}"
                               @class(['wa-inbox-thread-item', 'is-active' => $isActive])>
                                <div class="wa-inbox-thread-top">
                                    <span class="wa-inbox-thread-title">{{ $label }}</span>
                                    <span class="wa-inbox-thread-time">{{ $formatInboxTime($thread['created_at']) }}</span>
                                </div>
                                @if($tab === 'customers' && (filled($thread['desk_customer_name'] ?? null) || filled($thread['desk_reference'] ?? null)))
                                    <div class="wa-inbox-thread-desk text-muted small">
                                        {{ trim(($thread['desk_customer_name'] ?? '').' · '.($thread['desk_reference'] ?? ''), ' ·') }}
                                    </div>
                                @endif
                                @if(filled($thread['case_owner_initials'] ?? null))
                                    <span class="wa-inbox-case-owner-pill" title="Case owner {{ $thread['case_owner_name'] ?? '' }}">
                                        Case: {{ $thread['case_owner_initials'] }}
                                    </span>
                                @endif
                                <div class="wa-inbox-thread-bottom">
                                    <span class="wa-inbox-thread-preview">{{ Str::limit($thread['preview'], 72) }}</span>
                                    @if(! empty($thread['needs_reply']))
                                        <span class="wa-inbox-unread-dot" title="Needs reply" aria-hidden="true"></span>
                                    @endif
                                    @if($thread['within_24h_window'])
                                        <span class="wa-inbox-window-dot" title="24-hour reply window active" aria-hidden="true"></span>
                                    @endif
                                </div>
                            </a>
                        </li>
                    @empty
                        <li class="wa-inbox-empty p-3 text-muted small">No conversations in this tab.</li>
                    @endforelse
                </ul>
            </aside>

            <section class="wa-inbox-chat" @if($activeWaId) data-wa-active-id="{{ $activeWaId }}" @endif>
                @if($activeWaId && is_array($activeThread))
                    <header class="wa-inbox-chat-header">
                        <div>
                            <h1 class="h6 mb-0">{{ filled($contactName) ? $contactName : ('+'.$activeWaId) }}</h1>
                            <div class="text-muted small">+{{ $activeWaId }}@if($customerPhone) · {{ $customerPhone }}@endif</div>
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap">
                            @if($withinWindow)
                                <span class="badge text-bg-success">24h window open</span>
                            @else
                                <span class="badge text-bg-secondary">24h window closed</span>
                            @endif
                            @if(filled($customer360Url))
                                <a href="{{ $customer360Url }}" class="btn btn-sm btn-outline-primary" target="_blank" rel="noopener">
                                    Open Customer 360 →
                                </a>
                            @elseif(filled($findOrderUrl))
                                <a href="{{ $findOrderUrl }}" class="btn btn-sm btn-outline-secondary" target="_blank" rel="noopener">
                                    Find Order / Case →
                                </a>
                            @endif
                            <form method="post"
                                  action="{{ route('whatsapp-cloud.threads.spam', $activeWaId) }}"
                                  class="d-inline">
                                @csrf
                                <input type="hidden" name="q" value="{{ $search }}">
                                <input type="hidden" name="needs_reply" value="{{ $needsReply ? '1' : '' }}">
                                <button type="submit" class="btn btn-sm {{ $isSpamThread ? 'btn-outline-secondary' : 'btn-outline-danger' }}">
                                    {{ $isSpamThread ? 'Restore from Spam' : 'Mark Spam' }}
                                </button>
                            </form>
                        </div>
                    </header>

                    <div class="wa-inbox-messages" id="waInboxMessages" data-messages-url="{{ route('whatsapp-cloud.threads.messages', $activeWaId) }}">
                        @foreach($activeMessages as $msg)
                            @include('whatsapp-cloud.partials.message-bubble', ['msg' => $msg, 'formatInboxTime' => $formatInboxTime])
                        @endforeach
                    </div>

                    @if($withinWindow && ! empty($quickReplies))
                        <div class="wa-inbox-quick-replies" id="waQuickReplies">
                            @foreach($quickReplies as $quickReply)
                                <button type="button" class="wa-inbox-quick-reply-chip" data-quick-reply="{{ $quickReply }}">
                                    {{ Str::limit($quickReply, 36) }}
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <form method="post"
                          action="{{ route('whatsapp-cloud.threads.reply', $activeWaId) }}"
                          class="wa-inbox-composer"
                          id="waInboxComposer"
                          enctype="multipart/form-data">
                        @csrf
                        <textarea name="body"
                                  class="form-control"
                                  rows="2"
                                  placeholder="{{ $withinWindow ? 'Type a reply…' : 'Reply window closed' }}"
                                  @disabled(! $withinWindow)
                                  required
                                  maxlength="4096"></textarea>
                        <div class="wa-inbox-composer-actions">
                            @if($withinWindow)
                                <label class="wa-inbox-attach btn btn-outline-secondary" title="Attach image or PDF (max 10 MB)">
                                    📎
                                    <input type="file" name="file" id="waMediaInput" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" hidden>
                                </label>
                            @endif
                            <button type="submit" class="btn btn-success" @disabled(! $withinWindow)>Send</button>
                        </div>
                        @if(! $withinWindow)
                            <p class="wa-inbox-composer-hint text-muted small mb-0">
                                The 24-hour free reply window has expired. Template replies arrive in a later release.
                            </p>
                        @endif
                        @error('body')
                            <p class="text-danger small mb-0">{{ $message }}</p>
                        @enderror
                    </form>
                @else
                    <div class="wa-inbox-placeholder">
                        <p class="text-muted mb-0">Select a conversation to view messages.</p>
                    </div>
                @endif
            </section>
        </div>
    </div>

    <style>
        .wa-inbox-page { height: calc(100vh - 7rem); min-height: 420px; }
        .wa-inbox-shell { display: flex; height: 100%; border: 1px solid var(--bs-border-color); border-radius: 12px; overflow: hidden; background: var(--bs-body-bg); }
        .wa-inbox-threads { width: 300px; max-width: 36%; border-right: 1px solid var(--bs-border-color); display: flex; flex-direction: column; }
        .wa-inbox-tabs { display: flex; border-bottom: 1px solid var(--bs-border-color); }
        .wa-inbox-tab { flex: 1; padding: .45rem .25rem; text-align: center; font-size: .68rem; font-weight: 600; text-decoration: none; color: var(--bs-secondary-color); border-bottom: 2px solid transparent; }
        .wa-inbox-tab:hover { color: inherit; background: rgba(0,0,0,.02); }
        .wa-inbox-tab.is-active { color: var(--bs-primary); border-bottom-color: var(--bs-primary); }
        .wa-inbox-toolbar { display: flex; align-items: center; gap: .5rem; padding: .65rem .75rem; border-bottom: 1px solid var(--bs-border-color); }
        .wa-inbox-search { padding: 0; border: 0; }
        .wa-inbox-needs-reply { font-size: .72rem; font-weight: 600; padding: .25rem .55rem; border-radius: 999px; border: 1px solid var(--bs-border-color); text-decoration: none; color: var(--bs-secondary-color); white-space: nowrap; }
        .wa-inbox-needs-reply.is-active { background: rgba(25,135,84,.12); border-color: rgba(25,135,84,.35); color: #146c43; }
        .wa-inbox-thread-list { overflow-y: auto; flex: 1; }
        .wa-inbox-thread-item { display: block; padding: .65rem .75rem; text-decoration: none; color: inherit; border-bottom: 1px solid rgba(0,0,0,.04); }
        .wa-inbox-thread-item:hover { background: rgba(0,0,0,.03); }
        .wa-inbox-thread-item.is-active { background: rgba(25,135,84,.08); }
        .wa-inbox-thread-top, .wa-inbox-thread-bottom { display: flex; justify-content: space-between; gap: .5rem; align-items: center; }
        .wa-inbox-thread-desk { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; margin-bottom: .15rem; }
        .wa-inbox-case-owner-pill { display: inline-block; margin: 0 0 .2rem; font-size: .65rem; font-weight: 600; color: var(--bs-secondary-color); background: rgba(0,0,0,.04); border-radius: 999px; padding: .1rem .45rem; }
        .wa-inbox-thread-title { font-weight: 600; font-size: .9rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-inbox-thread-time { font-size: .72rem; color: var(--bs-secondary-color); white-space: nowrap; }
        .wa-inbox-thread-preview { font-size: .8rem; color: var(--bs-secondary-color); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1; }
        .wa-inbox-unread-dot { width: 8px; height: 8px; border-radius: 50%; background: #0d6efd; flex-shrink: 0; }
        .wa-inbox-window-dot { width: 8px; height: 8px; border-radius: 50%; background: #198754; flex-shrink: 0; }
        .wa-inbox-chat { flex: 1; display: flex; flex-direction: column; min-width: 0; }
        .wa-inbox-chat-header { padding: .85rem 1rem; border-bottom: 1px solid var(--bs-border-color); display: flex; justify-content: space-between; gap: 1rem; align-items: flex-start; }
        .wa-inbox-messages { flex: 1; overflow-y: auto; padding: 1rem; display: flex; flex-direction: column; gap: .65rem; background: #f8f9fa; }
        .wa-inbox-bubble { max-width: min(520px, 82%); padding: .55rem .75rem; border-radius: 12px; position: relative; }
        .wa-inbox-bubble--in { align-self: flex-start; background: #fff; border: 1px solid rgba(0,0,0,.06); }
        .wa-inbox-bubble--out { align-self: flex-end; background: #dcf8c6; border: 1px solid rgba(25,135,84,.12); }
        .wa-inbox-bubble-meta { margin-top: .35rem; font-size: .72rem; color: var(--bs-secondary-color); display: flex; align-items: center; gap: .35rem; justify-content: flex-end; }
        .wa-inbox-ticks { letter-spacing: -1px; }
        .wa-inbox-ticks--read { color: #0d6efd; }
        .wa-inbox-ticks--failed { color: #dc3545; font-weight: 600; }
        .wa-inbox-quick-replies { display: flex; flex-wrap: wrap; gap: .35rem; padding: .5rem 1rem 0; border-top: 1px solid var(--bs-border-color); }
        .wa-inbox-quick-reply-chip { border: 1px solid var(--bs-border-color); background: #fff; border-radius: 999px; font-size: .72rem; padding: .2rem .55rem; cursor: pointer; color: var(--bs-body-color); }
        .wa-inbox-quick-reply-chip:hover { background: rgba(25,135,84,.08); border-color: rgba(25,135,84,.25); }
        .wa-inbox-composer { padding: .75rem 1rem; border-top: 1px solid var(--bs-border-color); display: grid; grid-template-columns: 1fr auto; gap: .5rem; align-items: end; }
        .wa-inbox-composer textarea { resize: vertical; min-height: 2.5rem; grid-column: 1 / 2; }
        .wa-inbox-composer-actions { display: flex; align-items: center; gap: .35rem; }
        .wa-inbox-attach { margin: 0; line-height: 1; padding: .45rem .55rem; cursor: pointer; }
        .wa-inbox-composer-hint, .wa-inbox-composer .text-danger { grid-column: 1 / -1; }
        .wa-inbox-bubble-sender { font-size: .68rem; font-weight: 600; color: rgba(0,0,0,.45); margin-bottom: .2rem; }
        .wa-inbox-bubble-badge-auto { font-size: .62rem; font-weight: 600; text-transform: uppercase; letter-spacing: .02em; color: #6c757d; background: rgba(0,0,0,.06); border-radius: 4px; padding: .05rem .3rem; }
        .wa-inbox-placeholder { flex: 1; display: grid; place-items: center; }
        .wa-inbox-media-badge { font-size: .75rem; color: var(--bs-secondary-color); font-style: italic; }
        .wa-inbox-doc-chip { display: inline-flex; align-items: center; gap: .5rem; padding: .35rem .5rem; border-radius: 8px; background: rgba(0,0,0,.04); font-size: .85rem; }
    </style>

    @if($activeWaId)
        <script>
            (function () {
                const root = document.querySelector('[data-wa-active-id]');
                if (!root) return;
                const waId = root.dataset.waActiveId;
                const listEl = document.getElementById('waInboxMessages');
                const messagesUrl = listEl?.dataset.messagesUrl;
                const composer = document.getElementById('waInboxComposer');
                const textarea = composer?.querySelector('textarea');
                const mediaInput = document.getElementById('waMediaInput');
                const mediaUrl = @json(route('whatsapp-cloud.threads.media', $activeWaId));
                const csrf = composer?.querySelector('input[name="_token"]')?.value;
                if (!messagesUrl || !listEl) return;

                document.getElementById('waQuickReplies')?.addEventListener('click', function (event) {
                    const chip = event.target.closest('[data-quick-reply]');
                    if (!chip || !textarea) return;
                    textarea.value = chip.getAttribute('data-quick-reply') || '';
                    textarea.focus();
                });

                mediaInput?.addEventListener('change', async function () {
                    const file = mediaInput.files?.[0];
                    if (!file || !csrf) return;
                    const formData = new FormData();
                    formData.append('_token', csrf);
                    formData.append('file', file);
                    try {
                        const response = await fetch(mediaUrl, {
                            method: 'POST',
                            body: formData,
                            credentials: 'same-origin',
                            headers: { 'Accept': 'application/json' },
                        });
                        if (response.ok) {
                            const data = await response.json();
                            if (Array.isArray(data.thread?.messages)) mergeMessages(data.thread.messages);
                        }
                    } catch (e) {
                        /* ignore */
                    } finally {
                        mediaInput.value = '';
                    }
                });

                textarea?.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault();
                        if (!textarea.disabled) composer.requestSubmit();
                    }
                });

                let refreshTimer = null;

                function escapeHtml(value) {
                    return String(value ?? '').replace(/[&<>"']/g, function (ch) {
                        return ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'})[ch];
                    });
                }

                function formatTime(iso) {
                    if (!iso) return '';
                    try {
                        return new Date(iso).toLocaleString(undefined, { day: 'numeric', month: 'short', hour: 'numeric', minute: '2-digit' });
                    } catch (e) {
                        return '';
                    }
                }

                function deliveryMarkup(msg) {
                    if (msg.direction !== 'outbound') return '';
                    const status = msg.delivery_status || '';
                    if (status === 'read') return '<span class="wa-inbox-ticks wa-inbox-ticks--read" title="Read">✓✓</span>';
                    if (status === 'delivered') return '<span class="wa-inbox-ticks" title="Delivered">✓✓</span>';
                    if (status === 'sent') return '<span class="wa-inbox-ticks" title="Sent">✓</span>';
                    if (status === 'failed') {
                        const err = escapeHtml(msg.error_message || 'Failed');
                        return '<span class="wa-inbox-ticks wa-inbox-ticks--failed" title="' + err + '">failed</span>';
                    }
                    return '';
                }

                function mediaMarkup(msg) {
                    const mime = (msg.media_mime || '').toLowerCase();
                    const url = msg.media_url;
                    const status = msg.media_status;
                    if (status === 'pending') return '<div class="wa-inbox-media-badge">Syncing media…</div>';
                    if (status === 'ignored') return '<div class="wa-inbox-media-badge">Media skipped (spam)</div>';
                    if (status === 'expired') return '<div class="wa-inbox-media-badge">Media expired</div>';
                    if (status === 'failed') return '<div class="wa-inbox-media-badge">Media sync failed</div>';
                    if (status !== 'synced' || !url) return '';
                    if (mime.startsWith('image/')) {
                        return '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener"><img loading="lazy" src="' + escapeHtml(url) + '" style="max-width:260px; max-height:260px; border-radius:8px;" alt=""></a>';
                    }
                    if (mime.startsWith('audio/')) {
                        return '<audio controls preload="none" src="' + escapeHtml(url) + '"></audio>';
                    }
                    if (mime.startsWith('video/')) {
                        return '<video controls preload="none" style="max-width:280px" src="' + escapeHtml(url) + '"></video>';
                    }
                    const name = escapeHtml(msg.media_filename || 'Document');
                    const size = msg.media_size_bytes ? ' · ' + Math.round(msg.media_size_bytes / 1024) + ' KB' : '';
                    return '<div class="wa-inbox-doc-chip"><span>' + name + size + '</span><a href="' + escapeHtml(url) + '" target="_blank" rel="noopener">View / Download</a></div>';
                }

                function senderMarkup(msg) {
                    if (msg.direction !== 'outbound') return '';
                    if (msg.is_auto_reply) {
                        return '<div class="wa-inbox-bubble-sender"><span class="wa-inbox-bubble-badge-auto">Auto-reply</span></div>';
                    }
                    if (msg.sender_name) {
                        return '<div class="wa-inbox-bubble-sender">' + escapeHtml(msg.sender_name) + '</div>';
                    }
                    return '';
                }

                function bubbleHtml(msg) {
                    const outbound = msg.direction === 'outbound';
                    const body = escapeHtml(msg.body || '').replace(/\n/g, '<br>');
                    return '<div class="wa-inbox-bubble ' + (outbound ? 'wa-inbox-bubble--out' : 'wa-inbox-bubble--in') + '" data-msg-id="' + msg.id + '">' +
                        senderMarkup(msg) +
                        (body ? '<div class="wa-inbox-bubble-body">' + body + '</div>' : '') +
                        mediaMarkup(msg) +
                        '<div class="wa-inbox-bubble-meta"><span>' + formatTime(msg.created_at) + '</span>' + deliveryMarkup(msg) + '</div>' +
                        '</div>';
                }

                function mergeMessages(messages) {
                    const existing = new Map();
                    listEl.querySelectorAll('[data-msg-id]').forEach(function (node) {
                        existing.set(node.dataset.msgId, node);
                    });
                    messages.forEach(function (msg) {
                        const html = bubbleHtml(msg);
                        const current = existing.get(String(msg.id));
                        if (current) {
                            const wrapper = document.createElement('div');
                            wrapper.innerHTML = html;
                            const next = wrapper.firstElementChild;
                            if (next) current.replaceWith(next);
                        } else {
                            listEl.insertAdjacentHTML('beforeend', html);
                        }
                    });
                }

                async function refresh() {
                    if (document.visibilityState !== 'visible') return;
                    try {
                        const response = await fetch(messagesUrl, { headers: { 'Accept': 'application/json' }, credentials: 'same-origin' });
                        if (!response.ok) return;
                        const data = await response.json();
                        if (Array.isArray(data.messages)) mergeMessages(data.messages);
                    } catch (e) {
                        /* ignore transient network errors */
                    }
                }

                function schedule() {
                    clearInterval(refreshTimer);
                    refreshTimer = setInterval(refresh, 10000);
                }

                document.addEventListener('visibilitychange', schedule);
                schedule();
            })();
        </script>
    @endif
@endsection