@php
    $ownerFirstName = static function (array $ownerOption): string {
        return (string) ($ownerOption['first_name'] ?? Str::before(trim((string) ($ownerOption['name'] ?? '')), ' '));
    };
    $zeptomailStatusBadgeClass = static function (?string $eventStatus): string {
        return match ($eventStatus) {
            \App\Models\ZeptomailOutboundEmail::STATUS_DELIVERED => 'email-inbox-delivery-badge--delivered',
            \App\Models\ZeptomailOutboundEmail::STATUS_OPENED => 'email-inbox-delivery-badge--opened',
            \App\Models\ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE,
            \App\Models\ZeptomailOutboundEmail::STATUS_HARD_BOUNCE => 'email-inbox-delivery-badge--bounced',
            default => 'email-inbox-delivery-badge--sent',
        };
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

                    <div class="wa-inbox-messages email-inbox-messages" id="emailInboxMessages">
                        @if(! empty($activeThread['is_zeptomail']))
                            @php
                                $zmStatus = $activeThread['zeptomail']['status'] ?? null;
                                $zmBadgeClass = $zeptomailStatusBadgeClass($zmStatus);
                            @endphp
                            <article class="email-inbox-stream-card email-inbox-stream-card--outbound email-inbox-zeptomail-detail w-100">
                                <p class="mb-2">
                                    <span class="email-inbox-delivery-badge {{ $zmBadgeClass }}">{{ $activeThread['zeptomail']['status_label'] ?? 'Sent' }}</span>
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
