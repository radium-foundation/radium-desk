@php
    $outbound = ($msg['direction'] ?? '') === 'outbound';
    $mime = strtolower((string) ($msg['media_mime'] ?? ''));
    $messageType = strtolower((string) ($msg['message_type'] ?? ''));
    $mediaUrl = $msg['media_url'] ?? null;
    $mediaStatus = $msg['media_status'] ?? 'none';
    $delivery = $msg['delivery_status'] ?? null;
    $createdAt = isset($msg['created_at']) ? \Illuminate\Support\Carbon::parse($msg['created_at']) : null;
    $isSticker = $messageType === 'sticker';
    $isImage = ! $isSticker && $mime !== '' && str_starts_with($mime, 'image/');
    $isVideo = str_starts_with($mime, 'video/');
    $isAudio = str_starts_with($mime, 'audio/');
    $sizeLabel = null;
    if (! empty($msg['media_size_bytes'])) {
        $bytes = (int) $msg['media_size_bytes'];
        if ($bytes >= 1048576) {
            $sizeLabel = number_format($bytes / 1048576, 1).' MB';
        } elseif ($bytes >= 1024) {
            $sizeLabel = number_format($bytes / 1024, 1).' KB';
        } else {
            $sizeLabel = $bytes.' B';
        }
    }
    $systemNotice = $msg['system_notice'] ?? $msg['unsupported_notice'] ?? null;
    $inboundTranslateEnabled = ! $outbound
        && filled($msg['body'] ?? null)
        && (bool) config('ai.translation.enabled', true);
    $showInboundHindiTranslate = false;
    if ($inboundTranslateEnabled) {
        $bodyForScript = (string) ($msg['body'] ?? '');
        $devanagariCount = preg_match_all('/[\x{0900}-\x{097F}]/u', $bodyForScript, $devanagariMatches)
            ? count($devanagariMatches[0])
            : 0;
        $letterCharacters = preg_match_all('/\p{L}/u', $bodyForScript, $letterMatches)
            ? $letterMatches[0]
            : [];
        $nonDevanagariLetterCount = 0;
        foreach ($letterCharacters as $letterCharacter) {
            if (! preg_match('/[\x{0900}-\x{097F}]/u', $letterCharacter)) {
                $nonDevanagariLetterCount++;
            }
        }
        $totalLetterCount = count($letterCharacters);
        $isPredominantlyHindi = $devanagariCount > 0
            && ($nonDevanagariLetterCount === 0
                || ($totalLetterCount > 0 && $devanagariCount > ($totalLetterCount / 2)));
        $showInboundHindiTranslate = ! $isPredominantlyHindi;
    }
@endphp

@if(filled($systemNotice))
    <div class="wa-inbox-system-pill" data-msg-id="{{ $msg['id'] }}">
        <span>{{ $systemNotice }}</span>
        @if($createdAt)
            <span class="wa-inbox-system-pill__time">{{ $formatInboxTime($createdAt) }}</span>
        @endif
    </div>
