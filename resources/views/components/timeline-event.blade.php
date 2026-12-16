@props([
    'event',
    'compactLine' => false,
    'overflowLine' => false,
])

@php
    use App\Enums\TimelineEventType;
    use App\Services\RemarkMentionFormatter;

    $isInternalNote = $event->type === TimelineEventType::InternalNote;
    $isWhatsAppSummary = $event->type === TimelineEventType::WhatsApp && $event->summaryFields !== [];
    $isWhatsAppTemplateSent = $event->type === TimelineEventType::WhatsAppTemplateSent && $event->summaryFields !== [];
    $isIvrCall = $event->type === TimelineEventType::IvrCall;
    $isStructuredSummary = $isWhatsAppSummary || $isWhatsAppTemplateSent;
    $mentionFormatter = app(RemarkMentionFormatter::class);
    $isCommunicationRow = in_array($event->type, [
        TimelineEventType::Email,
        TimelineEventType::OutgoingEmail,
        TimelineEventType::WhatsApp,
        TimelineEventType::WhatsAppTemplateSent,
    ], true);
    $communicationLine = '';
    $communicationPill = null;
    if ($isCommunicationRow) {
        $channelLabel = $event->type->label();
        $title = trim($event->title);
        $communicationLine = str_starts_with($title, $channelLabel)
            ? $title
            : trim($channelLabel.' · '.$title, ' ·');
        $timeLabel = trim($isInternalNote ? '' : $event->relativeTimestamp());
        if ($timeLabel !== '') {
            $communicationLine .= ' · '.$timeLabel;
        }
        $communicationPill = match (strtoupper(trim((string) $event->statusLabel))) {
            'SENT' => 'Sent',
            'FAILED' => 'Failed',
            default => null,
        };
    }
    $useCompactLine = (bool) $compactLine;
    $lineLabel = $isCommunicationRow && $communicationLine !== '' ? $communicationLine : trim($event->title);
    $inlineDetail = trim((string) ($event->summary ?: $event->detail ?: ''));
    if ($inlineDetail === $lineLabel || ($inlineDetail !== '' && str_contains($lineLabel, $inlineDetail))) {
        $inlineDetail = '';
    }
@endphp

