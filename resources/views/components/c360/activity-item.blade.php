@props([
    'event',
    'nestedRaw' => false,
    'compactLine' => false,
    'overflowLine' => false,
])

@php
    use App\Enums\TimelineEventType;
    use App\Services\RemarkMentionFormatter;
    use App\Support\Timeline\TimelineActorPresenter;

    $isNestedRaw = (bool) $nestedRaw;
    $displayTitle = trim($event->title);
    $displayTitleLower = strtolower($displayTitle);
    if (str_contains($displayTitleLower, 'transaction id')) {
        $displayTitle = str_contains($displayTitleLower, 'update') || str_contains($displayTitleLower, 'correct')
            ? 'Service Reference updated'
            : 'Service Reference assigned';
    }
    $isInternalNote = $event->type === TimelineEventType::InternalNote;
    $isIncomingEmail = str_starts_with($event->dedupeKey, 'incoming_email:');
    $isOutgoingEmail = str_starts_with($event->dedupeKey, 'outgoing_email:');
    $incomingEmailId = $isIncomingEmail
        ? (int) substr($event->dedupeKey, strlen('incoming_email:'))
        : null;
    $mentionFormatter = app(RemarkMentionFormatter::class);
    $actorPresenter = TimelineActorPresenter::for($event->actor);
    $indicatorVariant = $event->indicatorVariant ?? 'muted';
    $hasCommunicationChannels = $event->communicationChannels !== [];
    $isWhatsAppConversationSummary = $event->type === TimelineEventType::WhatsApp
        && str_starts_with($event->dedupeKey ?? '', 'whatsapp:summary:');
    $hasExpandedMetadata = ($event->summaryFields !== [] && ! $isWhatsAppConversationSummary)
        || ($event->detail !== null && ! $isInternalNote);
    $isCommunicationRow = ! $isNestedRaw && (
        in_array($event->type, [
            TimelineEventType::Email,
            TimelineEventType::OutgoingEmail,
            TimelineEventType::WhatsApp,
            TimelineEventType::WhatsAppTemplateSent,
        ], true)
        || str_starts_with($event->dedupeKey, 'external-communication:')
        || str_starts_with($event->dedupeKey, 'incoming_email:')
        || str_starts_with($event->dedupeKey, 'outgoing_email:')
    );
    $communicationLine = '';
    $communicationPill = null;
    $useCompactLine = (bool) $compactLine && ! $isNestedRaw;
    if ($isCommunicationRow) {
        $channelLabel = $event->type->label();
        $title = trim($event->title);
        $communicationLine = str_starts_with($title, $channelLabel)
            ? $title
            : trim($channelLabel.' · '.$title, ' ·');
        $timeLabel = trim($event->relativeTimestamp());
        if ($timeLabel !== '') {
            $communicationLine .= ' · '.$timeLabel;
        }
        $communicationPill = match (strtoupper(trim((string) $event->statusLabel))) {
            'SENT' => 'Sent',
            'FAILED' => 'Failed',
            default => null,
        };
    }
    $lineLabel = $isCommunicationRow && $communicationLine !== '' ? $communicationLine : $displayTitle;
    $inlineDetail = trim((string) ($event->contextLine ?: $event->summary ?: ''));
    if ($inlineDetail === '' || $inlineDetail === $lineLabel || str_contains($lineLabel, $inlineDetail)) {
        $inlineDetail = '';
    }
@endphp

