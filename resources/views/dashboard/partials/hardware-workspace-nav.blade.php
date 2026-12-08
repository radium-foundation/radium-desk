@php
    use App\Enums\HardwareWorkspaceFilter;
    use App\Enums\HardwareWorkspaceScope;

    $scopeCounts = $hardwareWorkspace['scope_counts'] ?? [];
    $filterCounts = $hardwareWorkspace['filter_counts'] ?? [];
    $countsPending = (bool) ($hardwareWorkspace['counts_pending'] ?? false);
    $countLabel = static function (int|string|null $value) use ($countsPending): string {
        if ($value !== null && $value !== '') {
            return '('.(int) $value.')';
        }

        return $countsPending ? '…' : '(0)';
    };
    $countAttrs = static function (string $key, int|string|null $value) use ($countsPending): string {
        $pending = ($countsPending && ($value === null || $value === ''))
            ? ' data-hardware-count-pending="1"'
            : '';

        return ' data-hardware-count-key="'.$key.'"'.$pending;
    };
    $activeScope = $hardwareWorkspace['scope'] ?? HardwareWorkspaceScope::Active->value;
    $activeFilter = $hardwareWorkspace['filter'] ?? HardwareWorkspaceFilter::NeedsAction->value;
    $search = $hardwareWorkspace['search'] ?? '';
    $activeFilterEnum = HardwareWorkspaceFilter::tryFrom($activeFilter) ?? HardwareWorkspaceFilter::NeedsAction;
    $readyForPickupTopOpen = $activeScope === HardwareWorkspaceScope::Active->value
        && $activeFilterEnum->isReadyForPickupWorkspace();
    $needsActionOpen = $activeScope === HardwareWorkspaceScope::Active->value && $activeFilterEnum->isNeedsAction();
    $shippingTopOpen = $activeScope === HardwareWorkspaceScope::Active->value && $activeFilterEnum->isShippingTopTab();
    $completedOpen = $activeScope === HardwareWorkspaceScope::Shipped->value
        || in_array($activeFilterEnum, [HardwareWorkspaceFilter::Completed, HardwareWorkspaceFilter::Delivered], true);
    $reviewOpen = $activeFilterEnum === HardwareWorkspaceFilter::Review;
    $lifecycleOpen = $readyForPickupTopOpen || $shippingTopOpen || $completedOpen;
    $lifecycleLabel = $readyForPickupTopOpen ? 'Pickup' : ($completedOpen ? 'Completed' : 'Shipping');
    $lifecycleCountKey = $readyForPickupTopOpen ? 'ready_for_pickup' : ($completedOpen ? 'completed' : 'shipping');
    $lifecycleCountValue = $readyForPickupTopOpen
        ? ($filterCounts['ready_for_pickup'] ?? null)
        : ($completedOpen
            ? ($filterCounts['completed'] ?? $scopeCounts['shipped'] ?? null)
            : ($filterCounts['shipping'] ?? null));
    $lifecycleTone = $completedOpen ? 'primary' : 'warning';
    $canOperateHardware = (bool) ($hardwareWorkspace['canOperateHardware'] ?? false);
    $canDownloadDocuments = (bool) ($hardwareWorkspace['canDownloadDocuments'] ?? false);
    $canPreshipCancel = (bool) ($hardwareWorkspace['canPreshipCancel'] ?? false);

    $selectedPerPage = \App\Services\HardwareFulfilment\HardwareDashboardPageSizer::resolvePerPage($hardwareWorkspace['per_page'] ?? null);
    $hardwareUrl = static function (array $params = []) use ($search, $selectedPerPage): string {
        return route('dashboard', array_filter([
            'workspace' => 'hardware',
            'hw_scope' => $params['hw_scope'] ?? HardwareWorkspaceScope::Active->value,
            'hw_filter' => $params['hw_filter'] ?? null,
            'hw_per_page' => $selectedPerPage,
            'q' => $search !== '' ? $search : null,
        ], static fn ($value) => $value !== null && $value !== ''));
    };
@endphp

