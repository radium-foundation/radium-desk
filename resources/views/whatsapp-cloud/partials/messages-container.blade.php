<div class="wa-inbox-messages" id="waInboxMessages" @if(! empty($activeWaId)) data-messages-url="{{ route('whatsapp-cloud.threads.messages', $activeWaId) }}" @endif>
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
            ];
        }
        usort($waTimelineItems, static fn (array $a, array $b): int => strcmp($a['at'], $b['at']));
    @endphp
    @foreach($waTimelineItems as $timelineItem)
        @if(($timelineItem['kind'] ?? '') === 'marker')
            <div class="wa-inbox-cross-channel-pill">{{ $timelineItem['label'] }}</div>
        @else
            @include('whatsapp-cloud.partials.message-bubble', ['msg' => $timelineItem['msg'], 'formatInboxTime' => $formatInboxTime])
        @endif
    @endforeach
</div>