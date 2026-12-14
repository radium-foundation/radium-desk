@php
    $activeThread = $activeThread ?? null;
    $activeMessages = $activeMessages ?? [];
    $withinWindow = (bool) (is_array($activeThread) ? ($activeThread['within_24h_window'] ?? false) : false);
    $contactName = is_array($activeThread) ? ($activeThread['contact_name'] ?? null) : null;
    $customerPhone = is_array($activeThread) ? ($activeThread['customer_phone'] ?? null) : null;
    $incidentId = is_array($activeThread) ? ($activeThread['incident_id'] ?? null) : null;
    $activeCaseOwnerUserId = is_array($activeThread) ? ($activeThread['case_owner_user_id'] ?? null) : null;
    $activeCaseOwnerName = is_array($activeThread) ? ($activeThread['case_owner_name'] ?? null) : null;
    $crossChannelMarkers = is_array($activeThread) ? ($activeThread['cross_channel_markers'] ?? []) : [];
    $customer360Reference = is_array($activeThread)
        ? ($activeThread['order_id'] ?? ($activeThread['template_context']['order_id'] ?? null))
        : null;
    $windowExpiresAt = is_array($activeThread) ? ($activeThread['window_expires_at'] ?? null) : null;
    $findOrderUrl = is_array($activeThread) ? ($activeThread['find_order_url'] ?? null) : null;
    $isSpamThread = (bool) (is_array($activeThread) ? ($activeThread['is_spam'] ?? false) : false);
    $formatInboxDisplayPhone = static function (?string $waId, ?string $customerPhone): string {
        $waDigits = preg_replace('/\D+/', '', (string) ($waId ?? ''));
        $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? ''));
        if (strlen($localDigits) === 10) {
            return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
        }
        if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
            $indianLocal = substr($waDigits, 2);
            if (strlen($indianLocal) === 10) {
                return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
            }
        }
        if ($waDigits !== '') {
            return '+'.$waDigits;
        }

        return '';
    };
    $displayPhone = ($activeWaId ?? null) ? $formatInboxDisplayPhone($activeWaId, $customerPhone) : '';
    $ownerFirstName = static function (array $ownerOption): string {
        return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
    };
    $search = $search ?? '';
    $needsReply = $needsReply ?? false;
    $tab = $tab ?? 'customers';
    $ownerFilter = $ownerFilter ?? 'all';
    $quickReplies = $quickReplies ?? config('whatsapp_cloud.quick_replies', []);
    $waTemplates = $waTemplates ?? [];
    $templateContext = $templateContext ?? [];
    $assignableOwners = $assignableOwners ?? [];
    $formatInboxTime = $formatInboxTime ?? static fn ($at): string => '';
    $secondaryLink = is_array($activeThread) ? ($activeThread['secondary_link'] ?? []) : [];
    $showSecondaryUnlink = (bool) ($secondaryLink['is_secondary'] ?? false);
    $showSecondaryLink = (bool) ($secondaryLink['show_link_action'] ?? false);
    $linkedOrderId = $secondaryLink['linked_order_id'] ?? null;
