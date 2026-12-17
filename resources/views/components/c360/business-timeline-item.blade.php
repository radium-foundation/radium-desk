@props([
    'item',
    'compactLine' => false,
    'overflowLine' => false,
])

@php
    /** @var \App\Data\Timeline\BusinessTimelineItem $item */
    use App\Support\AppDateFormatter;

    $iconClass = $item->iconClass ?? $item->type->icon();
    $isCommunication = $item->isCommunication();
    $communicationStatus = $isCommunication ? $item->communicationStatusLabel() : null;
    $compact = (bool) $compactLine;
    $inlineDetail = trim((string) $item->summary);
    if ($inlineDetail === '' && $item->displayFields !== []) {
        $inlineParts = [];
        foreach (array_slice($item->displayFields, 0, 2) as $field) {
            $value = trim((string) ($field['value'] ?? ''));
            if ($value !== '') {
                $inlineParts[] = $value;
            }
        }
        $inlineDetail = implode(' · ', $inlineParts);
    }
    $lineLabel = trim($item->title);
    if ($isCommunication) {
        $summaryLine = trim($item->communicationSummaryLine());
        if ($summaryLine !== '') {
            $lineLabel = $summaryLine;
        }
    }
    $compactIcon = null;
    if ($compact) {
        $compactPresentation = $item->compactPresentation();
        $lineLabel = $compactPresentation['label'];
        $compactIcon = $compactPresentation['icon'];
    }
    if ($inlineDetail !== '' && ($inlineDetail === $lineLabel || str_contains($lineLabel, $inlineDetail))) {
        $inlineDetail = '';
    }
    $showRaw = (! $item->unifiedPresentation && $item->rawEvents !== [])
        || $item->displayFields !== []
        || $item->technicalFields !== []
        || $item->actionBadges !== [];
@endphp

