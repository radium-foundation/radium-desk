@props([
    'viewModel',
    'heading' => 'Activity',
    'showHeading' => true,
    'emptyMessage' => 'No activity recorded yet.',
    'loadMoreUrl' => null,
    'showLoadMore' => true,
    'showFilters' => true,
    'businessTimeline' => false,
    'timelineQuery' => null,
    'compactLines' => false,
    'collapsible' => false,
])

@php
    $isBusiness = (bool) $businessTimeline;
    $activeQuery = filled($timelineQuery) ? (string) $timelineQuery : null;
    if ($activeQuery === null && $isBusiness && isset($viewModel->query)) {
        $activeQuery = $viewModel->query;
    }
    $searchEmptyDescription = filled($activeQuery)
        ? 'No timeline matches for “'.$activeQuery.'”.'
        : null;
    $filterEmptyMessages = [
        'all' => $emptyMessage,
        'messages_calls' => 'No messages or calls yet',
        'payments' => 'No payment events',
        'system' => 'No system events',
    ];
    $useCompactLines = (bool) $compactLines;
    $useCollapsible = (bool) $collapsible;
    $compactEventTotal = 0;
    if ($useCompactLines) {
        foreach ($viewModel->groups as $group) {
            $compactEventTotal += $isBusiness ? $group->items->count() : $group->events->count();
        }
    }
    $timelineExpandId = 'c360-timeline-expand-'.substr(md5($heading.'|'.$compactEventTotal.'|'.$viewModel->totalCount), 0, 8);
@endphp

<div {{ $attributes->merge(['class' => 'c360-activity-panel'.($isBusiness ? ' c360-activity-panel--business' : '').($useCompactLines ? ' c360-timeline-compact' : '')]) }}
     data-c360-activity-panel
     data-unified-timeline
     @if($isBusiness) data-business-timeline @endif
     @if($loadMoreUrl) data-timeline-base-url="{{ $loadMoreUrl }}" @endif>

    @if($useCollapsible)
        <details class="c360-timeline-collapse" open data-c360-timeline-collapse>
            <summary class="c360-timeline-collapse__summary c360-activity-panel-header">
                <span class="c360-activity-panel-heading">{{ $heading }}</span>
                <span class="c360-stitch-count" data-c360-timeline-event-count>{{ $viewModel->totalCount }} {{ $viewModel->totalCount === 1 ? 'event' : 'events' }}</span>
                <span class="c360-timeline-chevron" aria-hidden="true">▾</span>
            </summary>
            <div class="c360-timeline-collapse__body">
    @elseif($showHeading)
        <div class="c360-activity-panel-header">
            <h3 class="c360-activity-panel-heading">{{ $heading }}</h3>
            <p class="c360-activity-panel-subtitle mb-0">
                {{ $isBusiness ? 'Business milestones in chronological order. Expand any row for raw events.' : 'Complete operational history in one chronological feed.' }}
            </p>
        </div>
    @endif

    @if($showFilters)
        <div class="c360-activity-panel-filters unified-timeline-filters"
             role="toolbar"
             aria-label="Activity filters"
             data-timeline-filters>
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
            @if($isBusiness)
                <div class="c360-timeline-search-toggle">
                    <button type="button"
                            class="c360-timeline-search-button"
                            data-timeline-search-toggle
                            aria-label="Search timeline"
                            title="Search timeline"
                            aria-controls="c360-timeline-search"
                            aria-expanded="{{ filled($activeQuery) ? 'true' : 'false' }}">
                        <i class="bi bi-search" aria-hidden="true"></i>
                    </button>
                    <label class="visually-hidden" for="c360-timeline-search">Search timeline</label>
                    <input type="search"
                           id="c360-timeline-search"
                           class="form-control form-control-sm c360-timeline-search-input"
                           placeholder="Search timeline…"
                           value="{{ $activeQuery }}"
                           data-timeline-search
                           autocomplete="off"
                           @if(blank($activeQuery)) hidden @endif>
                </div>
            @endif
        </div>
        <div class="c360-empty-state c360-empty-state--compact unified-timeline-filter-empty d-none"
             role="status"
             data-timeline-filter-empty
             hidden>
            <div class="c360-empty-state-icon" aria-hidden="true">
                <i class="bi bi-funnel"></i>
            </div>
            <p class="c360-empty-state-title mb-0" data-c360-empty-message></p>
        </div>
        <template data-timeline-filter-empty-messages>@json($filterEmptyMessages)</template>
    @endif

    @if($viewModel->isEmpty())
        @if(filled($activeQuery))
            <x-c360.empty-state
                icon="bi-search"
                title="No timeline matches"
                :description="$searchEmptyDescription"
                class="c360-activity-panel-empty unified-timeline-empty"
                data-timeline-global-empty
            />
        @else
            <x-c360.empty-state
                icon="bi-clock-history"
                title="No activity yet"
                description="Customer interactions, system events, and support actions will appear here as they happen."
                action-label="View all filters"
                data-c360-empty-focus-timeline-filters
                class="c360-activity-panel-empty unified-timeline-empty"
                data-timeline-global-empty
            />
        @endif
    @else
        @php $compactLineIndex = 0; @endphp
        <div class="c360-activity-panel-feed unified-timeline" role="list" data-timeline-list>
            @foreach($viewModel->groups as $group)
                <section class="c360-activity-panel-group unified-timeline-group"
                         data-timeline-group="{{ $group->bucket->value }}">
                    <h4 class="c360-activity-panel-group-label unified-timeline-group-label">
                        {{ $group->label() }}
                    </h4>
                    <div class="c360-activity-panel-group-items unified-timeline-group-items" role="list">
                        @if($isBusiness)
                            @foreach($group->items as $item)
                                @php
                                    $compactLineIndex++;
                                    $overflowLine = $useCompactLines && $compactLineIndex > 5;
                                @endphp
                                <x-c360.business-timeline-item :item="$item" :compactLine="$useCompactLines" :overflowLine="$overflowLine" />
                            @endforeach
                        @else
                            @foreach($group->events as $event)
                                @php
                                    $compactLineIndex++;
                                    $overflowLine = $useCompactLines && $compactLineIndex > 5;
                                @endphp
                                <x-c360.activity-item :event="$event" :compactLine="$useCompactLines" :overflowLine="$overflowLine" />
                            @endforeach
                        @endif
                    </div>
                </section>
            @endforeach
        </div>
        @if($useCompactLines && $compactEventTotal > 5)
            <div class="c360-timeline-show-all">
                <input type="checkbox" id="{{ $timelineExpandId }}" class="c360-timeline-expand">
                <label for="{{ $timelineExpandId }}">
                    <span class="c360-timeline-show-all__more">Show all</span>
                    <span class="c360-timeline-show-all__less">Show less</span>
                </label>
            </div>
        @endif

        @if($showLoadMore && $viewModel->hasMore && $loadMoreUrl)
            <div class="c360-activity-panel-load-more unified-timeline-load-more-wrap"
                 data-timeline-load-more-wrap>
                <button type="button"
                        class="btn btn-sm btn-outline-secondary unified-timeline-load-more"
                        data-timeline-load-more
                        data-timeline-load-more-url="{{ $loadMoreUrl }}"
                        data-timeline-offset="{{ $viewModel->loadedCount }}"
                        data-timeline-total="{{ $viewModel->totalCount }}"
                        @if(filled($activeQuery)) data-timeline-query="{{ $activeQuery }}" @endif>
                    {{ $isBusiness ? 'Load older milestones' : 'Load older events' }}
                </button>
            </div>
        @endif
    @endif
    @if($useCollapsible)
            </div>
        </details>
    @endif
</div>