<article @class([
        'c360-activity-item',
        'c360-activity-item--' . $event->type->value,
        'c360-activity-item--indicator-' . $indicatorVariant,
        'c360-business-timeline-raw-event' => $isNestedRaw,
        'c360-timeline-line' => $useCompactLine,
        'c360-timeline-line--overflow' => $useCompactLine && (bool) $overflowLine,
    ])
         role="listitem"
         @if($isNestedRaw)
             data-timeline-raw-event
         @else
             data-timeline-event
             @if($event->storyKey) data-timeline-story-key="{{ $event->storyKey }}" @endif
             data-timeline-filter="{{ implode(',', $event->clientFilterTags()) }}"
         @endif>
    @if($useCompactLine)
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
    @endif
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
    @if(! $isNestedRaw)
        <div class="c360-activity-item-indicator" aria-hidden="true"></div>
    @endif

    <div class="c360-activity-item-body">
        <div class="c360-activity-item-header">
            <div class="c360-activity-item-title-row">
                <h5 class="c360-activity-item-title">{{ $displayTitle }}</h5>
                @if($event->statusLabel)
                    <span @class([
                        'timeline-status-chip',
                        'timeline-status-chip--' . ($event->statusVariant ?? 'pending'),
                    ])>{{ $event->statusLabel }}</span>
                @endif
            </div>
            <time class="c360-activity-item-time unified-timeline-time"
                  datetime="{{ $event->occurredAt->toIso8601String() }}"
                  title="{{ $event->exactTimestamp() }}">
                {{ $event->relativeTimestamp() }}
            </time>
        </div>

        @if(filled($event->contextLine))
            <p class="c360-activity-item-context">{{ $event->contextLine }}</p>
        @endif

        @if($isWhatsAppConversationSummary && $event->summaryFields !== [])
            <dl class="unified-timeline-summary-fields">
                @foreach($event->summaryFields as $field)
                    <div class="unified-timeline-summary-field">
                        <dt>{{ $field['label'] }}</dt>
                        <dd>{{ $field['value'] }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif

        @if($hasCommunicationChannels)
            <ul class="c360-activity-item-channels" aria-label="Delivery channels">
                @foreach($event->communicationChannels as $channel)
                    <li @class([
                        'c360-activity-item-channel',
                        'is-success' => $channel['success'] ?? false,
                        'is-failed' => ! ($channel['success'] ?? false),
                    ])>
                        <span class="c360-activity-item-channel-mark" aria-hidden="true">
                            {{ ($channel['success'] ?? false) ? '✓' : '✖' }}
                        </span>
                        <span>{{ $channel['label'] }}</span>
                    </li>
                @endforeach
            </ul>
        @endif

        @if($isInternalNote && filled($event->noteBody))
            <div class="c360-activity-item-description unified-timeline-detail unified-timeline-note-body">
                {!! $mentionFormatter->format($event->noteBody) !!}
            </div>
        @elseif(($isIncomingEmail || $isOutgoingEmail) && filled($event->summary))
            <p class="c360-activity-item-context">{{ $event->summary }}</p>
        @elseif(! $hasCommunicationChannels && filled($event->summary) && ! $hasExpandedMetadata)
            <p class="c360-activity-item-context">{{ $event->summary }}</p>
        @endif

        @if($actorPresenter->compactLabel() !== '')
            <div class="c360-activity-item-actor unified-timeline-actor">
                <span class="timeline-actor-name">
                    <i class="bi {{ $actorPresenter->iconClass() }} c360-activity-item-actor-icon" aria-hidden="true"></i>
                    {{ $actorPresenter->compactLabel() }}
                </span>
            </div>
        @endif

        @if($isInternalNote && $event->mentionedUserNames !== [])
            <div class="c360-activity-item-mentions unified-timeline-note-mentions small text-muted">
                Mentioned: {{ implode(', ', $event->mentionedUserNames) }}
            </div>
        @endif

        @if($hasExpandedMetadata)
            <details class="c360-activity-item-metadata">
                <summary>View details</summary>
                @if($event->summaryFields !== [])
                    <dl class="c360-activity-item-metadata-fields">
                        @foreach($event->summaryFields as $field)
                            <div>
                                <dt>{{ $field['label'] }}</dt>
                                <dd>{{ $field['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
                @if(filled($event->detail))
                    <div class="c360-activity-item-metadata-detail">{{ $event->detail }}</div>
                @endif
            </details>
        @endif

        @if($event->technicalFields !== [])
            <details class="c360-activity-item-metadata" data-timeline-technical-details>
                <summary>Technical Details</summary>
                <dl class="c360-activity-item-metadata-fields">
                    @foreach($event->technicalFields as $field)
                        <div>
                            <dt>{{ $field['label'] }}</dt>
                            <dd>{{ $field['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>
            </details>
        @endif

        @if(! $hasExpandedMetadata)
            @if($event->isDetailExpandable())
                <details class="c360-activity-item-metadata">
                    <summary>View details</summary>
                    <div class="c360-activity-item-metadata-detail">{{ $event->detail }}</div>
                </details>
            @elseif(filled($event->detail) && ! $isInternalNote)
                <p class="c360-activity-item-context">{{ $event->detail }}</p>
            @endif
        @endif

        @if($event->actionUrl && $event->actionLabel)
            <a href="{{ $event->actionUrl }}"
               target="_blank"
               rel="noopener noreferrer"
               class="unified-timeline-action-link">
                {{ $event->actionLabel }}
                <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
            </a>
        @endif

        @if($incomingEmailId)
            <button type="button"
                    class="unified-timeline-action-link"
                    data-c360-email-jump="{{ $incomingEmailId }}">
                View in conversation
                <i class="bi bi-chat-dots" aria-hidden="true"></i>
            </button>
            <button type="button"
                    class="unified-timeline-action-link c360-incoming-email-read-full"
                    data-incoming-email-read-full="{{ $incomingEmailId }}">
                Read Full Email
                <i class="bi bi-envelope-open" aria-hidden="true"></i>
            </button>
        @endif
    </div>
    @if($isCommunicationRow)
            </div>
        </details>
    @endif
    @if($useCompactLine)
            </div>
        </details>
    @endif
</article>
