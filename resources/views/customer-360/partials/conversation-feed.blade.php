@php
    $entries = is_array($conversationFeed['entries'] ?? null) ? $conversationFeed['entries'] : [];
    $previewLimit = (int) ($conversationFeed['preview_limit'] ?? 4);
    $timelineUrl = $timelineTabUrl ?? null;
    $lastWhatsapp = is_array($healthCard['last_whatsapp'] ?? null) ? $healthCard['last_whatsapp'] : [];
    $lastEmail = is_array($healthCard['last_email'] ?? null) ? $healthCard['last_email'] : [];
    $statusLabel = static function (array $communication): string {
        return match ($communication['status'] ?? 'not_sent') {
            'sent' => 'Sent',
            'failed' => 'Failed',
            default => 'Never sent',
        };
    };
    $channelActive = static function (array $communication): bool {
        return in_array($communication['status'] ?? 'not_sent', ['sent', 'failed'], true);
    };
    $whatsappActive = $channelActive($lastWhatsapp);
    $emailActive = $channelActive($lastEmail);
    $showEmpty = $entries === [] && ! $whatsappActive && ! $emailActive;
@endphp

<div class="c360-v2-feed" data-c360-v2-feed>
    @if($whatsappActive)
        <p class="c360-v2-feed-status mb-2" data-c360-feed-status="whatsapp">
            <span>WhatsApp</span>
            <span>{{ $statusLabel($lastWhatsapp) }}</span>
            @if(filled($lastWhatsapp['last_sent_label'] ?? null))
                <time>{{ $lastWhatsapp['last_sent_label'] }}</time>
            @endif
        </p>
    @endif
    @if($emailActive)
        <p class="c360-v2-feed-status mb-2" data-c360-feed-status="email">
            <span>Email</span>
            <span>{{ $statusLabel($lastEmail) }}</span>
            @if(filled($lastEmail['last_sent_label'] ?? null))
                <time>{{ $lastEmail['last_sent_label'] }}</time>
            @endif
        </p>
    @endif

    @forelse($entries as $index => $entry)
        @php
            $channel = (string) ($entry['channel'] ?? 'Message');
            $purpose = trim((string) ($entry['purpose'] ?? $entry['preview'] ?? ''));
            $summaryPurpose = \Illuminate\Support\Str::limit($purpose, 80);
            $attribution = $entry['attribution'] ?? null;
            $source = trim((string) ($entry['source'] ?? ''));
            if ($source === '' && filled($attribution)) {
                $source = $attribution === 'Customer' ? 'Customer' : 'by '.$attribution;
            }
            $time = trim((string) ($entry['time_short'] ?? $entry['timestamp_label'] ?? ''));
            $status = (string) ($entry['status'] ?? '');
            $icon = match ($channel) {
                'Email' => 'bi-envelope',
                'WhatsApp' => 'bi-whatsapp',
                'Note' => 'bi-sticky',
                default => 'bi-chat-dots',
            };
            $iconOnlyChannel = in_array($channel, ['Email', 'Note', 'WhatsApp'], true);
            $statusPill = match ($status) {
                'sent' => 'Sent',
                'delivered' => 'Delivered',
                'opened' => 'Opened',
                'failed' => 'Failed',
                'bounced' => 'Bounced',
                default => null,
            };
            $details = is_array($entry['details'] ?? null) ? $entry['details'] : [];
            $preview = (string) ($entry['preview'] ?? '');
            $inbound = $attribution === 'Customer';
            $longInbound = $inbound && mb_strlen($preview) > 180;
        @endphp
        <article class="c360-v2-feed-row"
                 data-c360-v2-feed-row
                 @if($index >= $previewLimit) data-c360-v2-feed-extra hidden @endif>
            <details class="c360-feed-comm" data-c360-feed-comm>
                <summary class="c360-feed-comm-summary">
                    <i class="bi {{ $icon }}"
                       @if($iconOnlyChannel)
                           role="img"
                           title="{{ $channel }}"
                           aria-label="{{ $channel }}"
                       @else
                           aria-hidden="true"
                       @endif></i>
                    <span class="c360-feed-comm-line">
                        @if(! $iconOnlyChannel)
                            {{ $channel }}
                        @endif
                        @if($summaryPurpose !== '')
                            @if(! $iconOnlyChannel) · @endif{{ $summaryPurpose }}
                        @endif
                        @if($source !== '')
                            @if(! $iconOnlyChannel || $summaryPurpose !== '') · @endif
                            @if($attribution !== null)
                                <span data-c360-v2-feed-attribution>{{ $source }}</span>
                            @else
                                {{ $source }}
                            @endif
                        @endif
                        @if($time !== '')
                            @if(! $iconOnlyChannel || $summaryPurpose !== '' || $source !== '') · @endif{{ $time }}
                        @endif
                    </span>
                    @if($statusPill !== null)
                        <span @class(['c360-feed-comm-pill', 'is-failed' => in_array($statusPill, ['Failed', 'Bounced'], true)])>{{ $statusPill }}</span>
                    @endif
                    <i class="bi bi-chevron-down c360-feed-comm-chevron" aria-hidden="true"></i>
                </summary>
                <div class="c360-feed-comm-details">
                    <div class="c360-stitch-row-main">
                        <p @class([
                            'mb-0 c360-feed-preview',
                            'c360-feed-preview--compact' => ! $inbound,
                            'c360-feed-preview--inbound' => $inbound,
                        ]) @if($longInbound) data-c360-feed-inbound @endif>{{ $preview }}</p>
                        @if($longInbound)
                            <button type="button" class="c360-feed-more" data-c360-feed-more aria-expanded="true">less</button>
                        @endif
                    </div>
                    @if($details !== [])
                        <dl class="c360-feed-comm-fields">
                            @foreach($details as $field)
                                @if(filled($field['label'] ?? null) && filled($field['value'] ?? null))
                                    <div>
                                        <dt>{{ $field['label'] }}</dt>
                                        <dd>{{ $field['value'] }}</dd>
                                    </div>
                                @endif
                            @endforeach
                        </dl>
                    @endif
                    @if(filled($entry['timestamp_label'] ?? null))
                        <time datetime="{{ $entry['occurred_at'] ?? '' }}">{{ $entry['timestamp_label'] }}</time>
                    @endif
                </div>
            </details>
        </article>
    @empty
        @if($showEmpty)
            <p class="text-muted small mb-0" data-c360-feed-empty>No conversations yet.</p>
        @endif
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
