@props([
    'viewModel',
    'heading' => 'Timeline',
    'showHeading' => true,
    'compact' => false,
    'emptyMessage' => 'No activity recorded yet.',
    'loadMoreUrl' => null,
    'showLoadMore' => true,
    'showFilters' => false,
])

@php
    /** @var \App\Data\TimelineViewModel $viewModel */
    $filterEmptyMessages = [
        'all' => $emptyMessage,
        'messages_calls' => 'No messages or calls yet',
        'payments' => 'No payment events',
        'system' => 'No system events',
    ];
    $compactEventTotal = 0;
    if ($compact) {
        foreach ($viewModel->groups as $group) {
            $compactEventTotal += $group->events->count();
        }
    }
    $timelineExpandId = 'c360-timeline-renderer-expand-'.substr(md5($heading.'|'.$compactEventTotal), 0, 8);
@endphp

<div @class([
    'unified-timeline-wrap',
    'unified-timeline-wrap--compact' => $compact,
    'unified-timeline-wrap--filtered' => $showFilters,
    'c360-timeline-compact' => $compact,
]) data-unified-timeline>
    @if($showHeading && $compact)
        <details class="c360-timeline-collapse" open data-c360-timeline-collapse>
            <summary class="c360-timeline-collapse__summary unified-timeline-heading customer-360-section-title">
                <span>{{ $heading }}</span>
                <span class="c360-stitch-count" data-c360-timeline-event-count>{{ $viewModel->totalCount }} {{ $viewModel->totalCount === 1 ? 'event' : 'events' }}</span>
                <span class="c360-timeline-chevron" aria-hidden="true">▾</span>
            </summary>
            <div class="c360-timeline-collapse__body">
    @elseif($showHeading)
        <h3 @class([
            'unified-timeline-heading',
            'customer-360-section-title' => $compact,
            'order-workspace-section-title' => ! $compact,
        ])>{{ $heading }}</h3>
    @endif

    @if($showFilters)
        <div class="unified-timeline-filters" role="toolbar" aria-label="Timeline filters" data-timeline-filters>
            @foreach([
                'all' => 'All',
                'messages_calls' => 'Messages & Calls',
                'payments' => 'Payments',
                'system' => 'System',
            ] as $filterKey => $filterLabel)
                <button type="button"
                        @class([
                            'unified-timeline-filter-chip',
                            'is-active' => $filterKey === 'all',
                        ])
                        data-timeline-filter-chip="{{ $filterKey }}"
                        aria-pressed="{{ $filterKey === 'all' ? 'true' : 'false' }}">
                    {{ $filterLabel }}
                </button>
            @endforeach
        </div>
        <div class="unified-timeline-filter-empty d-none" role="status" data-timeline-filter-empty hidden></div>
        <template data-timeline-filter-empty-messages>@json($filterEmptyMessages)</template>
    @endif

    @if($viewModel->isEmpty())
        <div class="unified-timeline-empty" role="status" data-timeline-global-empty>
            <i class="bi bi-clock-history" aria-hidden="true"></i>
            <p class="mb-0">{{ $emptyMessage }}</p>
        </div>
    @else
        @php $compactLineIndex = 0; @endphp
        <div class="unified-timeline" role="list" data-timeline-list>
            @foreach($viewModel->groups as $group)
                <section class="unified-timeline-group" data-timeline-group="{{ $group->bucket->value }}">
                    <h4 class="unified-timeline-group-label">{{ $group->label() }}</h4>
                    <div class="unified-timeline-group-items" role="list">
                        @foreach($group->events as $event)
                            @php
                                $compactLineIndex++;
                                $overflowLine = $compact && $compactLineIndex > 5;
                            @endphp
                            <x-timeline-event :event="$event" :compactLine="$compact" :overflowLine="$overflowLine" />
                        @endforeach
                    </div>
                </section>
            @endforeach
        </div>
        @if($compact && $compactEventTotal > 5)
            <div class="c360-timeline-show-all">
                <input type="checkbox" id="{{ $timelineExpandId }}" class="c360-timeline-expand">
                <label for="{{ $timelineExpandId }}">
                    <span class="c360-timeline-show-all__more">Show all</span>
                    <span class="c360-timeline-show-all__less">Show less</span>
                </label>
            </div>
        @endif

        @if($showLoadMore && $viewModel->hasMore && $loadMoreUrl)
            <div class="unified-timeline-load-more-wrap" data-timeline-load-more-wrap>
                <button type="button"
                        class="btn btn-sm btn-outline-secondary unified-timeline-load-more"
                        data-timeline-load-more
                        data-timeline-load-more-url="{{ $loadMoreUrl }}"
                        data-timeline-offset="{{ $viewModel->loadedCount }}"
                        data-timeline-total="{{ $viewModel->totalCount }}">
                    Load older events
                </button>
            </div>
        @endif
    @endif
    @if($showHeading && $compact)
            </div>
        </details>
    @endif
</div>