<div class="dashboard-hardware-nav">
    @if($canOperateHardware)
        @include('dashboard.partials.hardware-workspace-actions', [
            'canDownloadDocuments' => $canDownloadDocuments,
            'canPreshipCancel' => $canPreshipCancel,
        ])
    @endif
    <div class="dropdown dashboard-hardware-per-page" data-hardware-per-page-control>
        <button type="button"
                class="dashboard-hardware-per-page__toggle"
                data-hardware-per-page-toggle
                data-bs-toggle="dropdown"
                data-bs-auto-close="true"
                aria-expanded="false"
                aria-haspopup="menu"
                aria-label="Rows per page">
            <span data-hardware-per-page-label>{{ $selectedPerPage }}</span>
            <span class="dashboard-hardware-actions__caret" aria-hidden="true">▾</span>
        </button>
        <ul class="dropdown-menu dashboard-hardware-per-page__menu" data-hardware-per-page-menu>
            @foreach([25, 50, 100] as $option)
                <li>
                    <button type="button"
                            class="dropdown-item dashboard-hardware-per-page__option @if($option === $selectedPerPage) is-active @endif"
                            data-hardware-per-page-option="{{ $option }}"
                            @if($option === $selectedPerPage) aria-current="true" @endif>
                        <span>{{ $option }} / page</span>
                        @if($option === $selectedPerPage)
                            <span class="dashboard-hardware-per-page__check" data-hardware-per-page-check aria-hidden="true">✓</span>
                        @endif
                    </button>
                </li>
            @endforeach
        </ul>
    </div>

    @include('dashboard.partials.hardware-shiprocket-balance', ['hardwareWorkspace' => $hardwareWorkspace])

    <div class="dashboard-case-filters dashboard-operation-queues dashboard-hardware-nav__groups"
         role="tablist"
         aria-label="Hardware workspace">
        <a href="{{ $hardwareUrl(['hw_filter' => HardwareWorkspaceFilter::NeedsAction->value]) }}"
           @class(['dashboard-case-filter-chip', 'dashboard-case-filter-chip--danger', 'is-active' => $needsActionOpen])
           role="tab"
           @if($needsActionOpen) aria-selected="true" aria-current="page" @else aria-selected="false" @endif>
            <span class="dashboard-case-filter-chip__label">Needs Action</span>
            <span class="dashboard-case-filter-chip__count" data-hardware-filter-count="needs_action"{!! $countAttrs('needs_action', $filterCounts['needs_action'] ?? null) !!}>{{ $countLabel($filterCounts['needs_action'] ?? null) }}</span>
        </a>
        <div class="dropdown dashboard-hardware-lifecycle" data-hardware-lifecycle>
            <button type="button"
                    @class([
                        'dashboard-case-filter-chip',
                        'dashboard-hardware-lifecycle__toggle',
                        'dashboard-case-filter-chip--'.$lifecycleTone,
                        'is-active' => $lifecycleOpen,
                    ])
                    data-hardware-lifecycle-toggle
                    data-bs-toggle="dropdown"
                    data-bs-auto-close="true"
                    aria-expanded="false"
                    aria-haspopup="menu"
                    aria-selected="{{ $lifecycleOpen ? 'true' : 'false' }}">
                <span class="dashboard-case-filter-chip__label" data-hardware-lifecycle-label>{{ $lifecycleLabel }}</span>
                <span class="dashboard-hardware-actions__caret" aria-hidden="true">▾</span>
                <span class="dashboard-case-filter-chip__count"
                      data-hardware-lifecycle-count
                      data-hardware-filter-count="{{ $lifecycleCountKey }}"{!! $countAttrs($lifecycleCountKey, $lifecycleCountValue) !!}>{{ $countLabel($lifecycleCountValue) }}</span>
            </button>
            <ul class="dropdown-menu dashboard-hardware-lifecycle__menu" data-hardware-lifecycle-menu role="menu">
                <li>
                    <a href="{{ $hardwareUrl(['hw_filter' => HardwareWorkspaceFilter::ReadyForPickup->value]) }}"
                       @class(['dropdown-item', 'dashboard-hardware-lifecycle__option', 'is-active' => $readyForPickupTopOpen])
                       data-hardware-lifecycle-option="ready_for_pickup"
                       role="menuitem"
                       title="Ready for Pickup"
                       @if($readyForPickupTopOpen) aria-current="page" @endif>
                        <span>Pickup</span>
                        <span class="dashboard-hardware-lifecycle__count" data-hardware-filter-count="ready_for_pickup"{!! $countAttrs('ready_for_pickup', $filterCounts['ready_for_pickup'] ?? null) !!}>{{ $countLabel($filterCounts['ready_for_pickup'] ?? null) }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ $hardwareUrl(['hw_filter' => HardwareWorkspaceFilter::Shipping->value]) }}"
                       @class(['dropdown-item', 'dashboard-hardware-lifecycle__option', 'is-active' => $shippingTopOpen])
                       data-hardware-lifecycle-option="shipping"
                       role="menuitem"
                       @if($shippingTopOpen) aria-current="page" @endif>
                        <span>Shipping</span>
                        <span class="dashboard-hardware-lifecycle__count" data-hardware-filter-count="shipping"{!! $countAttrs('shipping', $filterCounts['shipping'] ?? null) !!}>{{ $countLabel($filterCounts['shipping'] ?? null) }}</span>
                    </a>
                </li>
                <li>
                    <a href="{{ $hardwareUrl(['hw_scope' => HardwareWorkspaceScope::Shipped->value, 'hw_filter' => HardwareWorkspaceFilter::Completed->value]) }}"
                       @class(['dropdown-item', 'dashboard-hardware-lifecycle__option', 'is-active' => $completedOpen])
                       data-hardware-lifecycle-option="completed"
                       role="menuitem"
                       @if($completedOpen) aria-current="page" @endif>
                        <span>Completed</span>
                        <span class="dashboard-hardware-lifecycle__count" data-hardware-filter-count="completed"{!! $countAttrs('completed', $filterCounts['completed'] ?? $scopeCounts['shipped'] ?? null) !!}>{{ $countLabel($filterCounts['completed'] ?? $scopeCounts['shipped'] ?? null) }}</span>
                    </a>
                </li>
            </ul>
        </div>
        <a href="{{ $hardwareUrl(['hw_filter' => HardwareWorkspaceFilter::Review->value]) }}"
           @class(['dashboard-case-filter-chip', 'dashboard-case-filter-chip--primary', 'is-active' => $reviewOpen])
           role="tab"
           title="Paid hardware orders since 7 Dec 2026"
           @if($reviewOpen) aria-selected="true" aria-current="page" @else aria-selected="false" @endif>
            <span class="dashboard-case-filter-chip__label">Review</span>
            <span class="dashboard-case-filter-chip__count" data-hardware-filter-count="review"{!! $countAttrs('review', $filterCounts['review'] ?? null) !!}>{{ $countLabel($filterCounts['review'] ?? null) }}</span>
        </a>
        <a href="{{ $hardwareUrl(['hw_filter' => HardwareWorkspaceFilter::All->value]) }}"
           @class(['dashboard-case-filter-chip', 'dashboard-case-filter-chip--secondary', 'dashboard-case-filter-chip--subtle', 'is-active' => $activeFilter === HardwareWorkspaceFilter::All->value && $activeScope === HardwareWorkspaceScope::Active->value])>
            <span class="dashboard-case-filter-chip__label">All</span>
            <span class="dashboard-case-filter-chip__count" data-hardware-scope-count="active"{!! $countAttrs('active', $scopeCounts['active'] ?? null) !!}>{{ $countLabel($scopeCounts['active'] ?? null) }}</span>
        </a>
    </div>

    @php
        // P-302 contract: Needs Action and shipping lifecycle filters remain routable via hw_filter.
        $hardwareWorkspace['needs_action_filters'] ?? HardwareWorkspaceFilter::needsActionFilters();
        $hardwareWorkspace['shipping_filters'] ?? HardwareWorkspaceFilter::shippingFilters();
    @endphp

    @if($completedOpen)
        <div class="dashboard-case-filters dashboard-operation-queues dashboard-hardware-nav__filters"
             role="tablist"
             aria-label="Completed queues">
            <a href="{{ $hardwareUrl(['hw_scope' => HardwareWorkspaceScope::Shipped->value, 'hw_filter' => HardwareWorkspaceFilter::Delivered->value]) }}"
               @class([
                   'dashboard-case-filter-chip',
                   'dashboard-case-filter-chip--primary',
                   'dashboard-case-filter-chip--subtle',
                   'is-active' => $activeFilterEnum === HardwareWorkspaceFilter::Delivered || $activeFilterEnum === HardwareWorkspaceFilter::Completed,
               ])>
                <span class="dashboard-case-filter-chip__label">Delivered</span>
                <span class="dashboard-case-filter-chip__count"
                      data-hardware-filter-count="delivered">{{ $countLabel($filterCounts['delivered'] ?? $filterCounts['completed'] ?? null) }}</span>
            </a>
        </div>
    @endif
</div>
<script>
(function () {
    var userId = document.getElementById('dashboard-page')?.dataset.userId;
    if (!userId) {
        return;
    }
    try {
        var raw = sessionStorage.getItem('desk.hardware-tab-counts.' + userId);
        if (!raw) {
            return;
        }
        var snapshot = JSON.parse(raw);
        document.querySelectorAll('[data-hardware-count-pending="1"][data-hardware-count-key]').forEach(function (el) {
            var key = el.getAttribute('data-hardware-count-key');
            if (snapshot[key] === undefined || snapshot[key] === null) {
                return;
            }
            el.textContent = '(' + Number(snapshot[key]).toLocaleString('en-IN') + ')';
            el.removeAttribute('data-hardware-count-pending');
        });
    } catch (error) {
        // A broken snapshot must not block the hardware workspace.
    }
})();
</script>