@if($compact)
<article @class([
        'c360-business-timeline-item c360-timeline-line',
        'c360-timeline-line--overflow' => (bool) $overflowLine,
    ])
         role="listitem"
         data-timeline-event
         data-timeline-milestone
         data-timeline-milestone-id="{{ $item->id }}"
         @if($item->unifiedPresentation) data-timeline-unified-email-reopen @endif
         data-timeline-filter="{{ implode(',', $item->filterTags) }}">
    @if($showRaw)
        <details class="c360-timeline-line__details c360-business-timeline-item-raw" data-timeline-raw-details>
            <summary class="c360-timeline-line__row">
                <div class="c360-timeline-line__main">
                    <time class="c360-timeline-line__date"
                          datetime="{{ $item->occurredAt->toIso8601String() }}"
                          title="{{ AppDateFormatter::timelineDatetime($item->occurredAt) }}">{{ $item->occurredAt->timezone(\App\Support\AppDateFormatter::timezone())->format('d M') }}</time>
                    @if($compactIcon)
                        <i class="bi {{ $compactIcon }} c360-timeline-line__icon" title="WhatsApp" aria-label="WhatsApp"></i>
                    @endif
                    <span class="c360-timeline-line__label fw-medium text-dark">{{ $lineLabel }}</span>
                    @if(trim($item->title) !== '' && ! str_contains($lineLabel, trim($item->title)))
                        <span class="visually-hidden">{{ $item->title }}</span>
                    @endif
                    @if($inlineDetail !== '')
                        <span class="c360-timeline-line__detail">— {{ $inlineDetail }}</span>
                    @endif
                </div>
                <span class="c360-raw-control">Details{{ $item->rawCount > 1 ? ' ('.$item->rawCount.')' : '' }}</span>
            </summary>
            <div class="c360-timeline-line__payload c360-business-timeline-item-raw-list" role="list">
                    @if(filled($item->expandedSummary()))
                        <p class="c360-business-timeline-item-summary">{{ $item->expandedSummary() }}</p>
                    @endif
                    @if($item->actionBadges !== [])
                        <ul class="c360-business-timeline-item-badges" aria-label="Actions taken">
                            @foreach($item->actionBadges as $badge)
                                <li class="c360-business-timeline-item-badge">✓ {{ $badge }}</li>
                            @endforeach
                        </ul>
                    @endif
                    @if($item->displayFields !== [])
                        <dl class="c360-business-timeline-item-fields unified-timeline-summary-fields">
                            @foreach($item->displayFields as $field)
                                <div class="c360-business-timeline-item-field">
                                    <dt>{{ $field['label'] }}</dt>
                                    <dd>{{ $field['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                    @if($item->technicalFields !== [])
                        <dl class="c360-business-timeline-item-fields c360-business-timeline-item-fields--technical">
                            @foreach($item->technicalFields as $field)
                                <div class="c360-business-timeline-item-field">
                                    <dt>{{ $field['label'] }}</dt>
                                    <dd>{{ $field['value'] }}</dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                    @foreach($item->rawEvents as $event)
                        <x-c360.activity-item :event="$event" :nestedRaw="true" />
                    @endforeach
            </div>
        </details>
    @else
        <div class="c360-timeline-line__row">
            <div class="c360-timeline-line__main">
                <time class="c360-timeline-line__date"
                      datetime="{{ $item->occurredAt->toIso8601String() }}"
                      title="{{ AppDateFormatter::timelineDatetime($item->occurredAt) }}">{{ $item->occurredAt->timezone(\App\Support\AppDateFormatter::timezone())->format('d M') }}</time>
                @if($compactIcon)
                    <i class="bi {{ $compactIcon }} c360-timeline-line__icon" title="WhatsApp" aria-label="WhatsApp"></i>
                @endif
                <span class="c360-timeline-line__label fw-medium text-dark">{{ $lineLabel }}</span>
                @if($inlineDetail !== '')
                    <span class="c360-timeline-line__detail">— {{ $inlineDetail }}</span>
                @endif
            </div>
        </div>
    @endif
</article>
@else
<article class="c360-business-timeline-item"
         role="listitem"
         data-timeline-event
         data-timeline-milestone
         data-timeline-milestone-id="{{ $item->id }}"
         @if($item->unifiedPresentation) data-timeline-unified-email-reopen @endif
         data-timeline-filter="{{ implode(',', $item->filterTags) }}">
    @if($isCommunication)
        <details class="c360-comm-collapse" data-c360-comm-collapse>
            <summary class="c360-comm-collapse-summary">
                <i class="bi {{ $iconClass }}" aria-hidden="true"></i>
                <span class="c360-comm-collapse-line">{{ $item->communicationSummaryLine() }} · {{ $item->timeLabel() }}</span>
                @if($communicationStatus)
                    <span @class(['c360-comm-collapse-pill', 'is-failed' => $communicationStatus === 'Failed'])>{{ $communicationStatus }}</span>
                @endif
                <i class="bi bi-chevron-down c360-comm-collapse-chevron" aria-hidden="true"></i>
            </summary>
            <div class="c360-comm-collapse-body">
    @endif
    <div class="c360-business-timeline-item-main">
        <div class="c360-business-timeline-item-icon" aria-hidden="true">
            <i class="bi {{ $iconClass }}"></i>
        </div>
        <div class="c360-business-timeline-item-body">
            <div class="c360-business-timeline-item-header">
                <div class="c360-business-timeline-item-title-row">
                    <h5 class="c360-business-timeline-item-title">{{ $item->title }}</h5>
                    @if($item->isCluster && $item->rawCount > 1)
                        <span class="c360-business-timeline-item-count" aria-label="{{ $item->rawCount }} events">
                            {{ $item->rawCount }}
                        </span>
                    @endif
                </div>
                <time class="c360-business-timeline-item-time"
                      datetime="{{ $item->occurredAt->toIso8601String() }}"
                      title="{{ AppDateFormatter::timelineDatetime($item->occurredAt) }}">
                    {{ $item->timeLabel() }}
                </time>
            </div>
            @if(filled($item->summary))
                <p class="c360-business-timeline-item-summary">{{ $item->summary }}</p>
            @endif

            @if($item->actionBadges !== [])
                <ul class="c360-business-timeline-item-badges" aria-label="Actions taken">
                    @foreach($item->actionBadges as $badge)
                        <li class="c360-business-timeline-item-badge">✓ {{ $badge }}</li>
                    @endforeach
                </ul>
            @endif

            @if($item->displayFields !== [])
                <dl class="c360-business-timeline-item-fields unified-timeline-summary-fields">
                    @foreach($item->displayFields as $field)
                        <div class="c360-business-timeline-item-field">
                            <dt>{{ $field['label'] }}</dt>
                            <dd>{{ $field['value'] }}</dd>
                        </div>
                    @endforeach
                </dl>
            @endif

            @php
                $primaryTimelineEvent = $item->rawEvents[0] ?? null;
            @endphp
            @if($item->unifiedPresentation
                && $primaryTimelineEvent !== null
                && filled($primaryTimelineEvent->actionUrl)
                && filled($primaryTimelineEvent->actionLabel))
                <a href="{{ $primaryTimelineEvent->actionUrl }}"
                   target="_blank"
                   rel="noopener noreferrer"
                   class="unified-timeline-action-link">
                    {{ $primaryTimelineEvent->actionLabel }}
                    <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i>
                </a>
            @endif

            @if($item->technicalFields !== [])
                <details class="c360-business-timeline-item-technical" data-timeline-technical-details>
                    <summary>Technical Details</summary>
                    <dl class="c360-business-timeline-item-fields c360-business-timeline-item-fields--technical">
                        @foreach($item->technicalFields as $field)
                            <div class="c360-business-timeline-item-field">
                                <dt>{{ $field['label'] }}</dt>
                                <dd>{{ $field['value'] }}</dd>
                            </div>
                        @endforeach
                    </dl>
                </details>
            @endif

            @if(! $item->unifiedPresentation && $item->rawEvents !== [])
                <details class="c360-business-timeline-item-raw" data-timeline-raw-details>
                    <summary class="c360-raw-control">Details{{ $item->rawCount > 1 ? ' ('.$item->rawCount.')' : '' }}</summary>
                    <div class="c360-business-timeline-item-raw-list" role="list">
                        @foreach($item->rawEvents as $event)
                            <x-c360.activity-item :event="$event" :nestedRaw="true" />
                        @endforeach
                    </div>
                </details>
            @endif
        </div>
    </div>
    @if($isCommunication)
            </div>
        </details>
    @endif
</article>
@endif
