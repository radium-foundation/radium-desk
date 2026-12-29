<div class="wa-inbox-messages"
     id="waInboxMessages"
     data-translate-reply-url="{{ route('inbox.translate-reply') }}"
     @if(! empty($activeWaId)) data-messages-url="{{ route('whatsapp-cloud.threads.messages', $activeWaId) }}" @endif>
    @php
        $waTimelineItems = [];
        foreach ($activeMessages as $msg) {
            if (($msg['has_visible_content'] ?? true) === false) {
                continue;
            }
            $waTimelineItems[] = [
                'kind' => 'message',
                'at' => (string) ($msg['created_at'] ?? ''),
                'msg' => $msg,
            ];
        }
        foreach ($crossChannelMarkers as $marker) {
            if (! is_array($marker)) {
                continue;
            }
            $waTimelineItems[] = [
                'kind' => 'marker',
                'at' => (string) ($marker['occurred_at'] ?? ''),
                'label' => (string) ($marker['label'] ?? ''),
                'label_html' => isset($marker['label_html']) ? (string) $marker['label_html'] : null,
                'aria_label' => isset($marker['aria_label']) ? (string) $marker['aria_label'] : null,
            ];
        }
        $internalNoteMarkers = $internalNoteMarkers ?? [];
        foreach ($internalNoteMarkers as $note) {
            if (! is_array($note)) {
                continue;
            }
            $waTimelineItems[] = [
                'kind' => 'internal_note',
                'at' => (string) ($note['occurred_at'] ?? ''),
                'body' => (string) ($note['body'] ?? ''),
                'author_name' => (string) ($note['author_name'] ?? 'Agent'),
            ];
        }
        $crossPhoneTemplateNotes = $crossPhoneTemplateNotes ?? [];
        foreach ($crossPhoneTemplateNotes as $note) {
            if (! is_array($note)) {
                continue;
            }
            $waTimelineItems[] = [
                'kind' => 'cross_phone_note',
                'at' => (string) ($note['occurred_at'] ?? ''),
                'label' => (string) ($note['label'] ?? ''),
                'switch_url' => isset($note['switch_url']) ? (string) $note['switch_url'] : null,
                'switch_label' => isset($note['switch_label']) ? (string) $note['switch_label'] : null,
            ];
        }
        usort($waTimelineItems, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
    @endphp
    @foreach($waTimelineItems as $timelineItem)
        @if(($timelineItem['kind'] ?? '') === 'marker')
            <div class="wa-inbox-cross-channel-pill"
                 role="note"
                 @if(! empty($timelineItem['aria_label'])) aria-label="{{ $timelineItem['aria_label'] }}" @endif>
                @if(! empty($timelineItem['label_html']))
                    {!! $timelineItem['label_html'] !!}
                @else
                    {{ $timelineItem['label'] }}
                @endif
            </div>
        @elseif(($timelineItem['kind'] ?? '') === 'internal_note')
            <div class="wa-inbox-internal-note-pill" role="note">
                <span class="wa-inbox-internal-note-pill__meta">Internal note · {{ $timelineItem['author_name'] }} · {{ $formatInboxTime(isset($timelineItem['at']) ? \Illuminate\Support\Carbon::parse($timelineItem['at']) : null) }}</span>
                <span>{{ $timelineItem['body'] }}</span>
            </div>
        @elseif(($timelineItem['kind'] ?? '') === 'cross_phone_note')
            <div class="wa-inbox-cross-phone-note" role="note">
                <span>{{ $timelineItem['label'] }}</span>
                @if(! empty($timelineItem['switch_url']))
                    <a href="{{ $timelineItem['switch_url'] }}">{{ $timelineItem['switch_label'] ?: 'Open Primary' }}</a>
                @endif
            </div>
        @else
            @include('whatsapp-cloud.partials.message-bubble', ['msg' => $timelineItem['msg'], 'formatInboxTime' => $formatInboxTime])
        @endif
    @endforeach
</div>