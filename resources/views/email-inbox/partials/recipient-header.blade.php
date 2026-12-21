@php
    $toRecipients = is_array($message['to_recipients'] ?? null) ? $message['to_recipients'] : [];
    $ccRecipients = is_array($message['cc_recipients'] ?? null) ? $message['cc_recipients'] : [];
    $recipientRole = (string) ($message['recipient_role'] ?? 'unknown');
    $roleLabel = $message['recipient_role_label'] ?? null;
    $roleTitle = $message['recipient_role_title'] ?? null;
    $visibleLimit = 3;
@endphp
@if($toRecipients !== [] || $ccRecipients !== [] || filled($roleLabel))
    <div class="email-inbox-recipient-header small">
        @if($toRecipients !== [])
            <div class="email-inbox-recipient-line">
                <span class="email-inbox-recipient-label">To:</span>
                <span class="email-inbox-recipient-values">
                    @foreach(array_slice($toRecipients, 0, $visibleLimit) as $recipient)
                        <span class="email-inbox-recipient-chip" title="{{ $recipient['display'] ?? $recipient['email'] }}">{{ $recipient['display'] ?? $recipient['email'] }}</span>
                    @endforeach
                    @if(count($toRecipients) > $visibleLimit)
                        <details class="email-inbox-recipient-more">
                            <summary>+{{ count($toRecipients) - $visibleLimit }} more</summary>
                            @foreach(array_slice($toRecipients, $visibleLimit) as $recipient)
                                <span class="email-inbox-recipient-chip" title="{{ $recipient['display'] ?? $recipient['email'] }}">{{ $recipient['display'] ?? $recipient['email'] }}</span>
                            @endforeach
                        </details>
                    @endif
                </span>
            </div>
        @endif
        @if($ccRecipients !== [])
            <div class="email-inbox-recipient-line">
                <span class="email-inbox-recipient-label">CC:</span>
                <span class="email-inbox-recipient-values">
                    @foreach(array_slice($ccRecipients, 0, $visibleLimit) as $recipient)
                        <span class="email-inbox-recipient-chip" title="{{ $recipient['display'] ?? $recipient['email'] }}">{{ $recipient['display'] ?? $recipient['email'] }}</span>
                    @endforeach
                    @if(count($ccRecipients) > $visibleLimit)
                        <details class="email-inbox-recipient-more">
                            <summary>+{{ count($ccRecipients) - $visibleLimit }} more</summary>
                            @foreach(array_slice($ccRecipients, $visibleLimit) as $recipient)
                                <span class="email-inbox-recipient-chip" title="{{ $recipient['display'] ?? $recipient['email'] }}">{{ $recipient['display'] ?? $recipient['email'] }}</span>
                            @endforeach
                        </details>
                    @endif
                </span>
            </div>
        @endif
        @if(filled($roleLabel) && in_array($recipientRole, ['to', 'cc', 'bcc'], true))
            <span class="email-inbox-role-badge email-inbox-role-badge--{{ $recipientRole }}" title="{{ $roleTitle }}">{{ $roleLabel }}</span>
        @endif
    </div>
@endif
