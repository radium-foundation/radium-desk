@php
    $ownerFirstName = static function (array $ownerOption): string {
        return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
    };
    $replyUrl = $activeThread && ! empty($activeThread['reply_incoming_message_id'])
        ? route('email-inbox.messages.reply', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']])
        : '';
    $templatePreviewUrl = $activeThread && ! empty($activeThread['reply_incoming_message_id'])
        ? route('email-inbox.messages.reply-preview', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']])
        : '';
@endphp
<section class="wa-inbox-chat" aria-label="Email thread"
         data-email-reply-url="{{ $replyUrl }}"
         data-email-template-preview-url="{{ $templatePreviewUrl }}"
         data-email-active-thread="{{ $activeThreadId }}">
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
                                $secondaryLink = $activeThread['secondary_link'] ?? [];
                                $showSecondaryUnlink = (bool) ($secondaryLink['is_secondary'] ?? false);
                                $showSecondaryLink = (bool) ($secondaryLink['show_link_action'] ?? false);
                                $linkedOrderId = $secondaryLink['linked_order_id'] ?? null;
                                $senderEmail = strtolower(trim((string) ($activeThread['from_email'] ?? '')));
                            @endphp
                            @if($showSecondaryUnlink)
                                <button type="button"
                                        class="btn btn-sm btn-outline-danger wa-inbox-header-icon-btn wa-icon-btn"
                                        data-email-secondary-unlink
                                        data-sender-email="{{ $senderEmail }}"
                                        data-linked-order-id="{{ $linkedOrderId }}"
                                        data-unlink-url="{{ route('email-inbox.contacts.unlink') }}"
                                        title="Unlink secondary contact ({{ $linkedOrderId }})"
                                        aria-label="Unlink secondary contact">
                                    <i class="bi bi-scissors" aria-hidden="true"></i>
                                </button>
                            @elseif($showSecondaryLink)
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn wa-icon-btn"
                                        data-email-secondary-link
                                        data-sender-email="{{ $senderEmail }}"
                                        data-link-url="{{ route('email-inbox.contacts.link') }}"
                                        title="Link to Order / Customer"
                                        aria-label="Link to Order / Customer">
                                    <i class="bi bi-link-45deg" aria-hidden="true"></i>
                                </button>
                            @endif
                            @if(filled($customer360IncidentId) || filled($customer360FetchUrl))
                                <button type="button"
                                        class="btn btn-sm btn-outline-secondary wa-inbox-header-icon-btn"
                                        id="emailOpenCustomer360"
                                        @if(filled($customer360IncidentId)) data-incident-id="{{ $customer360IncidentId }}" @endif
                                        @if(filled($customer360FetchUrl)) data-customer-360-fetch-url="{{ $customer360FetchUrl }}" @endif
                                        @if(filled($customer360Reference)) data-reference-label="{{ $customer360Reference }}" @endif
                                        title="Open Customer 360"
                                        aria-label="Open Customer 360">
                                    <i class="bi bi-person-vcard" aria-hidden="true"></i>
                                </button>
                            @endif
                        </div>
                    </header>

                    @include('email-inbox.partials.messages-container', [
                        'activeThread' => $activeThread,
                        'formatInboxTime' => $formatInboxTime,
                    ])

                    @if(in_array($activeThread['bucket'], ['customers', 'others'], true))
                        <footer class="wa-inbox-composer email-inbox-composer border-top"
                                id="emailInboxComposer"
                                data-max-attachments="{{ (int) config('inbound_email.inbox.max_attachments', 3) }}"
                                data-max-attachment-bytes="{{ (int) config('inbound_email.inbox.max_attachment_mb', 10) * 1024 * 1024 }}">
                            @if(in_array(($activeThread['recipient_role'] ?? ''), ['cc', 'bcc'], true))
                                @php
                                    $replyContextKind = ($activeThread['recipient_role'] ?? '') === 'bcc' ? 'BCC' : 'CC';
                                    $replyContextTitleParts = [];
                                    if (filled($activeThread['to_display'] ?? null)) {
                                        $replyContextTitleParts[] = 'To: '.$activeThread['to_display'];
                                    }
                                    if (filled($activeThread['cc_display'] ?? null)) {
                                        $replyContextTitleParts[] = 'CC: '.$activeThread['cc_display'];
                                    }
                                    $replyContextTitle = $replyContextTitleParts !== []
                                        ? implode(' · ', $replyContextTitleParts)
                                        : $replyContextKind.' thread — reply goes to sender only';
                                @endphp
                                <div class="email-inbox-reply-context" role="status" title="{{ $replyContextTitle }}">
                                    {{ $replyContextKind }} thread — reply goes to sender only
                                </div>
                            @endif
                            <div class="email-inbox-composer-row email-inbox-composer-row--header">
                                <div class="wa-inbox-composer-tabs" role="group" aria-label="Composer mode">
                                    <button type="button"
                                            class="wa-inbox-composer-tab wa-inbox-composer-tab--icon active"
                                            data-composer-tab="reply"
                                            title="Reply"
                                            aria-label="Reply">
                                        <i class="bi bi-reply-fill" aria-hidden="true"></i>
                                    </button>
                                    <button type="button"
                                            class="wa-inbox-composer-tab wa-inbox-composer-tab--icon"
                                            data-composer-tab="note"
                                            title="Internal Note"
                                            aria-label="Internal Note">
                                        <i class="bi bi-sticky" aria-hidden="true"></i>
                                    </button>
                                    @if(! empty($activeThread['is_archived_from_needs_reply']))
                                        <button type="button"
                                                class="wa-inbox-composer-tab wa-inbox-composer-tab--icon text-primary"
                                                id="emailInboxUnarchiveBtn"
                                                title="Unarchive — restore to Needs Reply"
                                                aria-label="Unarchive — restore to Needs Reply">
                                            <i class="bi bi-arrow-counterclockwise" aria-hidden="true"></i>
                                        </button>
                                    @else
                                        <button type="button"
                                                class="wa-inbox-composer-tab wa-inbox-composer-tab--icon"
                                                id="emailInboxArchiveBtn"
                                                title="Archive — dismiss from Needs Reply"
                                                aria-label="Archive — dismiss from Needs Reply">
                                            <i class="bi bi-archive" aria-hidden="true"></i>
                                        </button>
                                    @endif
                                </div>
                                <span class="small text-muted">From: {{ $replyMailbox }}</span>
                            </div>
                            <textarea id="emailInboxComposerBody" class="form-control email-inbox-composer-textarea" rows="4" placeholder="Write a reply… Type / for canned templates"></textarea>
                            @if(! empty($inboxSignatureEnabled) && filled($inboxSignaturePreview ?? null))
                                <p id="emailInboxSignaturePreview" class="email-inbox-signature-preview small text-muted mb-0">{{ $inboxSignaturePreview }}</p>
                            @endif
                            <div class="email-inbox-composer-row email-inbox-composer-row--actions">
                                <div class="d-flex flex-wrap gap-2 align-items-center">
                                    <label class="btn btn-sm btn-outline-secondary mb-0">
                                        Attach
                                        <input type="file" id="emailInboxAttachInput" class="d-none" multiple
                                               accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx,.xls,.xlsx,.txt,.csv,.zip">
                                    </label>
                                    <div id="emailInboxAttachChips" class="d-flex flex-wrap gap-1"></div>
                                    <p id="emailInboxAttachError" class="email-inbox-attach-error small text-danger mb-0" hidden></p>
                                    @include('inbox.partials.reply-translate-control')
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
                            <input type="hidden" id="emailInboxArchiveUrl" value="{{ route('email-inbox.threads.archive', ['threadId' => $activeThreadId]) }}">
                            <input type="hidden" id="emailInboxUnarchiveUrl" value="{{ route('email-inbox.threads.unarchive', ['threadId' => $activeThreadId]) }}">
                        </footer>
                    @endif
                @else
                    <div class="wa-inbox-empty-state p-5 text-muted">Select a thread to read and reply.</div>
                @endif
            </section>