@if($useCompactLine)
<article @class([
        'unified-timeline-item c360-timeline-line',
        'c360-timeline-line--overflow' => (bool) $overflowLine,
    ])
         role="listitem"
         data-timeline-event
         data-timeline-filter="{{ implode(',', $event->clientFilterTags()) }}">
    <details class="c360-timeline-line__details">
        <summary class="c360-timeline-line__row">
            <div class="c360-timeline-line__main">
                <time class="c360-timeline-line__date"
                      datetime="{{ $event->occurredAt->toIso8601String() }}"
                      title="{{ $event->exactTimestamp() }}">{{ $event->occurredAt->timezone(\App\Support\AppDateFormatter::timezone())->format('d M') }}</time>
                <span class="c360-timeline-line__label fw-medium text-dark">{{ $lineLabel }}</span>
                @if($inlineDetail !== '')
                    <span class="c360-timeline-line__detail">— {{ $inlineDetail }}</span>
                @endif
            </div>
            <span class="c360-raw-control">Details</span>
        </summary>
        <div class="c360-timeline-line__payload">
                @if($event->statusLabel)
                    <span class="timeline-status-chip">{{ $event->statusLabel }}</span>
                @endif
                @if(filled($event->detail))
                    <div class="unified-timeline-detail">{{ $event->detail }}</div>
                @endif
                @if($event->summaryFields !== [])
                    <dl class="unified-timeline-summary-fields">
                        @foreach($event->summaryFields as $field)
                            <div class="unified-timeline-summary-field">
                                <dt>{{ $field['label'] }}</dt>
                                <dd>{{ $field['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
        </details>
</article>
@else
<article @class([
        'unified-timeline-item unified-timeline-item--card',
        'unified-timeline-item--whatsapp-summary' => $isWhatsAppSummary,
        'unified-timeline-item--whatsapp-template-sent' => $isWhatsAppTemplateSent,
    ])
         role="listitem"
         data-timeline-event
         data-timeline-filter="{{ implode(',', $event->clientFilterTags()) }}">
    @if($isCommunicationRow)
        <details class="c360-comm-collapse" data-c360-comm-collapse>
            <summary class="c360-comm-collapse-summary">
                <i class="bi {{ $event->iconClass() }}" aria-hidden="true"></i>
                <span class="c360-comm-collapse-line">{{ $communicationLine }}</span>
                @if($communicationPill)
                    <span @class(['c360-comm-collapse-pill', 'is-failed' => $communicationPill === 'Failed'])>{{ $communicationPill }}</span>
                @endif
                <i class="bi bi-chevron-down c360-comm-collapse-chevron" aria-hidden="true"></i>
            </summary>
            <div class="c360-comm-collapse-body">
    @endif
    <div class="unified-timeline-item-header">
        <div class="unified-timeline-icon unified-timeline-icon--{{ $event->type->value }}" aria-hidden="true">
            <i class="bi {{ $event->iconClass() }}"></i>
        </div>
        <div class="unified-timeline-item-badges">
            <span class="unified-timeline-type-badge">{{ $event->type->label() }}</span>
            @if($event->statusLabel)
                <span @class([
                    'timeline-status-chip',
                    'timeline-status-chip--' . ($event->statusVariant ?? 'pending'),
                ])>{{ $event->statusLabel }}</span>
            @endif
        </div>
        <time class="unified-timeline-time"
              datetime="{{ $event->occurredAt->toIso8601String() }}"
              title="{{ $event->exactTimestamp() }}">
            @if($isInternalNote)
                {{ display_app_timeline_datetime($event->occurredAt) }}
            @else
                {{ $event->relativeTimestamp() }}
            @endif
        </time>
    </div>

    <div class="unified-timeline-content">
        <div class="unified-timeline-title">{{ $event->title }}</div>

        @if($isInternalNote && filled($event->noteBody))
            <div class="unified-timeline-detail unified-timeline-note-body">{!! $mentionFormatter->format($event->noteBody) !!}</div>
        @endif

        @if($isStructuredSummary)
            <dl class="unified-timeline-summary-fields">
                @foreach($event->summaryFields as $field)
                    <div class="unified-timeline-summary-field">
                        <dt>{{ $field['label'] }}</dt>
                        <dd>{{ $field['value'] }}</dd>
                    </div>
                @endforeach
            </dl>

            @if($event->actionUrl && $event->actionLabel)
                <a href="{{ $event->actionUrl }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="unified-timeline-action-link">
                    {{ $event->actionLabel }}
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                </a>
            @endif
        @else
            @if($event->actor->isVisible())
                <div class="unified-timeline-actor">
                    @unless($isInternalNote)
                        <span @class([
                            'timeline-actor-badge',
                            'timeline-actor-badge--' . $event->actor->roleVariant(),
                        ])>{{ $event->actor->roleLabel() }}</span>
                    @endunless
                    <x-timeline-actor :actor="$event->actor" class="timeline-actor-name" />
                </div>
            @endif

            @if($isInternalNote && $event->mentionedUserNames !== [])
                <div class="unified-timeline-note-mentions small text-muted">
                    Mentioned: {{ implode(', ', $event->mentionedUserNames) }}
                </div>
            @endif

            @unless($isInternalNote)
                @if($event->isDetailExpandable())
                    <details class="unified-timeline-details">
                        <summary class="unified-timeline-details-summary">{{ $event->collapsedDetailPreview() }}</summary>
                        <div class="unified-timeline-details-body">{{ $event->detail }}</div>
                    </details>
                @elseif($event->detail !== null)
                    <div class="unified-timeline-detail">{{ $event->detail }}</div>
                @elseif($event->summary !== null)
                    <div class="unified-timeline-detail">{{ $event->summary }}</div>
                @endif
            @endunless

            @if($isIvrCall && $event->summaryFields !== [])
                <dl class="unified-timeline-summary-fields">
                    @foreach($event->summaryFields as $field)
                        <div class="unified-timeline-summary-field">
                            <dt>{{ $field['label'] }}</dt>
                            <dd>{{ $field['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>

                @if($event->actionUrl && $event->actionLabel)
                    <a href="{{ $event->actionUrl }}"
                       target="_blank"
                       rel="noopener noreferrer"
                       class="unified-timeline-action-link">
                        {{ $event->actionLabel }}
                        <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                    </a>
                @endif
            @endif
        @endif
    </div>
    @if($isCommunicationRow)
            </div>
        </details>
    @endif
</article>
@endif
