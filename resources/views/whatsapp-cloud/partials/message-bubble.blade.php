@php
    $outbound = ($msg['direction'] ?? '') === 'outbound';
    $mime = strtolower((string) ($msg['media_mime'] ?? ''));
    $mediaUrl = $msg['media_url'] ?? null;
    $mediaStatus = $msg['media_status'] ?? 'none';
    $delivery = $msg['delivery_status'] ?? null;
    $createdAt = isset($msg['created_at']) ? \Illuminate\Support\Carbon::parse($msg['created_at']) : null;
    $isImage = $mime !== '' && str_starts_with($mime, 'image/');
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
        @if($isImage)
            <a href="{{ $mediaUrl }}" target="_blank" rel="noopener">
                <img loading="lazy" src="{{ $mediaUrl }}" style="max-width:260px; max-height:260px; border-radius:8px;" alt="">
            </a>
        @elseif(str_starts_with($mime, 'audio/'))
            <audio controls preload="none" src="{{ $mediaUrl }}"></audio>
        @elseif(str_starts_with($mime, 'video/'))
            <video controls preload="none" style="max-width:280px" src="{{ $mediaUrl }}"></video>
        @else
            <div class="wa-inbox-doc-chip">
                <span>
                    {{ $msg['media_filename'] ?? 'Document' }}
                    @if(! empty($msg['media_size_bytes']))
                        · {{ number_format((int) $msg['media_size_bytes'] / 1024, 0) }} KB
                    @endif
                </span>
                <a href="{{ $mediaUrl }}" target="_blank" rel="noopener">View / Download</a>
            </div>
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