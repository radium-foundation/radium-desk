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
@endphp

<div @class(['wa-inbox-bubble', 'wa-inbox-bubble--in' => ! $outbound, 'wa-inbox-bubble--out' => $outbound]) data-msg-id="{{ $msg['id'] }}">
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
        @if($isSticker)
            <div class="wa-inbox-media-placeholder">
                <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">🏷️</span>
                <span class="wa-inbox-media-placeholder__body">
                    <span class="wa-inbox-media-placeholder__label">Sticker</span>
                    @if($sizeLabel)
                        <span class="wa-inbox-media-placeholder__meta">{{ $sizeLabel }}</span>
                    @endif
                    <button type="button" class="wa-inbox-media-placeholder__load" data-wa-load-media data-media-url="{{ $mediaUrl }}" data-media-kind="image">Load Sticker</button>
                </span>
            </div>
        @elseif($isImage)
            <div class="wa-inbox-media-placeholder">
                <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">📷</span>
                <span class="wa-inbox-media-placeholder__body">
                    <span class="wa-inbox-media-placeholder__label">Photo</span>
                    @if($sizeLabel)
                        <span class="wa-inbox-media-placeholder__meta">{{ $sizeLabel }}</span>
                    @endif
                    <button type="button" class="wa-inbox-media-placeholder__load" data-wa-load-media data-media-url="{{ $mediaUrl }}" data-media-kind="image">Load Photo</button>
                </span>
            </div>
        @elseif($isVideo)
            <div class="wa-inbox-media-placeholder">
                <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">🎬</span>
                <span class="wa-inbox-media-placeholder__body">
                    <span class="wa-inbox-media-placeholder__label">Video</span>
                    @if($sizeLabel)
                        <span class="wa-inbox-media-placeholder__meta">{{ $sizeLabel }}</span>
                    @endif
                    <button type="button" class="wa-inbox-media-placeholder__load" data-wa-load-media data-media-url="{{ $mediaUrl }}" data-media-kind="video">Load Video</button>
                </span>
            </div>
        @elseif($isAudio)
            <div class="wa-inbox-media-placeholder">
                <span class="wa-inbox-media-placeholder__icon" aria-hidden="true">🎵</span>
                <span class="wa-inbox-media-placeholder__body">
                    <span class="wa-inbox-media-placeholder__label">Audio</span>
                    @if($sizeLabel)
                        <span class="wa-inbox-media-placeholder__meta">{{ $sizeLabel }}</span>
                    @endif
                    <button type="button" class="wa-inbox-media-placeholder__load" data-wa-load-media data-media-url="{{ $mediaUrl }}" data-media-kind="audio">Load Audio</button>
                </span>
            </div>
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