@elseif($msg['has_visible_content'] ?? true)
<div @class(['wa-inbox-bubble', 'wa-inbox-bubble--in' => ! $outbound, 'wa-inbox-bubble--out' => $outbound]) data-msg-id="{{ $msg['id'] }}" data-wa-message-id="{{ $msg['id'] ?? '' }}">
    @if($outbound)
        <div class="wa-inbox-bubble-sender">
            @if(! empty($msg['is_auto_reply']))
                <span class="wa-inbox-bubble-badge-auto">Auto-reply</span>
            @elseif(filled($msg['sender_name'] ?? null))
                {{ $msg['sender_name'] }}
            @endif
        </div>
    @endif
    @if(filled($msg['body'] ?? null))
        <div class="wa-inbox-bubble-body">{!! nl2br(e($msg['body'])) !!}</div>
        @if($showInboundHindiTranslate)
            <div class="wa-msg-translation d-none" data-wa-translation-box></div>
        @endif
        @if(! empty($msg['body_is_template']))
            <span class="wa-inbox-bubble-template-tag">Template</span>
        @endif
    @endif

    @if($mediaStatus === 'pending')
        <div class="wa-inbox-media-badge">Syncing media…</div>
    @elseif($mediaStatus === 'ignored')
        <div class="wa-inbox-media-badge">Media skipped (spam)</div>
    @elseif($mediaStatus === 'expired')
        <div class="wa-inbox-media-badge">Media expired</div>
    @elseif($mediaStatus === 'failed')
        <div class="wa-inbox-media-badge">Media sync failed</div>
    @elseif($mediaStatus === 'synced' && filled($mediaUrl))
        @if($isSticker || $isImage || $isVideo || $isAudio)
            @php
                $mediaKind = $isVideo ? 'video' : ($isAudio ? 'audio' : 'image');
                $mediaIcon = match (true) {
                    $isSticker => '🏷️',
                    $isImage => '📷',
                    $isVideo => '🎬',
                    default => '🎵',
                };
                $mediaTypeLabel = match (true) {
                    $isSticker => 'Sticker',
                    $isImage => 'Photo',
                    $isVideo => 'Video',
                    default => 'Audio',
                };
                $loadAria = 'Load '.$mediaTypeLabel;
                $mediaSummary = $mediaTypeLabel.($sizeLabel ? ' · '.$sizeLabel : '');
            @endphp
            <button type="button"
                    class="wa-inbox-media-placeholder wa-inbox-media-placeholder--load"
                    data-wa-load-media
                    data-media-url="{{ $mediaUrl }}"
                    data-media-kind="{{ $mediaKind }}"
                    title="{{ $loadAria }}"
                    aria-label="{{ $loadAria }}">
                <span class="wa-inbox-media-placeholder__summary">
                    <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">{{ $mediaIcon }}</span>
                    <span class="wa-inbox-media-placeholder__summary-text">{{ $mediaSummary }}</span>
                </span>
                <i class="bi bi-arrow-clockwise wa-inbox-media-placeholder__refresh" aria-hidden="true"></i>
            </button>
        @else
            @php
                $docOpenLabel = str_contains($mime, 'pdf') ? 'Open PDF' : 'Open File';
            @endphp
            <a href="{{ $mediaUrl }}" target="_blank" rel="noopener" class="wa-inbox-media-placeholder wa-inbox-media-placeholder--file">
                <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">📄</span>
                <span class="wa-inbox-media-placeholder__body">
                    <span class="wa-inbox-media-placeholder__label">Document</span>
                    <span class="wa-inbox-media-placeholder__meta">
                        {{ $msg['media_filename'] ?? 'Document' }}
                        @if($sizeLabel)
                            · {{ $sizeLabel }}
                        @endif
                    </span>
                    <span class="wa-inbox-media-placeholder__action">{{ $docOpenLabel }}</span>
                </span>
            </a>
        @endif
    @endif

    <div class="wa-inbox-bubble-meta">
        <span>{{ $formatInboxTime($createdAt) }}</span>
        @if($showInboundHindiTranslate)
            <button type="button"
                    class="wa-msg-translate-btn"
                    data-wa-translate-hindi
                    title="Translate to Hindi"
                    aria-label="Translate message to Hindi">
                @include('inbox.partials.translate-bidirectional-icon', ['size' => 14, 'class' => 'wa-msg-translate-btn__icon'])
            </button>
        @endif
        @if($outbound)
            @switch($delivery)
                @case('read')
                    <span class="wa-inbox-ticks wa-inbox-ticks--read" title="Read">✓✓</span>
                    @break
                @case('delivered')
                    <span class="wa-inbox-ticks" title="Delivered">✓✓</span>
                    @break
                @case('sent')
                    <span class="wa-inbox-ticks" title="Sent">✓</span>
                    @break
                @case('failed')
                    <span class="wa-inbox-ticks wa-inbox-ticks--failed" title="{{ $msg['error_message'] ?? 'Failed' }}">failed</span>
                    @break
            @endswitch
        @endif
    </div>
</div>
@endif