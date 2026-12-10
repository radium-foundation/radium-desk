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

                    <div class="wa-inbox-composer-shell" id="waComposerShell">
                        @if($withinWindow)
                            <div class="wa-slash-menu" id="waSlashMenu" hidden role="listbox" aria-label="Quick reply shortcuts"></div>
                            <form method="post"
                                  action="{{ route('whatsapp-cloud.threads.reply', $activeWaId) }}"
                                  class="wa-inbox-composer"
                                  id="waInboxComposer"
                                  enctype="multipart/form-data">
                                @csrf
                                <textarea name="body"
                                          id="waComposerTextarea"
                                          class="form-control"
                                          rows="2"
                                          placeholder="Type a reply… or / for quick replies"
                                          required
                                          maxlength="4096"></textarea>
                                <div class="wa-inbox-composer-actions">
                                    <label class="wa-inbox-attach btn btn-outline-secondary" title="Attach image or PDF (max 10 MB)">
                                        📎
                                        <input type="file" name="file" id="waMediaInput" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" hidden>
                                    </label>
                                    <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waQuickRepliesBtn" title="Quick replies" aria-label="Quick replies">⚡</button>
                                    <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waTemplatesBtn" title="Templates" aria-label="Templates">📄</button>
                                    <button type="submit" class="btn btn-success">Send</button>
                                </div>
                                @error('body')
                                    <p class="text-danger small mb-0">{{ $message }}</p>
                                @enderror
                            </form>
                        @else
                            <div class="wa-inbox-composer-expired">
                                <span class="text-muted small">24-hour free reply window has expired.</span>
                                <button type="button" class="btn btn-primary btn-sm" id="waTemplatesExpiredBtn">📄 Send a Template</button>
                            </div>
                        @endif

                        <div class="wa-popover" id="waQuickRepliesPopover" hidden>
                            <input type="search" class="form-control form-control-sm mb-2" id="waQuickRepliesSearch" placeholder="Search quick replies…" autocomplete="off">
                            <ul class="wa-popover-list list-unstyled mb-0" id="waQuickRepliesList"></ul>
                        </div>

                        <div class="wa-templates-panel" id="waTemplatesPanel" hidden>
                            <div class="wa-templates-panel__inner">
                                <div class="wa-templates-panel__header">
                                    <strong>Send WhatsApp Template</strong>
                                    <button type="button" class="btn btn-sm btn-link" id="waTemplatesClose" aria-label="Close">✕</button>
                                </div>
                                <input type="search" class="form-control form-control-sm mb-2" id="waTemplatesSearch" placeholder="Search templates…" autocomplete="off">
                                <div class="wa-templates-list" id="waTemplatesList"></div>
                                <div id="waTemplateDetail" hidden>
                                    <div class="small text-muted mb-1" id="waTemplateDetailMeta"></div>
                                    <div id="waTemplateVariableFields" class="wa-template-vars"></div>
                                    <div class="wa-template-preview" id="waTemplatePreview" aria-live="polite"></div>
                                    <button type="button" class="btn btn-success btn-sm mt-2" id="waTemplateSendBtn">Send Template</button>
                                </div>
                            </div>
                        </div>
                    </div>

                    @php
                        $waComposerBoot = [
                            'quickReplies' => $quickReplies,
                            'templates' => $waTemplates,
                            'templateContext' => $templateContext,
                            'templateUrl' => route('whatsapp-cloud.threads.template', $activeWaId),
                            'withinWindow' => $withinWindow,
                        ];
                    @endphp
                    <script type="application/json" id="waComposerBoot">@json($waComposerBoot)</script>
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
        .wa-inbox-composer-shell { position: relative; border-top: 1px solid var(--bs-border-color); }
        .wa-inbox-composer { padding: .75rem 1rem; display: grid; grid-template-columns: 1fr auto; gap: .5rem; align-items: end; }
        .wa-inbox-composer textarea { resize: vertical; min-height: 2.5rem; grid-column: 1 / 2; }
        .wa-inbox-composer-actions { display: flex; align-items: center; gap: .35rem; flex-wrap: wrap; }
        .wa-inbox-attach, .wa-icon-btn { margin: 0; line-height: 1; padding: .45rem .55rem; cursor: pointer; }
        .wa-inbox-composer .text-danger { grid-column: 1 / -1; }
        .wa-inbox-composer-expired { display: flex; align-items: center; justify-content: space-between; gap: .75rem; flex-wrap: wrap; padding: .75rem 1rem; }
        .wa-slash-menu { position: absolute; left: 1rem; right: 4.5rem; bottom: 100%; margin-bottom: .35rem; max-height: 220px; overflow-y: auto; background: #fff; border: 1px solid var(--bs-border-color); border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.08); z-index: 20; }
        .wa-slash-item { display: block; width: 100%; text-align: left; border: 0; background: transparent; padding: .45rem .65rem; cursor: pointer; }
        .wa-slash-item:hover, .wa-slash-item.is-active { background: rgba(25,135,84,.08); }
        .wa-slash-item__row { display: flex; justify-content: space-between; gap: .5rem; font-size: .8rem; }
        .wa-slash-item__shortcut { font-weight: 600; color: var(--bs-primary); }
        .wa-slash-item__preview { font-size: .72rem; color: var(--bs-secondary-color); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-popover { position: absolute; right: 1rem; bottom: calc(100% + .35rem); width: min(320px, calc(100% - 2rem)); max-height: 260px; overflow: hidden; display: flex; flex-direction: column; background: #fff; border: 1px solid var(--bs-border-color); border-radius: 10px; box-shadow: 0 8px 24px rgba(0,0,0,.1); padding: .5rem; z-index: 25; }
        .wa-popover-list { overflow-y: auto; flex: 1; }
        .wa-popover-item { display: block; width: 100%; text-align: left; border: 0; background: transparent; padding: .4rem .45rem; border-radius: 6px; cursor: pointer; font-size: .82rem; }
        .wa-popover-item:hover { background: rgba(0,0,0,.04); }
        .wa-popover-item small { display: block; color: var(--bs-secondary-color); font-size: .72rem; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        .wa-templates-panel { position: fixed; inset: 0; background: rgba(0,0,0,.35); z-index: 1050; display: grid; place-items: center; padding: 1rem; }
        .wa-templates-panel__inner { width: min(480px, 100%); max-height: min(85vh, 640px); overflow: auto; background: var(--bs-body-bg); border-radius: 12px; padding: 1rem; border: 1px solid var(--bs-border-color); }
        .wa-templates-panel__header { display: flex; justify-content: space-between; align-items: center; margin-bottom: .5rem; }
        .wa-templates-group-title { font-size: .72rem; font-weight: 700; text-transform: uppercase; letter-spacing: .04em; color: var(--bs-secondary-color); margin: .5rem 0 .25rem; }
        .wa-template-pick { display: block; width: 100%; text-align: left; border: 1px solid transparent; background: rgba(0,0,0,.02); border-radius: 8px; padding: .45rem .55rem; margin-bottom: .35rem; cursor: pointer; font-size: .84rem; }
        .wa-template-pick:hover { border-color: rgba(25,135,84,.25); background: rgba(25,135,84,.06); }
        .wa-template-vars label { font-size: .75rem; font-weight: 600; margin-bottom: .15rem; }
        .wa-template-vars .form-control { margin-bottom: .45rem; font-size: .84rem; }
        .wa-template-preview { margin-top: .5rem; padding: .55rem .65rem; border-radius: 8px; background: #f8f9fa; border: 1px solid var(--bs-border-color); font-size: .84rem; white-space: pre-wrap; }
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
                const textarea = document.getElementById('waComposerTextarea');
                const mediaInput = document.getElementById('waMediaInput');
                const mediaUrl = @json(route('whatsapp-cloud.threads.media', $activeWaId));
                const csrf = composer?.querySelector('input[name="_token"]')?.value
                    || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                if (!messagesUrl || !listEl) return;

                const bootEl = document.getElementById('waComposerBoot');
                let composerBoot = { quickReplies: [], templates: [], templateContext: {}, templateUrl: '', withinWindow: false };
                if (bootEl) {
                    try {
                        composerBoot = JSON.parse(bootEl.textContent || '{}');
                    } catch (e) {
                        /* ignore */
                    }
                }

                const slashMenu = document.getElementById('waSlashMenu');
                const quickPopover = document.getElementById('waQuickRepliesPopover');
                const quickList = document.getElementById('waQuickRepliesList');
                const quickSearch = document.getElementById('waQuickRepliesSearch');
                const templatesPanel = document.getElementById('waTemplatesPanel');
                const templatesList = document.getElementById('waTemplatesList');
                const templatesSearch = document.getElementById('waTemplatesSearch');
                const templateDetail = document.getElementById('waTemplateDetail');
                const templateDetailMeta = document.getElementById('waTemplateDetailMeta');
                const templateVariableFields = document.getElementById('waTemplateVariableFields');
                const templatePreview = document.getElementById('waTemplatePreview');
                const templateSendBtn = document.getElementById('waTemplateSendBtn');
                let slashActiveIndex = 0;
                let slashItems = [];
                let selectedTemplate = null;

                function normalizeQuickReplies() {
                    return (composerBoot.quickReplies || []).filter(function (item) {
                        return item && typeof item === 'object' && item.body;
                    });
                }

                function insertQuickReply(body) {
                    if (!textarea || !body) return;
                    textarea.value = body;
                    textarea.focus();
                    closeSlashMenu();
                    closeQuickPopover();
                }

                function closeSlashMenu() {
                    if (slashMenu) slashMenu.hidden = true;
                    slashItems = [];
                    slashActiveIndex = 0;
                }

                function closeQuickPopover() {
                    if (quickPopover) quickPopover.hidden = true;
                }

                function closeTemplatesPanel() {
                    if (templatesPanel) templatesPanel.hidden = true;
                    selectedTemplate = null;
                    if (templateDetail) templateDetail.hidden = true;
                }

                function openTemplatesPanel() {
                    if (!templatesPanel) return;
                    templatesPanel.hidden = false;
                    renderTemplateList();
                    if (templatesSearch) {
                        templatesSearch.value = '';
                        templatesSearch.focus();
                    }
                }

                function filterQuickReplies(query) {
                    const q = String(query || '').toLowerCase();
                    return normalizeQuickReplies().filter(function (item) {
                        if (!q) return true;
                        return (item.shortcut || '').toLowerCase().includes(q)
                            || (item.label || '').toLowerCase().includes(q)
                            || (item.body || '').toLowerCase().includes(q);
                    });
                }

                function renderQuickPopoverList(query) {
                    if (!quickList) return;
                    const items = filterQuickReplies(query);
                    quickList.innerHTML = items.map(function (item, index) {
                        return '<li><button type="button" class="wa-popover-item" data-qr-index="' + index + '">' +
                            escapeHtml(item.label || item.shortcut || 'Reply') +
                            '<small>' + escapeHtml(item.body) + '</small></button></li>';
                    }).join('');
                    quickList._items = items;
                }

                function slashFilterFromText(value) {
                    if (!value.startsWith('/')) return null;
                    const rest = value.slice(1);
                    if (rest.includes('\n') || rest.includes(' ')) return null;
                    return rest.toLowerCase();
                }

                function renderSlashMenu(filter) {
                    if (!slashMenu || !textarea) return;
                    const items = normalizeQuickReplies().filter(function (item) {
                        if (!filter) return true;
                        const shortcut = (item.shortcut || '').toLowerCase();
                        const label = (item.label || '').toLowerCase();
                        return shortcut.startsWith(filter) || label.includes(filter) || shortcut.includes(filter);
                    });
                    slashItems = items;
                    slashActiveIndex = 0;
                    if (items.length === 0) {
                        closeSlashMenu();
                        return;
                    }
                    slashMenu.innerHTML = items.map(function (item, index) {
                        const active = index === 0 ? ' is-active' : '';
                        return '<button type="button" class="wa-slash-item' + active + '" data-index="' + index + '">' +
                            '<div class="wa-slash-item__row"><span class="wa-slash-item__shortcut">/' + escapeHtml(item.shortcut || 'reply') + '</span>' +
                            '<span>' + escapeHtml(item.label || '') + '</span></div>' +
                            '<div class="wa-slash-item__preview">' + escapeHtml(item.body) + '</div></button>';
                    }).join('');
                    slashMenu.hidden = false;
                }

                function highlightSlashIndex() {
                    if (!slashMenu) return;
                    slashMenu.querySelectorAll('.wa-slash-item').forEach(function (node, idx) {
                        node.classList.toggle('is-active', idx === slashActiveIndex);
                    });
                    const active = slashMenu.querySelector('.wa-slash-item.is-active');
                    if (active) active.scrollIntoView({ block: 'nearest' });
                }

                textarea?.addEventListener('input', function () {
                    const filter = slashFilterFromText(textarea.value);
                    if (filter === null) {
                        closeSlashMenu();
                        return;
                    }
                    renderSlashMenu(filter);
                });

                textarea?.addEventListener('keydown', function (event) {
                    if (!slashMenu || slashMenu.hidden || slashItems.length === 0) return;
                    if (event.key === 'ArrowDown') {
                        event.preventDefault();
                        slashActiveIndex = (slashActiveIndex + 1) % slashItems.length;
                        highlightSlashIndex();
                    } else if (event.key === 'ArrowUp') {
                        event.preventDefault();
                        slashActiveIndex = (slashActiveIndex - 1 + slashItems.length) % slashItems.length;
                        highlightSlashIndex();
                    } else if (event.key === 'Enter') {
                        event.preventDefault();
                        const pick = slashItems[slashActiveIndex];
                        if (pick) insertQuickReply(pick.body);
                    } else if (event.key === 'Escape') {
                        event.preventDefault();
                        closeSlashMenu();
                    }
                });

                slashMenu?.addEventListener('click', function (event) {
                    const btn = event.target.closest('.wa-slash-item');
                    if (!btn) return;
                    const pick = slashItems[parseInt(btn.getAttribute('data-index') || '0', 10)];
                    if (pick) insertQuickReply(pick.body);
                });

                document.getElementById('waQuickRepliesBtn')?.addEventListener('click', function () {
                    if (!quickPopover) return;
                    const open = quickPopover.hidden;
                    closeTemplatesPanel();
                    closeSlashMenu();
                    if (open) {
                        renderQuickPopoverList('');
                        quickPopover.hidden = false;
                        quickSearch?.focus();
                    } else {
                        closeQuickPopover();
                    }
                });

                quickSearch?.addEventListener('input', function () {
                    renderQuickPopoverList(quickSearch.value);
                });

                quickList?.addEventListener('click', function (event) {
                    const btn = event.target.closest('[data-qr-index]');
                    if (!btn || !quickList._items) return;
                    const pick = quickList._items[parseInt(btn.getAttribute('data-qr-index') || '0', 10)];
                    if (pick) insertQuickReply(pick.body);
                });

                function openTemplatesFromUi() {
                    closeQuickPopover();
                    closeSlashMenu();
                    openTemplatesPanel();
                }

                document.getElementById('waTemplatesBtn')?.addEventListener('click', openTemplatesFromUi);
                document.getElementById('waTemplatesExpiredBtn')?.addEventListener('click', openTemplatesFromUi);
                document.getElementById('waTemplatesClose')?.addEventListener('click', closeTemplatesPanel);
                templatesPanel?.addEventListener('click', function (event) {
                    if (event.target === templatesPanel) closeTemplatesPanel();
                });

                const templateCategories = ['Support', 'Orders', 'Follow-up', 'Test'];

                function filterTemplates(query) {
                    const q = String(query || '').toLowerCase();
                    return (composerBoot.templates || []).filter(function (tpl) {
                        if (!tpl || !tpl.name) return false;
                        if (!q) return true;
                        return (tpl.name || '').toLowerCase().includes(q)
                            || (tpl.label || '').toLowerCase().includes(q)
                            || (tpl.category || '').toLowerCase().includes(q)
                            || (tpl.preview || '').toLowerCase().includes(q);
                    });
                }

                function renderTemplateList() {
                    if (!templatesList) return;
                    const items = filterTemplates(templatesSearch?.value || '');
                    let html = '';
                    templateCategories.forEach(function (category) {
                        const group = items.filter(function (tpl) { return (tpl.category || '') === category; });
                        if (group.length === 0) return;
                        html += '<div class="wa-templates-group-title">' + escapeHtml(category) + '</div>';
                        group.forEach(function (tpl) {
                            html += '<button type="button" class="wa-template-pick" data-name="' + escapeHtml(tpl.name) + '">' +
                                escapeHtml(tpl.label || tpl.name) +
                                '<div class="small text-muted">' + escapeHtml((tpl.preview || '').slice(0, 96)) + '</div></button>';
                        });
                    });
                    templatesList.innerHTML = html || '<p class="text-muted small mb-0">No templates match your search.</p>';
                    if (templateDetail) templateDetail.hidden = true;
                }

                templatesSearch?.addEventListener('input', renderTemplateList);

                templatesList?.addEventListener('click', function (event) {
                    const btn = event.target.closest('.wa-template-pick');
                    if (!btn) return;
                    const name = btn.getAttribute('data-name');
                    selectedTemplate = (composerBoot.templates || []).find(function (tpl) { return tpl.name === name; }) || null;
                    if (!selectedTemplate || !templateDetail) return;
                    templateDetail.hidden = false;
                    templateDetailMeta.textContent = (selectedTemplate.category || '') + ' · ' + (selectedTemplate.name || '');
                    const ctx = composerBoot.templateContext || {};
                    const vars = Array.isArray(selectedTemplate.variables) ? selectedTemplate.variables : [];
                    templateVariableFields.innerHTML = vars.map(function (key, index) {
                        const val = ctx[key] || '';
                        return '<label for="waTplVar' + index + '">' + escapeHtml(key.replace(/_/g, ' ')) + '</label>' +
                            '<input type="text" class="form-control wa-tpl-var" id="waTplVar' + index + '" data-var-key="' + escapeHtml(key) + '" value="' + escapeHtml(val) + '" maxlength="512">';
                    }).join('');
                    renderTemplatePreview();
                });

                templateVariableFields?.addEventListener('input', renderTemplatePreview);

                function collectTemplateParameters() {
                    return Array.from(templateVariableFields?.querySelectorAll('.wa-tpl-var') || []).map(function (input) {
                        return input.value;
                    });
                }

                function renderTemplatePreview() {
                    if (!selectedTemplate || !templatePreview) return;
                    let text = selectedTemplate.preview || '';
                    const params = collectTemplateParameters();
                    params.forEach(function (value, index) {
                        const token = '{{' + (index + 1) + '}}';
                        text = text.split(token).join(value || '—');
                    });
                    templatePreview.textContent = text;
                }

                templateSendBtn?.addEventListener('click', async function () {
                    if (!selectedTemplate || !composerBoot.templateUrl || !csrf) return;
                    templateSendBtn.disabled = true;
                    try {
                        const response = await fetch(composerBoot.templateUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                            },
                            body: JSON.stringify({
                                template_name: selectedTemplate.name,
                                parameters: collectTemplateParameters(),
                            }),
                        });
                        if (response.ok) {
                            const data = await response.json();
                            if (Array.isArray(data.thread?.messages)) mergeMessages(data.thread.messages);
                            closeTemplatesPanel();
                        } else if (response.status === 422) {
                            const data = await response.json();
                            alert((data.errors?.template_name?.[0]) || data.message || 'Could not send template.');
                        }
                    } catch (e) {
                        /* ignore */
                    } finally {
                        templateSendBtn.disabled = false;
                    }
                });

                document.addEventListener('click', function (event) {
                    const target = event.target;
                    if (slashMenu && !slashMenu.hidden && !slashMenu.contains(target) && target !== textarea) {
                        closeSlashMenu();
                    }
                    if (quickPopover && !quickPopover.hidden
                        && !quickPopover.contains(target)
                        && target !== document.getElementById('waQuickRepliesBtn')) {
                        closeQuickPopover();
                    }
                });

                document.addEventListener('keydown', function (event) {
                    if (event.key === 'Escape') {
                        closeSlashMenu();
                        closeQuickPopover();
                        closeTemplatesPanel();
                    }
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
                    if (slashMenu && !slashMenu.hidden && slashItems.length > 0) return;
                    if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault();
                        composer?.requestSubmit();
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