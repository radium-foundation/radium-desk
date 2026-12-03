@php
    $entries = is_array($conversationFeed['entries'] ?? null) ? $conversationFeed['entries'] : [];
    $previewLimit = (int) ($conversationFeed['preview_limit'] ?? 4);
    $timelineUrl = $timelineTabUrl ?? null;
@endphp

@php
    $lastWhatsapp = is_array($healthCard['last_whatsapp'] ?? null) ? $healthCard['last_whatsapp'] : [];
    $lastEmail = is_array($healthCard['last_email'] ?? null) ? $healthCard['last_email'] : [];
    $statusLabel = static function (array $communication): string {
        return match ($communication['status'] ?? 'not_sent') {
            'sent' => 'Sent',
            'failed' => 'Failed',
            default => 'Never sent',
        };
    };
@endphp

<div class="c360-v2-feed" data-c360-v2-feed>
    <p class="c360-v2-feed-status mb-2">
        <span>WhatsApp</span>
        <span>{{ $statusLabel($lastWhatsapp) }}</span>
        @if(filled($lastWhatsapp['last_sent_label'] ?? null))
            <time>{{ $lastWhatsapp['last_sent_label'] }}</time>
        @endif
    </p>
    <p class="c360-v2-feed-status mb-2">
        <span>Email</span>
        <span>{{ $statusLabel($lastEmail) }}</span>
        @if(filled($lastEmail['last_sent_label'] ?? null))
            <time>{{ $lastEmail['last_sent_label'] }}</time>
        @endif
    </p>
    @forelse($entries as $index => $entry)
        <article class="c360-v2-feed-row"
                 data-c360-v2-feed-row
                 @if($index >= $previewLimit) data-c360-v2-feed-extra hidden @endif>
            <div class="c360-stitch-row-main">
                <span class="c360-stitch-row-title">
                    <span class="badge text-bg-light border">{{ $entry['channel'] ?? 'Message' }}</span>
                    @if(filled($entry['attribution'] ?? null))
                        <span data-c360-v2-feed-attribution>
                            {{ $entry['attribution'] === 'Customer' ? 'Customer' : 'by '.$entry['attribution'] }}
                        </span>
                    @endif
                </span>
                @php
                    $preview = (string) ($entry['preview'] ?? '');
                    $inbound = ($entry['attribution'] ?? null) === 'Customer';
                    $longInbound = $inbound && mb_strlen($preview) > 180;
                @endphp
                <p @class([
                    'mb-0 c360-feed-preview',
                    'c360-feed-preview--compact' => ! $inbound,
                    'c360-feed-preview--inbound' => $inbound,
                ]) @if($longInbound) data-c360-feed-inbound @endif>{{ $preview }}</p>
                @if($longInbound)
                    <button type="button" class="c360-feed-more" data-c360-feed-more aria-expanded="true">less</button>
                @endif
            </div>
            @if(filled($entry['timestamp_label'] ?? null))
                <time datetime="{{ $entry['occurred_at'] ?? '' }}">{{ $entry['timestamp_label'] }}</time>
            @endif
        </article>
    @empty
        <p class="text-muted small mb-0">No WhatsApp, email, or notes yet.</p>
    @endforelse

    @if(count($entries) > $previewLimit)
        <button type="button"
                class="btn btn-link btn-sm p-0"
                data-c360-v2-feed-toggle
                aria-expanded="false">
            View all →
        </button>
    @elseif($timelineUrl)
        <button type="button" class="btn btn-link btn-sm p-0" data-c360-v2-open-timeline>View all →</button>
    @endif
</div>
