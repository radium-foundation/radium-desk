@php
    use App\Services\HardwareFulfilment\HardwareDashboardPageSizer;

    $rows = $hardwareWorkspace['rows'] ?? collect();
    $search = $hardwareWorkspace['search'] ?? '';
    $page = max(1, (int) ($hardwareWorkspace['page'] ?? 1));
    $perPage = HardwareDashboardPageSizer::resolvePerPage($hardwareWorkspace['per_page'] ?? null);
    $matching = max(0, (int) ($hardwareWorkspace['unfilteredTotal'] ?? $hardwareWorkspace['unfiltered_total'] ?? $rows->count()));
    $lastPage = max(1, (int) ($hardwareWorkspace['last_page'] ?? (int) ceil($matching / $perPage)));
    if ($matching > 0) {
        $lastPage = max(1, (int) ceil($matching / $perPage));
    }
    $rowCount = $rows instanceof \Countable ? count($rows) : 0;
    $rangeStart = $matching > 0 ? (($page - 1) * $perPage) + 1 : 0;
    $rangeEnd = $matching > 0
        ? min($matching, ($page - 1) * $perPage + ($rowCount > 0 ? $rowCount : min($perPage, $matching - (($page - 1) * $perPage))))
        : 0;
    $showPager = $matching > $perPage && $lastPage > 1;
    $pageQuery = static function (int $pageNum) use ($hardwareWorkspace, $search, $perPage): string {
        return route('dashboard', array_filter([
            'workspace' => 'hardware',
            'hw_scope' => $hardwareWorkspace['scope'] ?? 'active',
            'hw_filter' => $hardwareWorkspace['filter'] ?? 'needs_action',
            'q' => $search !== '' ? $search : null,
            'hw_per_page' => $perPage,
            'hw_page' => $pageNum > 1 ? $pageNum : null,
        ], static fn ($value) => $value !== null && $value !== ''));
    };
@endphp
@if($matching > 0)
    <nav class="dashboard-hardware-pagination" aria-label="Hardware queue pages" data-hardware-pagination>
        <p class="dashboard-hardware-pagination__summary" data-hardware-pagination-summary>
            Showing {{ $rangeStart }}–{{ $rangeEnd }} of {{ $matching }}
        </p>
        @if($showPager)
            <div class="dashboard-hardware-pagination__controls">
                @if($page > 1)
                    <a class="dashboard-hardware-pagination__btn"
                       href="{{ $pageQuery($page - 1) }}"
                       data-hardware-pagination-link
                       data-hardware-page-target="{{ $page - 1 }}">‹ Prev</a>
                @else
                    <span class="dashboard-hardware-pagination__btn is-disabled" aria-disabled="true">‹ Prev</span>
                @endif
                <span class="dashboard-hardware-pagination__status" data-hardware-pagination-label>Page {{ $page }} of {{ $lastPage }}</span>
                @if($page < $lastPage)
                    <a class="dashboard-hardware-pagination__btn"
                       href="{{ $pageQuery($page + 1) }}"
                       data-hardware-pagination-link
                       data-hardware-page-target="{{ $page + 1 }}">Next ›</a>
                @else
                    <span class="dashboard-hardware-pagination__btn is-disabled" aria-disabled="true">Next ›</span>
                @endif
            </div>
        @endif
    </nav>
@endif
