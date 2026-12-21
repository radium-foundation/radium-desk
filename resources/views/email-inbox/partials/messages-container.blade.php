@php
    $zeptomailStatusBadgeClass = static function (?string $eventStatus): string {
        return match ($eventStatus) {
            \App\Models\ZeptomailOutboundEmail::STATUS_DELIVERED => 'email-inbox-delivery-badge--delivered',
            \App\Models\ZeptomailOutboundEmail::STATUS_OPENED => 'email-inbox-delivery-badge--opened',
            \App\Models\ZeptomailOutboundEmail::STATUS_SOFT_BOUNCE,
            \App\Models\ZeptomailOutboundEmail::STATUS_HARD_BOUNCE => 'email-inbox-delivery-badge--bounced',
            default => 'email-inbox-delivery-badge--sent',
        };
    };
@endphp
@php
    $emailBodyPresenter = app(\App\Services\IncomingEmail\EmailInboxMessageHtmlService::class);
@endphp
<div class="wa-inbox-messages email-inbox-messages" id="emailInboxMessages">
    @if(! empty($activeThread['is_zeptomail']))
        @php
            $zmStatus = $activeThread['zeptomail']['status'] ?? null;
            $zmBadgeClass = $zeptomailStatusBadgeClass($zmStatus);
        @endphp
        <article class="email-inbox-stream-card email-inbox-stream-card--outbound email-inbox-zeptomail-detail w-100">
            <p class="mb-2 d-flex flex-wrap align-items-center gap-2">
                <span class="email-inbox-delivery-badge {{ $zmBadgeClass }}">{{ $activeThread['zeptomail']['status_label'] ?? 'Sent' }}</span>
                @if(! empty($activeThread['zeptomail']['id']))
                    <button type="button"
                            class="btn btn-sm btn-link px-1 py-0 text-muted email-inbox-zeptomail-body-btn"
                            data-email-zeptomail-body
                            data-body-url="{{ route('email-inbox.zeptomail.body', ['zeptomailOutboundEmail' => $activeThread['zeptomail']['id']]) }}"
                            title="Load full body"
                            aria-label="Load full body">
                        <i class="bi bi-file-text" aria-hidden="true"></i>
                    </button>
                @endif
            </p>
            <div class="email-inbox-zeptomail-body-host small mb-3" data-email-zeptomail-body-host hidden></div>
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
            <article class="email-inbox-stream-card email-inbox-stream-card--inbound" @if(! empty($message['html_url'])) data-email-html-url="{{ $message['html_url'] }}" @endif>
                <div class="d-flex justify-content-between align-items-start gap-2 mb-1">
                    <div class="small text-muted email-inbox-from-meta">
                        <span>From: {{ $message['from_name'] ?: $message['from_email'] }} · {{ $formatInboxTime($message['occurred_at']) }}</span>
                        @if(in_array(($message['recipient_role'] ?? ''), ['cc', 'bcc'], true) && filled($message['recipient_role_label'] ?? null))
                            <span class="email-inbox-role-badge email-inbox-role-badge--{{ $message['recipient_role'] }}" title="{{ $message['recipient_role_title'] ?? $message['recipient_role_label'] }}">{{ $message['recipient_role_label'] }}</span>
                        @endif
                    </div>
                    @if(! empty($message['has_full_html']) && ! empty($message['html_url']))
                        <button type="button"
                                class="btn btn-sm btn-link px-1 py-0 text-muted email-inbox-view-html-btn"
                                data-email-view-html
                                data-html-url="{{ $message['html_url'] }}"
                                title="Load full HTML email"
                                aria-label="Load full HTML email">
                            <i class="bi bi-file-earmark-richtext" aria-hidden="true"></i>
                        </button>
                    @endif
                </div>
                @include('email-inbox.partials.recipient-header', ['message' => $message])
                <div class="email-inbox-body email-inbox-body--text">
                    {!! $emailBodyPresenter->renderPlainTextBody((string) ($message['body_text'] ?? '')) !!}
                </div>
                @if(! empty($message['body_collapsed']) && ! empty($message['body_quoted_text']))
                    <button type="button" class="btn btn-sm btn-link px-0 email-inbox-quoted-toggle" data-email-quoted-toggle>
                        ··· Show quoted text
                    </button>
                    <div class="email-inbox-quoted text-muted small" data-email-quoted hidden>
                        {!! $emailBodyPresenter->renderPlainTextBody((string) $message['body_quoted_text']) !!}
                    </div>
                @endif
                <div class="email-inbox-html-sandbox" data-email-html-sandbox hidden></div>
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
                @php
                    $outboundPlain = (string) ($message['body_text'] ?? '');
                    if (trim($outboundPlain) === '' && ! empty($message['body_html'])) {
                        $outboundPlain = (string) ($emailBodyPresenter->htmlToPlainText((string) $message['body_html']) ?? '');
                    }
                    $outboundParts = $emailBodyPresenter->splitOutboundSignature($outboundPlain);
                @endphp
                <div class="email-inbox-body email-inbox-body--text">
                    @if(trim($outboundParts['body']) !== '')
                        {!! $emailBodyPresenter->renderPlainTextBody($outboundParts['body']) !!}
                    @elseif(! empty($message['body_html']) && empty($outboundParts['signature']))
                        {!! $emailBodyPresenter->presentHtmlFragment((string) $message['body_html']) !!}
                    @endif
                </div>
                @if(! empty($outboundParts['signature']))
                    <div class="email-inbox-outbound-signature">
                        {!! $emailBodyPresenter->renderPlainTextBody((string) $outboundParts['signature']) !!}
                    </div>
                @endif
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