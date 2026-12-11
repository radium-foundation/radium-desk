@php
    $ownerFirstName = static function (array $ownerOption): string {
        return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
    };
    $replyUrl = $activeThread && ! empty($activeThread['reply_incoming_message_id'])
        ? route('email-inbox.messages.reply', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']])
        : '';
    $templatePreviewUrl = $activeThread && ! empty($activeThread['reply_incoming_message_id'])
        ? route('dashboard.incoming-email-messages.reply-preview', ['incomingEmailMessage' => $activeThread['reply_incoming_message_id']])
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

                    @include('email-inbox.partials.messages-container', [
                        'activeThread' => $activeThread,
                        'formatInboxTime' => $formatInboxTime,
                    ])

                    @if(in_array($activeThread['bucket'], ['customers', 'others'], true))
                        <footer class="wa-inbox-composer email-inbox-composer border-top" id="emailInboxComposer">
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
                                    <button type="button"
                                            class="wa-inbox-composer-tab wa-inbox-composer-tab--icon"
                                            id="emailInboxArchiveBtn"
                                            title="Archive — dismiss from Needs Reply"
                                            aria-label="Archive — dismiss from Needs Reply">
                                        <i class="bi bi-archive" aria-hidden="true"></i>
                                    </button>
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
                        </footer>
                    @endif
                @else
                    <div class="wa-inbox-empty-state p-5 text-muted">Select a thread to read and reply.</div>
                @endif
            </section>