@endphp
<section class="wa-inbox-chat" @if($activeWaId) data-wa-active-id="{{ $activeWaId }}" @endif>
                @if($activeWaId && is_array($activeThread))
                    <header class="wa-inbox-chat-header">
                        <div class="wa-inbox-chat-header__identity">
                            @if(filled($contactName))
                                <h1 class="h6 mb-0">{{ $contactName }}</h1>
                                <div class="wa-inbox-chat-header__phone-row text-muted small">
                                    <span class="wa-inbox-chat-header__phone">{{ $displayPhone }}</span>
                                    <form method="post"
                                          action="{{ route('whatsapp-cloud.threads.spam', $activeWaId) }}"
                                          class="d-inline mb-0">
                                        @csrf
                                        <input type="hidden" name="q" value="{{ $search }}">
                                        <input type="hidden" name="needs_reply" value="{{ $needsReply ? '1' : '' }}">
                                        <button type="submit"
                                                class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn wa-inbox-spam-btn {{ $isSpamThread ? '' : 'wa-inbox-spam-btn--mark' }}"
                                                title="{{ $isSpamThread ? 'Restore from Spam' : 'Mark Spam' }}"
                                                aria-label="{{ $isSpamThread ? 'Restore from Spam' : 'Mark Spam' }}">
                                            <i class="bi {{ $isSpamThread ? 'bi-arrow-counterclockwise' : 'bi-slash-circle' }}" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            @else
                                <div class="wa-inbox-chat-header__phone-row wa-inbox-chat-header__phone-row--primary">
                                    <h1 class="h6 mb-0 wa-inbox-chat-header__phone">{{ $displayPhone }}</h1>
                                    <form method="post"
                                          action="{{ route('whatsapp-cloud.threads.spam', $activeWaId) }}"
                                          class="d-inline mb-0">
                                        @csrf
                                        <input type="hidden" name="q" value="{{ $search }}">
                                        <input type="hidden" name="needs_reply" value="{{ $needsReply ? '1' : '' }}">
                                        <button type="submit"
                                                class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn wa-inbox-spam-btn {{ $isSpamThread ? '' : 'wa-inbox-spam-btn--mark' }}"
                                                title="{{ $isSpamThread ? 'Restore from Spam' : 'Mark Spam' }}"
                                                aria-label="{{ $isSpamThread ? 'Restore from Spam' : 'Mark Spam' }}">
                                            <i class="bi {{ $isSpamThread ? 'bi-arrow-counterclockwise' : 'bi-slash-circle' }}" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            @endif
                        </div>
                        <div class="d-flex align-items-center gap-2 flex-wrap wa-inbox-chat-header__actions">
                            @if($withinWindow)
                                <span class="wa-inbox-service-window-pill" title="WhatsApp 24-hour service window is open">
                                    <span class="wa-inbox-service-window-dot" aria-hidden="true"></span> Active
                                </span>
                            @endif
                            @if(filled($incidentId))
                                <div class="dropdown">
                                    <button type="button"
                                            class="wa-inbox-owner-pill wa-inbox-owner-pill--compact dropdown-toggle"
                                            data-bs-toggle="dropdown"
                                            aria-expanded="false"
                                            @if(filled($activeCaseOwnerName)) title="{{ $activeCaseOwnerName }}" @endif>
                                        Owner: {{ filled($activeCaseOwnerName) ? Str::before(trim($activeCaseOwnerName), ' ') : 'Unassigned' }}
                                    </button>
                                    <ul class="dropdown-menu dropdown-menu-sm">
                                        <li>
                                            <form method="post" action="{{ route('whatsapp-cloud.threads.owner', $activeWaId) }}" class="mb-0">
                                                @csrf
                                                <input type="hidden" name="assigned_to_user_id" value="">
                                                <button type="submit" class="dropdown-item">Unassigned</button>
                                            </form>
                                        </li>
                                        @foreach($assignableOwners ?? [] as $ownerOption)
                                            <li>
                                                <form method="post" action="{{ route('whatsapp-cloud.threads.owner', $activeWaId) }}" class="mb-0">
                                                    @csrf
                                                    <input type="hidden" name="assigned_to_user_id" value="{{ $ownerOption['id'] }}">
                                                    <button type="submit" class="dropdown-item {{ (int) $activeCaseOwnerUserId === (int) $ownerOption['id'] ? 'active' : '' }}" title="{{ $ownerOption['name'] }}">{{ $ownerFirstName($ownerOption) }}</button>
                                                </form>
                                            </li>
                                        @endforeach
                                    </ul>
                                </div>
                            @endif
                            <span class="wa-inbox-window-countdown"
                                  id="waWindowCountdown"
                                  data-wa-window-expires-at="{{ $windowExpiresAt }}"
                                  aria-live="polite">⏱ …</span>
                            @if($showSecondaryUnlink)
                                <button type="button"
                                        class="btn btn-sm btn-outline-danger wa-inbox-header-icon-btn wa-icon-btn"
                                        data-wa-secondary-unlink
                                        data-linked-order-id="{{ $linkedOrderId }}"
                                        data-unlink-url="{{ route('whatsapp-cloud.contacts.unlink', $activeWaId) }}"
                                        title="Unlink secondary contact ({{ $linkedOrderId }})"
                                        aria-label="Unlink secondary contact">
                                    <i class="bi bi-scissors" aria-hidden="true"></i>
                                </button>
                            @elseif($showSecondaryLink)
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn wa-icon-btn"
                                        data-wa-secondary-link
                                        data-link-url="{{ route('whatsapp-cloud.contacts.link', $activeWaId) }}"
                                        title="Link to Order / Customer"
                                        aria-label="Link to Order / Customer">
                                    <i class="bi bi-link-45deg" aria-hidden="true"></i>
                                </button>
                            @endif
                            @if(filled($incidentId))
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn"
                                        id="waOpenCustomer360"
                                        data-incident-id="{{ $incidentId }}"
                                        @if(filled($customer360Reference)) data-reference-label="{{ $customer360Reference }}" @endif
                                        title="Open Customer 360"
                                        aria-label="Open Customer 360">
                                    <i class="bi bi-person-vcard" aria-hidden="true"></i>
                                </button>
                            @elseif(filled($findOrderUrl))
                                <a href="{{ $findOrderUrl }}"
                                   class="btn btn-sm btn-outline-secondary"
                                   target="_blank"
                                   rel="noopener">
                                    Find Order / Case →
                                </a>
                            @endif
                        </div>
                    </header>

                    @include('whatsapp-cloud.partials.messages-container', [
                        'activeWaId' => $activeWaId,
                        'activeMessages' => $activeMessages,
                        'crossChannelMarkers' => $crossChannelMarkers,
                        'formatInboxTime' => $formatInboxTime,
                    ])

                    <div class="wa-inbox-composer-shell" id="waComposerShell">
                        <div class="wa-composer-error" id="waComposerError" role="alert" hidden></div>
                        <div class="wa-slash-menu" id="waSlashMenu" hidden role="listbox" aria-label="Quick reply shortcuts"></div>
                        <div class="wa-inbox-composer-tabs" role="tablist" aria-label="Composer mode">
                            <button type="button"
                                    class="wa-inbox-composer-tab wa-inbox-composer-tab--icon is-active"
                                    data-wa-composer-tab="reply"
                                    role="tab"
                                    aria-selected="true"
                                    title="Reply"
                                    aria-label="Reply"
                                    @unless($withinWindow) disabled @endunless>
                                <i class="bi bi-reply-fill" aria-hidden="true"></i>
                            </button>
                            <button type="button"
                                    class="wa-inbox-composer-tab wa-inbox-composer-tab--icon"
                                    data-wa-composer-tab="note"
                                    role="tab"
                                    aria-selected="false"
                                    title="Internal Note"
                                    aria-label="Internal Note">
                                <i class="bi bi-sticky" aria-hidden="true"></i>
                            </button>
                            @if(! empty($activeThread['is_archived_from_needs_reply']))
                                <form method="post"
                                      action="{{ route('whatsapp-cloud.threads.unarchive', $activeWaId) }}"
                                      class="d-inline mb-0">
                                    @csrf
                                    <input type="hidden" name="tab" value="{{ $tab }}">
                                    <input type="hidden" name="owner" value="{{ $ownerFilter !== 'all' ? $ownerFilter : '' }}">
                                    <input type="hidden" name="needs_reply" value="1">
                                    <input type="hidden" name="q" value="{{ $search }}">
                                    <button type="submit"
                                            class="wa-inbox-composer-tab wa-inbox-composer-tab--icon text-primary"
                                            title="Unarchive — restore to Needs Reply"
                                            aria-label="Unarchive — restore to Needs Reply">
                                        <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @else
                                <form method="post"
                                      action="{{ route('whatsapp-cloud.threads.archive', $activeWaId) }}"
                                      class="d-inline mb-0">
                                    @csrf
                                    <input type="hidden" name="tab" value="{{ $tab }}">
                                    <input type="hidden" name="owner" value="{{ $ownerFilter !== 'all' ? $ownerFilter : '' }}">
                                    <input type="hidden" name="needs_reply" value="1">
                                    <input type="hidden" name="q" value="{{ $search }}">
                                    <button type="submit"
                                            class="wa-inbox-composer-tab wa-inbox-composer-tab--icon"
                                            title="Archive — dismiss from Needs Reply"
                                            aria-label="Archive — dismiss from Needs Reply">
                                        <i class="bi bi-archive" aria-hidden="true"></i>
                                    </button>
                                </form>
                            @endif
                        </div>
                        @unless($withinWindow)
                            <div class="wa-inbox-composer-expired" id="waComposerExpiredBanner">
                                <span class="text-muted small">24-hour free reply window has expired.</span>
                                <button type="button" class="btn btn-primary btn-sm" id="waTemplatesExpiredBtn">📄 Send a Template</button>
                            </div>
                        @endunless
                        <form method="post"
                              action="{{ route('whatsapp-cloud.threads.reply', $activeWaId) }}"
                              class="wa-inbox-composer"
                              id="waInboxComposer"
                              data-note-url="{{ route('whatsapp-cloud.threads.note', $activeWaId) }}"
                              data-within-window="{{ $withinWindow ? '1' : '0' }}"
                              enctype="multipart/form-data">
                            @csrf
                            <input type="hidden" name="tab" value="{{ $tab }}">
                            <input type="hidden" name="owner" value="{{ $ownerFilter !== 'all' ? $ownerFilter : '' }}">
                            <input type="hidden" name="needs_reply" value="{{ $needsReply ? '1' : '0' }}">
                            <input type="hidden" name="q" value="{{ $search }}">
                            <textarea name="body"
                                      id="waComposerTextarea"
                                      class="form-control"
                                      rows="2"
                                      placeholder="Type a reply…  /"
                                      required
                                      maxlength="4096"></textarea>
                            <div class="wa-inbox-composer-actions" id="waComposerReplyActions">
                                @if($withinWindow)
                                    @include('inbox.partials.reply-translate-control')
                                @endif
                                <label class="wa-inbox-attach btn btn-outline-secondary" title="Attach image or PDF (max 10 MB)">
                                    📎
                                    <input type="file" name="file" id="waMediaInput" accept=".jpg,.jpeg,.png,.webp,.pdf,image/jpeg,image/png,image/webp,application/pdf" hidden>
                                </label>
                                <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waQuickRepliesBtn" title="Quick replies" aria-label="Quick replies">⚡</button>
                                <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waTemplatesBtn" title="Templates" aria-label="Templates">📄</button>
                                <button type="submit" class="btn btn-success" id="waComposerSendBtn">Send</button>
                            </div>
                            <div class="wa-inbox-composer-actions d-none" id="waComposerNoteActions">
                                <button type="submit" class="btn btn-success" id="waComposerNoteSubmit">Save note</button>
                            </div>
                            @error('body')
                                <p class="text-danger small mb-0">{{ $message }}</p>
                            @enderror
                        </form>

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

    @include('dashboard.partials.customer-360-drawer-host')

    <div id="waInboxImageLightbox"
         class="wa-inbox-image-lightbox"
         hidden
         role="dialog"
         aria-modal="true"
         aria-label="Image preview">
        <button type="button" class="wa-inbox-image-lightbox__backdrop" data-wa-lightbox-close aria-label="Close preview"></button>
        <div class="wa-inbox-image-lightbox__frame">
            <button type="button" class="wa-inbox-image-lightbox__close" data-wa-lightbox-close aria-label="Close">×</button>
            <a href="#" class="wa-inbox-image-lightbox__open-tab" id="waInboxLightboxOpenTab" target="_blank" rel="noopener" title="Open in new tab" aria-label="Open in new tab">
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
            </a>
            <img src="" alt="WhatsApp media preview" class="wa-inbox-image-lightbox__img" id="waInboxLightboxImg">
        </div>
    </div>

    @push('vite')
        @vite('resources/js/pages/whatsapp-inbox.js')
    @endpush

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
                const composerErrorEl = document.getElementById('waComposerError');
                if (!messagesUrl || !listEl) return;

                function showComposerError(message) {
                    if (!composerErrorEl || !message) return;
                    composerErrorEl.textContent = message;
                    composerErrorEl.hidden = false;
                }

                function clearComposerError() {
                    if (!composerErrorEl) return;
                    composerErrorEl.textContent = '';
                    composerErrorEl.hidden = true;
                }

                async function readJsonErrorMessage(response, fallback) {
                    try {
                        const data = await response.json();
                        if (data && typeof data.message === 'string' && data.message !== '') {
                            return data.message;
                        }
                        if (data && data.errors && typeof data.errors === 'object') {
                            const firstKey = Object.keys(data.errors)[0];
                            const first = firstKey ? data.errors[firstKey] : null;
                            if (Array.isArray(first) && first[0]) {
                                return String(first[0]);
                            }
                        }
                    } catch (e) {
                        /* ignore */
                    }
                    return fallback;
                }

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

                function normalizeTemplateContextValue(value) {
                    if (value === null || value === undefined) {
                        return '';
                    }
                    const str = String(value).trim();
                    if (str === '' || str.toLowerCase() === 'null' || str.toLowerCase() === 'undefined') {
                        return '';
                    }
                    return str;
                }

                function templateVarPlaceholder(key) {
                    const labels = {
                        device_model: 'Enter device model',
                        customer_name: 'Enter customer name',
                        order_id: 'Enter order ID',
                    };
                    if (labels[key]) {
                        return labels[key];
                    }
                    return 'Enter ' + String(key || 'value').replace(/_/g, ' ');
                }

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
                        const val = normalizeTemplateContextValue(ctx[key]);
                        const placeholder = templateVarPlaceholder(key);
                        return '<label for="waTplVar' + index + '">' + escapeHtml(key.replace(/_/g, ' ')) + '</label>' +
                            '<input type="text" class="form-control wa-tpl-var" id="waTplVar' + index + '" data-var-key="' + escapeHtml(key) + '" value="' + escapeHtml(val) + '" placeholder="' + escapeHtml(placeholder) + '" maxlength="512">';
                    }).join('');
                    renderTemplatePreview();
                });

                templateVariableFields?.addEventListener('input', renderTemplatePreview);

                function collectTemplateParameters() {
                    return Array.from(templateVariableFields?.querySelectorAll('.wa-tpl-var') || []).map(function (input) {
                        return normalizeTemplateContextValue(input.value);
                    });
                }

                function renderTemplatePreview() {
                    if (!selectedTemplate || !templatePreview) return;
                    let text = selectedTemplate.preview || '';
                    const params = collectTemplateParameters();
                    params.forEach(function (value, index) {
                        const token = '{{' + (index + 1) + '}}';
                        const replacement = value !== '' ? value : token;
                        text = text.split(token).join(replacement);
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
                            clearComposerError();
                            closeTemplatesPanel();
                        } else if (response.status === 422) {
                            const message = await readJsonErrorMessage(response, 'Could not send template.');
                            showComposerError(message);
                        } else {
                            showComposerError('Could not send template. Please try again.');
                        }
                    } catch (e) {
                        showComposerError('Could not send template. Please check your connection and try again.');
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
                            clearComposerError();
                        } else if (response.status === 422) {
                            const message = await readJsonErrorMessage(response, 'Could not send media.');
                            showComposerError(message);
                        } else {
                            showComposerError('Could not send media. Please try again.');
                        }
                    } catch (e) {
                        showComposerError('Could not send media. Please check your connection and try again.');
                    } finally {
                        mediaInput.value = '';
                    }
                });

                composer?.addEventListener('submit', async function (event) {
                    if (!composer || !textarea || !csrf) return;
                    event.preventDefault();
                    const body = textarea.value.trim();
                    if (!body) return;
                    const composerMode = composer.dataset.composerMode || 'reply';
                    const postUrl = composerMode === 'note'
                        ? (composer.dataset.noteUrl || composer.action)
                        : composer.action;
                    const submitButtons = composer.querySelectorAll('button[type="submit"]');
                    submitButtons.forEach(function (btn) { btn.disabled = true; });
                    clearComposerError();
                    try {
                        const response = await fetch(postUrl, {
                            method: 'POST',
                            credentials: 'same-origin',
                            headers: {
                                'Accept': 'application/json',
                                'Content-Type': 'application/json',
                                'X-CSRF-TOKEN': csrf,
                            },
                            body: JSON.stringify({ body: body }),
                        });
                        if (response.ok) {
                            const data = await response.json();
                            if (composerMode === 'reply' && Array.isArray(data.thread?.messages)) {
                                mergeMessages(data.thread.messages);
                            }
                            textarea.value = '';
                            closeSlashMenu();
                        } else if (response.status === 422) {
                            const message = await readJsonErrorMessage(response, 'Could not send message.');
                            showComposerError(message);
                        } else {
                            showComposerError('Could not send message. Please try again.');
                        }
                    } catch (e) {
                        showComposerError('Could not send message. Please check your connection and try again.');
                    } finally {
                        submitButtons.forEach(function (btn) { btn.disabled = false; });
                    }
                });

                textarea?.addEventListener('keydown', function (event) {
                    if (slashMenu && !slashMenu.hidden && slashItems.length > 0) return;
                    if (event.key === 'Enter' && !event.shiftKey) {
                        event.preventDefault();
                        composer?.dispatchEvent(new Event('submit', { cancelable: true, bubbles: true }));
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

                const loadedMediaIds = new Set();

                function formatMediaSize(bytes) {
                    const n = Number(bytes);
                    if (!n || n < 1) return '';
                    if (n >= 1048576) return (Math.round((n / 1048576) * 10) / 10) + ' MB';
                    if (n >= 1024) return (Math.round((n / 1024) * 10) / 10) + ' KB';
                    return n + ' B';
                }

                function mediaLoadInfo(msg) {
                    const mime = (msg.media_mime || '').toLowerCase();
                    const messageType = (msg.message_type || '').toLowerCase();
                    if (messageType === 'sticker') {
                        return { label: 'Sticker', loadAria: 'Load Sticker', kind: 'image', icon: '🏷️' };
                    }
                    if (mime.startsWith('image/')) {
                        return { label: 'Photo', loadAria: 'Load Photo', kind: 'image', icon: '📷' };
                    }
                    if (mime.startsWith('video/')) {
                        return { label: 'Video', loadAria: 'Load Video', kind: 'video', icon: '🎬' };
                    }
                    if (mime.startsWith('audio/')) {
                        return { label: 'Audio', loadAria: 'Load Audio', kind: 'audio', icon: '🎵' };
                    }
                    return null;
                }

                function loadedMediaHtml(url, kind) {
                    const safeUrl = escapeHtml(url);
                    if (kind === 'image') {
                        return '<button type="button" class="wa-inbox-media-img-btn" data-wa-image-lightbox data-image-src="' + safeUrl + '">' +
                            '<img src="' + safeUrl + '" class="wa-inbox-media-img" alt="WhatsApp media">' +
                            '</button>';
                    }
                    if (kind === 'video') {
                        return '<video controls autoplay playsinline class="wa-inbox-media-video" src="' + safeUrl + '"></video>';
                    }
                    if (kind === 'audio') {
                        return '<audio controls autoplay class="wa-inbox-media-audio" src="' + safeUrl + '"></audio>';
                    }
                    return '';
                }

                function mediaPlaceholderMarkup(msg, url) {
                    const info = mediaLoadInfo(msg);
                    if (info) {
                        const sizeLabel = formatMediaSize(msg.media_size_bytes);
                        const summary = escapeHtml(info.label) + (sizeLabel ? ' · ' + escapeHtml(sizeLabel) : '');
                        const loadAria = escapeHtml(info.loadAria);
                        return '<button type="button" class="wa-inbox-media-placeholder wa-inbox-media-placeholder--load" data-wa-load-media data-media-url="' + escapeHtml(url) + '" data-media-kind="' + escapeHtml(info.kind) + '" title="' + loadAria + '" aria-label="' + loadAria + '">' +
                            '<span class="wa-inbox-media-placeholder__summary">' +
                            '<span class="wa-inbox-media-placeholder__icon" aria-hidden="true">' + info.icon + '</span>' +
                            '<span class="wa-inbox-media-placeholder__summary-text">' + summary + '</span>' +
                            '</span>' +
                            '<i class="bi bi-arrow-clockwise wa-inbox-media-placeholder__refresh" aria-hidden="true"></i>' +
                            '</button>';
                    }
                    const mime = (msg.media_mime || '').toLowerCase();
                    const name = escapeHtml(msg.media_filename || 'Document');
                    const sizeLabel = formatMediaSize(msg.media_size_bytes);
                    const meta = sizeLabel ? name + ' · ' + escapeHtml(sizeLabel) : name;
                    const openLabel = mime.includes('pdf') ? 'Open PDF' : 'Open File';
                    return '<a href="' + escapeHtml(url) + '" target="_blank" rel="noopener" class="wa-inbox-media-placeholder wa-inbox-media-placeholder--file">' +
                        '<span class="wa-inbox-media-placeholder__icon" aria-hidden="true">📄</span>' +
                        '<span class="wa-inbox-media-placeholder__body">' +
                        '<span class="wa-inbox-media-placeholder__label">Document</span>' +
                        '<span class="wa-inbox-media-placeholder__meta">' + meta + '</span>' +
                        '<span class="wa-inbox-media-placeholder__action">' + escapeHtml(openLabel) + '</span>' +
                        '</span></a>';
                }

                function mediaMarkup(msg) {
                    const url = msg.media_url;
                    const status = msg.media_status;
                    if (status === 'pending') return '<div class="wa-inbox-media-badge">Syncing media…</div>';
                    if (status === 'ignored') return '<div class="wa-inbox-media-badge">Media skipped (spam)</div>';
                    if (status === 'expired') return '<div class="wa-inbox-media-badge">Media expired</div>';
                    if (status === 'failed') return '<div class="wa-inbox-media-badge">Media sync failed</div>';
                    if (status !== 'synced' || !url) return '';
                    if (loadedMediaIds.has(String(msg.id))) {
                        const info = mediaLoadInfo(msg);
                        if (info) return loadedMediaHtml(url, info.kind);
                    }
                    return mediaPlaceholderMarkup(msg, url);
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
                    const templateTag = msg.body_is_template
                        ? '<span class="wa-inbox-bubble-template-tag">Template</span>'
                        : '';
                    return '<div class="wa-inbox-bubble ' + (outbound ? 'wa-inbox-bubble--out' : 'wa-inbox-bubble--in') + '" data-msg-id="' + msg.id + '">' +
                        senderMarkup(msg) +
                        (body ? '<div class="wa-inbox-bubble-body">' + body + '</div>' + templateTag : '') +
                        mediaMarkup(msg) +
                        '<div class="wa-inbox-bubble-meta"><span>' + formatTime(msg.created_at) + '</span>' + deliveryMarkup(msg) + '</div>' +
                        '</div>';
                }

                listEl.addEventListener('click', function (event) {
                    const btn = event.target.closest('[data-wa-load-media]');
                    if (!btn) return;
                    event.preventDefault();
                    const url = btn.getAttribute('data-media-url');
                    const kind = btn.getAttribute('data-media-kind');
                    const bubble = btn.closest('[data-msg-id]');
                    const msgId = bubble?.dataset.msgId;
                    if (msgId) loadedMediaIds.add(msgId);
                    const placeholder = btn.matches('.wa-inbox-media-placeholder--load')
                        ? btn
                        : btn.closest('.wa-inbox-media-placeholder');
                    if (!placeholder || !url || !kind) return;
                    const mount = document.createElement('div');
                    mount.innerHTML = loadedMediaHtml(url, kind);
                    const node = mount.firstElementChild;
                    if (node) placeholder.replaceWith(node);
                });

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
