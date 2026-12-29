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
    $internalNoteMarkers = is_array($activeThread) ? ($activeThread['internal_note_markers'] ?? []) : [];
    $customer360Reference = is_array($activeThread)
        ? ($activeThread['order_id'] ?? ($activeThread['template_context']['order_id'] ?? null))
        : null;
    $windowExpiresAt = is_array($activeThread) ? ($activeThread['window_expires_at'] ?? null) : null;
    $findOrderUrl = is_array($activeThread) ? ($activeThread['find_order_url'] ?? null) : null;
    $isSpamThread = (bool) (is_array($activeThread) ? ($activeThread['is_spam'] ?? false) : false);
    $formatInboxDisplayPhone = static function (?string $waId, ?string $customerPhone): string {
        $waDigits = preg_replace('/\D+/', '', (string) ($waId ?? ''));
        $localDigits = preg_replace('/\D+/', '', (string) ($customerPhone ?? ''));
        if (strlen($waDigits) === 12 && str_starts_with($waDigits, '91')) {
            $indianLocal = substr($waDigits, 2);
            if (strlen($indianLocal) === 10) {
                return '+91 '.substr($indianLocal, 0, 5).' '.substr($indianLocal, 5);
            }
        }
        if ($waDigits !== '') {
            return '+'.$waDigits;
        }
        if (strlen($localDigits) === 10) {
            return '+91 '.substr($localDigits, 0, 5).' '.substr($localDigits, 5);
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
    $linkedPhoneSwitcher = is_array($activeThread) ? ($activeThread['linked_phone_switcher'] ?? null) : null;
    $crossPhoneTemplateNotes = is_array($activeThread) ? ($activeThread['cross_phone_template_notes'] ?? []) : [];
@endphp
<section class="wa-inbox-chat" @if($activeWaId) data-wa-active-id="{{ $activeWaId }}" @endif>
                @if($activeWaId && is_array($activeThread))
                    <header class="wa-inbox-chat-header">
                        <div class="wa-inbox-chat-header__identity">
                            @if(filled($contactName))
                                <h1 class="h6 mb-0">{{ $contactName }}</h1>
                                <div class="wa-inbox-chat-header__phone-row text-muted small">
                                    <span class="wa-inbox-chat-header__phone">{{ $displayPhone }}</span>
                                    @if(is_array($linkedPhoneSwitcher) && filled($linkedPhoneSwitcher['target_url'] ?? null))
                                        <a href="{{ $linkedPhoneSwitcher['target_url'] }}"
                                           class="wa-inbox-linked-phone-pill"
                                           title="{{ $linkedPhoneSwitcher['label'] }}">
                                            {{ $linkedPhoneSwitcher['label'] }}
                                        </a>
                                    @endif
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
                                    @if(is_array($linkedPhoneSwitcher) && filled($linkedPhoneSwitcher['target_url'] ?? null))
                                        <a href="{{ $linkedPhoneSwitcher['target_url'] }}"
                                           class="wa-inbox-linked-phone-pill"
                                           title="{{ $linkedPhoneSwitcher['label'] }}">
                                            {{ $linkedPhoneSwitcher['label'] }}
                                        </a>
                                    @endif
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
                        'internalNoteMarkers' => $internalNoteMarkers,
                        'crossPhoneTemplateNotes' => $crossPhoneTemplateNotes,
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
                                @if($withinWindow)
                                    <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waQuickRepliesBtn" title="Quick replies" aria-label="Quick replies">⚡</button>
                                @else
                                    <button type="button" class="btn btn-outline-secondary wa-icon-btn" id="waTemplatesBtn" title="Templates" aria-label="Templates">📄</button>
                                @endif
                                <button type="button" class="btn btn-outline-success wa-icon-btn" id="waUpiQrBtn" title="UPI QR" aria-label="UPI QR">₹</button>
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
                            'mediaUrl' => route('whatsapp-cloud.threads.media', $activeWaId),
                            'withinWindow' => $withinWindow,
                            'customerPhone' => $customerPhone ?? '',
                            'waId' => $activeWaId ?? '',
                            'contactName' => $contactName ?? '',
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

