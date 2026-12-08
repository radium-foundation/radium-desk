import { handleHttpAuthStatus } from './core/session-lifecycle';
import { initTooltips } from './tooltips';
import {
    HARDWARE_PER_PAGE_STORAGE_KEY,
    buildHardwareRowsUrl,
    parsePositiveInt,
    readHardwarePerPagePreference,
    resolveHardwarePerPage,
} from './hardware-dashboard-progressive';
import { syncHardwareSelectionScope } from './hardware-dashboard-selection';
import {
    syncHardwareQueueEmptyState,
    visibleHardwareDataRowCount,
} from './hardware-workspace-empty-state';
import {
    clearHardwarePageCache,
    readHardwarePageCache,
    writeHardwarePageCache,
} from './hardware-dashboard-page-cache';
import { hydrateHardwareTabCounts, persistHardwareTabCounts } from './dashboard-last-captured';
import { HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS } from './dashboard-staggered-refresh';

let rowsAbortController = null;
let rowsInFlight = false;
let inFlightRowsKey = null;
let rowsRequestGeneration = 0;
let prefetchIdleHandle = null;
let prefetchGeneration = 0;
let trailingRealtimeRefresh = false;
let trailingUserLoad = null;
let lastRowsStartedAt = 0;
let realtimeTrailTimer = null;
let searchDebounceTimer = null;
let detachHardwareFilterClicks = null;

const HARDWARE_ROWS_RETRY_CAP_MS = 1000;
const HARDWARE_SKELETON_ROW_CLASS = 'dashboard-hardware-skeleton-row';

const hardwareRowsRequestKey = (workspace, page) => [
    workspace.dataset.hardwareScope || 'active',
    workspace.dataset.hardwareFilter || 'needs_action',
    String(page ?? workspace.dataset.hardwarePage ?? '1'),
    String(resolveHardwarePerPage(workspace.dataset.hardwarePerPage, 25)),
    (workspace.dataset.hardwareSearch || '').trim(),
].join('\u0000');

const hardwareRowElements = (root) => Array.from(root?.querySelectorAll?.('tr') ?? []);

const hasLoadedHardwareRows = (tbody) => hardwareRowElements(tbody)
    .some((row) => ! row.classList.contains(HARDWARE_SKELETON_ROW_CLASS));

const htmlIsSkeletonOnly = (html) => {
    if (typeof html !== 'string' || html.trim() === '') {
        return false;
    }

    const holder = document.createElement('tbody');
    holder.innerHTML = html;
    const rows = hardwareRowElements(holder);

    return rows.length > 0 && rows.every((row) => row.classList.contains(HARDWARE_SKELETON_ROW_CLASS));
};

const queueLatestUserRows = () => {
    trailingRealtimeRefresh = false;
    trailingUserLoad = {
        page: '1',
        subsequent: false,
        searchChanged: true,
        filterChanged: true,
    };
};

const hardwareRowsRetryDelayMs = (response) => {
    const raw = response?.headers?.get?.('Retry-After');
    const seconds = Number.parseFloat(String(raw ?? ''));
    if (!Number.isFinite(seconds) || seconds < 0) {
        return 250;
    }

    return Math.min(HARDWARE_ROWS_RETRY_CAP_MS, Math.round(seconds * 1000));
};

const waitForHardwareRowsRetry = (ms, signal) => new Promise((resolve, reject) => {
    if (signal?.aborted) {
        reject(new DOMException('The operation was aborted.', 'AbortError'));

        return;
    }

    const onAbort = () => {
        window.clearTimeout(timer);
        reject(new DOMException('The operation was aborted.', 'AbortError'));
    };
    const timer = window.setTimeout(() => {
        signal?.removeEventListener('abort', onAbort);
        resolve();
    }, ms);
    signal?.addEventListener('abort', onAbort, { once: true });
});

const hardwareFilterShell = (filter, scope) => {
    if (scope === 'shipped' || filter === 'completed' || filter === 'delivered') {
        return 'completed';
    }
    if (filter === 'shipping' || filter === 'out_for_pickup' || filter === 'in_transit' || filter === 'picked_up') {
        return 'shipping';
    }
    if (filter === 'ready_for_pickup') {
        return 'pickup';
    }

    return 'queue';
};

const readLiveHardwareSearch = () => {
    const input = document.querySelector('[data-hardware-quick-filter-input]');
    if (!input) {
        return null;
    }

    return input.value.trim();
};

const formatCount = (value) => `(${Math.max(0, Number(value) || 0)})`;

export const HARDWARE_TAB_COUNTS_STAGGER_MS = 2500;

export const deferHardwareTabCountsRefresh = (
    refresh,
    rowsDone,
    kpisDone,
    staggerMs = HARDWARE_TAB_COUNTS_STAGGER_MS,
) => Promise.all([
    rowsDone,
    Promise.race([
        kpisDone,
        new Promise((resolve) => {
            window.setTimeout(resolve, staggerMs);
        }),
    ]),
]).then(() => refresh());

const fetchRowsPayload = async (workspace, options, signal) => {
    const url = buildHardwareRowsUrl(workspace, options);
    const requestRows = () => fetch(url, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });

    let response = await requestRows();
    let authResult = await handleHttpAuthStatus(response);

    if (authResult.action === 'redirect' || authResult.action === 'reload') {
        throw new Error('HTTP 401');
    }

    if (response.status === 429) {
        await waitForHardwareRowsRetry(hardwareRowsRetryDelayMs(response), signal);
        response = await requestRows();
        authResult = await handleHttpAuthStatus(response);

        if (authResult.action === 'redirect' || authResult.action === 'reload') {
            throw new Error('HTTP 401');
        }
    }

    if (!response.ok) {
        throw new Error(`HTTP ${response.status}`);
    }

    return response.json();
};

const buildHardwareCountsUrl = (workspace) => {
    const base = workspace.dataset.hardwareCountsUrl;
    if (!base) {
        return null;
    }

    const url = new URL(base, window.location.origin);
    url.searchParams.set('hw_scope', workspace.dataset.hardwareScope || 'active');
    url.searchParams.set('hw_filter', workspace.dataset.hardwareFilter || 'needs_action');
    const search = workspace.dataset.hardwareSearch || '';
    if (search !== '') {
        url.searchParams.set('q', search);
    }

    return url;
};

const refreshHardwareNavCounts = async (workspace) => {
    const url = buildHardwareCountsUrl(workspace);
    if (!url) {
        return;
    }

    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        const authResult = await handleHttpAuthStatus(response);

        if (authResult.action === 'redirect' || authResult.action === 'reload') {
            return;
        }

        if (!response.ok) {
            return;
        }
        const payload = await response.json();
        const navRoot = workspace.closest('.dashboard-service-cases-card') ?? workspace;
        updateCounts(navRoot, payload.scope_counts ?? {}, payload.filter_counts ?? {});
    } catch {
        // Non-blocking nav count refresh.
    }
};

const persistHardwarePerPage = (perPage) => {
    try {
        window.localStorage?.setItem(HARDWARE_PER_PAGE_STORAGE_KEY, String(perPage));
    } catch {
        // Private browsing can reject localStorage writes.
    }
};

const syncHardwarePerPageControl = (root, perPage) => {
    root.querySelectorAll('[data-hardware-per-page-label]').forEach((label) => {
        label.textContent = String(perPage);
    });
    root.querySelectorAll('[data-hardware-per-page-input]').forEach((input) => {
        input.value = String(perPage);
    });
    root.querySelectorAll('[data-hardware-per-page-option]').forEach((button) => {
        const active = Number(button.getAttribute('data-hardware-per-page-option')) === perPage;
        button.classList.toggle('is-active', active);
        if (active) {
            button.setAttribute('aria-current', 'true');
        } else {
            button.removeAttribute('aria-current');
        }
        let check = button.querySelector('[data-hardware-per-page-check]');
        if (active && !check) {
            check = button.ownerDocument.createElement('span');
            check.className = 'dashboard-hardware-per-page__check';
            check.dataset.hardwarePerPageCheck = '';
            check.setAttribute('aria-hidden', 'true');
            check.textContent = '✓';
            button.append(check);
        } else if (!active && check) {
            check.remove();
        }
    });
};

const applyRowsPayload = (workspace, tbody, paginationHost, payload, { appendRows = false, refreshPagination = false, preserveLoadedRows = false } = {}) => {
    const skipRowHtml = preserveLoadedRows
        && hasLoadedHardwareRows(tbody)
        && typeof payload.rows_html === 'string'
        && htmlIsSkeletonOnly(payload.rows_html);

    if (tbody && typeof payload.rows_html === 'string' && ! skipRowHtml) {
        if (appendRows) {
            tbody.insertAdjacentHTML('beforeend', payload.rows_html);
        } else {
            tbody.innerHTML = payload.rows_html;
        }
        syncHardwareQueueEmptyState(tbody);
    }
    if (paginationHost && typeof payload.pagination_html === 'string' && (!appendRows || refreshPagination)) {
        paginationHost.innerHTML = payload.pagination_html;
    }

    if (payload.page !== undefined && !appendRows) {
        workspace.dataset.hardwarePage = String(payload.page);
    }
    if (payload.last_page !== undefined) {
        workspace.dataset.hardwareLastPage = String(payload.last_page);
    }
    if (payload.unfiltered_total !== undefined) {
        workspace.dataset.hardwareUnfilteredTotal = String(payload.unfiltered_total);
    }

    if (payload.per_page !== undefined) {
        const perPage = resolveHardwarePerPage(payload.per_page, resolveHardwarePerPage(workspace.dataset.hardwarePerPage, 25));
        workspace.dataset.hardwarePerPage = String(perPage);
        syncHardwarePerPageControl(workspace.closest('.dashboard-service-cases-card') ?? workspace, perPage);
    }

    workspace.dataset.hardwareInspectedCount = String(payload.inspected_fulfilment_count ?? '');
    workspace.dataset.hardwareRowsLoaded = '1';
    updateCounts(workspace.closest('.dashboard-service-cases-card') ?? workspace, payload.scope_counts ?? {}, payload.filter_counts ?? {});

    return { skippedRowHtml: skipRowHtml };
};

const syncLocationQuery = (workspace) => {
    const url = new URL(window.location.href);
    const search = workspace.dataset.hardwareSearch || '';
    const page = workspace.dataset.hardwarePage || '1';

    if (search === '') {
        url.searchParams.delete('q');
    } else {
        url.searchParams.set('q', search);
    }

    const filter = workspace.dataset.hardwareFilter || '';
    const scope = workspace.dataset.hardwareScope || '';
    if (filter !== '') {
        url.searchParams.set('hw_filter', filter);
    }
    if (scope !== '') {
        url.searchParams.set('hw_scope', scope);
    }

    if (page === '1') {
        url.searchParams.delete('hw_page');
    } else {
        url.searchParams.set('hw_page', page);
    }

    const perPage = resolveHardwarePerPage(workspace.dataset.hardwarePerPage, 25);
    url.searchParams.set('hw_per_page', String(perPage));
    workspace.ownerDocument?.querySelectorAll('[data-hardware-per-page-input]').forEach((input) => {
        input.value = String(perPage);
    });

    window.history.replaceState({}, '', url);
};

const updateCounts = (root, scopeCounts = {}, filterCounts = {}) => {
    root.querySelectorAll('[data-hardware-filter-count]').forEach((el) => {
        const key = el.getAttribute('data-hardware-filter-count');
        if (key && Object.prototype.hasOwnProperty.call(filterCounts, key)) {
            el.textContent = formatCount(filterCounts[key]);
        }
    });
    root.querySelectorAll('[data-hardware-scope-count]').forEach((el) => {
        const key = el.getAttribute('data-hardware-scope-count');
        if (key === 'active' && scopeCounts.active !== undefined) {
            el.textContent = formatCount(scopeCounts.active);
        }
    });
    persistHardwareTabCounts(root.ownerDocument ?? document);
};

const setStatus = (workspace, message) => {
    const status = workspace.querySelector('[data-hardware-rows-status]');
    if (status) {
        status.textContent = message;
    }
};

const showError = (workspace, message, show) => {
    const error = workspace.querySelector('[data-hardware-rows-error]');
    const errorText = workspace.querySelector('[data-hardware-rows-error-text]');
    if (!error) {
        return;
    }
    if (show) {
        error.classList.remove('d-none');
        error.hidden = false;
        if (errorText) {
            errorText.textContent = message;
        }
    } else {
        error.classList.add('d-none');
        error.hidden = true;
    }
};

const setPageLoading = (workspace, show) => {
    const indicator = workspace.querySelector('[data-hardware-page-loading]');
    if (!indicator) {
        return;
    }
    if (show) {
        indicator.classList.remove('d-none');
        indicator.hidden = false;
    } else {
        indicator.classList.add('d-none');
        indicator.hidden = true;
    }
};

const setChunkLoading = (workspace, show) => {
    const tableWrap = workspace.querySelector('.dashboard-cases-table-wrap');
    tableWrap?.classList.toggle('dashboard-hardware-table-wrap--chunk-loading', show);
};

const cancelScheduledPrefetch = () => {
    prefetchGeneration += 1;
    if (prefetchIdleHandle !== null) {
        if (typeof cancelIdleCallback === 'function') {
            cancelIdleCallback(prefetchIdleHandle);
        } else {
            window.clearTimeout(prefetchIdleHandle);
        }
    }
    prefetchIdleHandle = null;
};

const loadShiprocketBalance = async (workspace) => {
    const shiprocketUrl = workspace.dataset.hardwareShiprocketUrl;
    const card = workspace.closest('.dashboard-service-cases-card');
    const balance = card?.querySelector('[data-shiprocket-balance]');
    if (!shiprocketUrl || !balance) {
        return;
    }

    try {
        const response = await fetch(shiprocketUrl, {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });

        const authResult = await handleHttpAuthStatus(response);

        if (authResult.action === 'redirect' || authResult.action === 'reload') {
            return;
        }

        if (!response.ok) {
            return;
        }
        const payload = await response.json();
        if (typeof payload.html !== 'string') {
            return;
        }
        balance.outerHTML = payload.html;
        const next = card.querySelector('[data-shiprocket-balance]');
        const brand = next?.querySelector('.dashboard-shiprocket-balance__brand');
        if (brand) {
            brand.textContent = 'SR';
        }
        if (next) {
            next.title = 'Shiprocket wallet balance';
            next.setAttribute('aria-label', 'Shiprocket wallet balance');
        }
    } catch {
        // Informational widget only.
    }
};

const bindPerPage = (workspace, loadRows) => {
    const root = workspace.closest('.dashboard-service-cases-card') ?? workspace.ownerDocument ?? workspace;
    const chosen = readHardwarePerPagePreference(workspace);
    workspace.dataset.hardwarePerPage = String(chosen);
    persistHardwarePerPage(chosen);
    syncHardwarePerPageControl(root, chosen);

    if (root.dataset?.hardwarePerPageBound === '1') {
        return;
    }
    if (root.dataset) {
        root.dataset.hardwarePerPageBound = '1';
    }

    root.addEventListener('click', (event) => {
        const option = event.target.closest?.('[data-hardware-per-page-option]');
        if (!option || !root.contains(option)) {
            return;
        }
        event.preventDefault();
        const next = resolveHardwarePerPage(option.getAttribute('data-hardware-per-page-option'), 0);
        if (next === 0) {
            return;
        }
        const current = resolveHardwarePerPage(workspace.dataset.hardwarePerPage, 25);
        const page = workspace.dataset.hardwarePage || '1';
        if (next === current && page === '1') {
            return;
        }

        workspace.dataset.hardwarePerPage = String(next);
        workspace.dataset.hardwarePage = '1';
        persistHardwarePerPage(next);
        syncHardwarePerPageControl(root, next);
        option.closest('.dropdown')?.classList.remove('show');
        option.closest('.dropdown-menu')?.classList.remove('show');
        clearHardwarePageCache(workspace);
        syncLocationQuery(workspace);
        void loadRows({ page: '1' });
    });
};

const bindPagination = (workspace, loadRows) => {
    workspace.querySelectorAll('[data-hardware-pagination-link]').forEach((link) => {
        link.addEventListener('click', (event) => {
            event.preventDefault();
            const targetPage = link.getAttribute('data-hardware-page-target');
            if (!targetPage) {
                return;
            }
            workspace.dataset.hardwarePage = targetPage;
            syncLocationQuery(workspace);
            void loadRows({ page: targetPage, subsequent: true });
        });
    });
};

const bindDebouncedSearch = (workspace, loadRows) => {
    const filterRoot = document.querySelector('[data-hardware-quick-filter]');
    const input = filterRoot?.querySelector('[data-hardware-quick-filter-input]');
    const form = input?.closest('form');
    if (!input) {
        return;
    }

    const debounceMs = parsePositiveInt(workspace.dataset.hardwareSearchDebounceMs, 300);

    const scheduleSearch = () => {
        window.clearTimeout(searchDebounceTimer);
        searchDebounceTimer = window.setTimeout(() => {
            searchDebounceTimer = null;
            const nextSearch = input.value.trim();
            if (nextSearch === (workspace.dataset.hardwareSearch || '') && !rowsInFlight) {
                return;
            }
            clearHardwarePageCache(workspace);
            workspace.dataset.hardwareSearch = nextSearch;
            workspace.dataset.hardwarePage = '1';
            syncLocationQuery(workspace);
            void loadRows({ page: '1', searchChanged: true, filterChanged: true });
        }, debounceMs);
    };

    input.addEventListener('input', () => {
        if (rowsInFlight) {
            window.clearTimeout(searchDebounceTimer);
            searchDebounceTimer = null;
            workspace.dataset.hardwareSearch = input.value.trim();
            workspace.dataset.hardwarePage = '1';
            syncLocationQuery(workspace);
            queueLatestUserRows();

            return;
        }

        scheduleSearch();
    });
    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        window.clearTimeout(searchDebounceTimer);
        searchDebounceTimer = null;
        clearHardwarePageCache(workspace);
        workspace.dataset.hardwareSearch = input.value.trim();
        workspace.dataset.hardwarePage = '1';
        syncLocationQuery(workspace);
        void loadRows({ page: '1', searchChanged: true, filterChanged: true });
    });
};

const lifecycleShell = (filter, scope) => {
    const shell = hardwareFilterShell(filter, scope);
    if (shell === 'pickup' || shell === 'shipping' || shell === 'completed') {
        return shell;
    }

    return null;
};

const markClickedHardwareChip = (link) => {
    const tablist = link.closest('[role="tablist"]') ?? link.parentElement;
    tablist?.querySelectorAll('a.dashboard-case-filter-chip').forEach((chip) => {
        const active = chip === link;
        chip.classList.toggle('is-active', active);
        chip.setAttribute('aria-selected', active ? 'true' : 'false');
        if (active) {
            chip.setAttribute('aria-current', 'page');
        } else {
            chip.removeAttribute('aria-current');
        }
    });
};

const syncHardwareLifecyclePill = (workspace, filter, scope) => {
    const nav = workspace.closest('.dashboard-service-cases-card')?.querySelector('[data-hardware-lifecycle]')
        ?? workspace.ownerDocument?.querySelector('[data-hardware-lifecycle]');
    if (!nav) {
        return;
    }

    const activeShell = lifecycleShell(filter, scope);
    const shown = activeShell ?? 'shipping';
    const labels = { pickup: 'Pickup', shipping: 'Shipping', completed: 'Completed' };
    const keys = { pickup: 'ready_for_pickup', shipping: 'shipping', completed: 'completed' };
    const label = nav.querySelector('[data-hardware-lifecycle-label]');
    const count = nav.querySelector('[data-hardware-lifecycle-count]');
    const toggle = nav.querySelector('[data-hardware-lifecycle-toggle]');
    if (label) {
        label.textContent = labels[shown];
    }
    if (toggle) {
        toggle.classList.toggle('is-active', activeShell !== null);
        toggle.classList.toggle('dashboard-case-filter-chip--primary', shown === 'completed');
        toggle.classList.toggle('dashboard-case-filter-chip--warning', shown !== 'completed');
        toggle.setAttribute('aria-selected', activeShell !== null ? 'true' : 'false');
    }
    if (count) {
        count.setAttribute('data-hardware-filter-count', keys[shown]);
        count.setAttribute('data-hardware-count-key', keys[shown]);
        const source = nav.querySelector(`[data-hardware-lifecycle-option="${keys[shown]}"] [data-hardware-filter-count]`);
        if (source && source !== count) {
            count.textContent = source.textContent;
        }
    }
    nav.querySelectorAll('[data-hardware-lifecycle-option]').forEach((option) => {
        const active = activeShell !== null && option.getAttribute('data-hardware-lifecycle-option') === keys[shown];
        option.classList.toggle('is-active', active);
        if (active) {
            option.setAttribute('aria-current', 'page');
        } else {
            option.removeAttribute('aria-current');
        }
    });
};

const bindHardwareFilterTabs = (workspace, loadRows) => {
    detachHardwareFilterClicks?.();

    const onClick = (event) => {
        if (!workspace.isConnected) {
            return;
        }
        if (event.defaultPrevented || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }
        if (typeof event.button === 'number' && event.button !== 0) {
            return;
        }

        const link = event.target.closest?.('.dashboard-hardware-nav a[href]');
        if (!link) {
            return;
        }

        let url;
        try {
            url = new URL(link.href, window.location.origin);
        } catch {
            return;
        }

        const filter = url.searchParams.get('hw_filter');
        if (!filter) {
            return;
        }

        const scope = url.searchParams.get('hw_scope') || workspace.dataset.hardwareScope || 'active';
        const currentShell = hardwareFilterShell(
            workspace.dataset.hardwareFilter || 'needs_action',
            workspace.dataset.hardwareScope || 'active',
        );
        if (currentShell !== hardwareFilterShell(filter, scope)) {
            markClickedHardwareChip(link);
            syncHardwareLifecyclePill(workspace, filter, scope);

            return;
        }

        event.preventDefault();
        workspace.dataset.hardwareFilter = filter;
        workspace.dataset.hardwareScope = scope;
        workspace.dataset.hardwarePage = '1';
        const liveSearch = readLiveHardwareSearch();
        if (liveSearch !== null) {
            workspace.dataset.hardwareSearch = liveSearch;
        }
        clearHardwarePageCache(workspace);

        markClickedHardwareChip(link);
        syncHardwareLifecyclePill(workspace, filter, scope);
        link.closest('.dropdown')?.classList.remove('show');
        link.closest('.dropdown-menu')?.classList.remove('show');

        syncLocationQuery(workspace);
        void loadRows({ page: '1', searchChanged: true, filterChanged: true });
    };

    document.addEventListener('click', onClick);
    detachHardwareFilterClicks = () => {
        document.removeEventListener('click', onClick);
        detachHardwareFilterClicks = null;
    };
};

const prefetchHardwarePage = (workspace, page) => {
    if (readHardwarePageCache(workspace, page)) {
        return;
    }

    void fetchRowsPayload(workspace, {
        page,
        origin: window.location.origin,
    }).then((payload) => {
        writeHardwarePageCache(workspace, page, payload);
    }).catch(() => {
        // Best-effort prefetch only.
    });
};

const scheduleIdlePrefetch = (workspace, pageNum, payload) => {
    cancelScheduledPrefetch();
    const generation = prefetchGeneration;
    const nextPage = parsePositiveInt(String(Number(pageNum) + 1), 0);

    if (nextPage <= 1 || !payload.last_page || nextPage > payload.last_page) {
        return;
    }

    const runPrefetch = () => {
        if (generation !== prefetchGeneration || rowsInFlight) {
            return;
        }
        prefetchHardwarePage(workspace, String(nextPage));
    };

    if (typeof requestIdleCallback === 'function') {
        prefetchIdleHandle = requestIdleCallback(runPrefetch, { timeout: 4000 });
    } else {
        prefetchIdleHandle = window.setTimeout(runPrefetch, 2000);
    }
};

export const initHardwareDashboardAsync = (root = document) => {
    hydrateHardwareTabCounts(root);

    const workspace = root.querySelector('[data-hardware-workspace]');
    if (!workspace || workspace.dataset.hardwareDeferRows !== '1') {
        return;
    }

    if (workspace.dataset.hardwareAsyncBound === '1') {
        return;
    }
    workspace.dataset.hardwareAsyncBound = '1';

    const tbody = workspace.querySelector('#dashboard-hardware-body');
    const paginationHost = workspace.querySelector('[data-hardware-pagination-host]');
    const tableWrap = workspace.querySelector('.dashboard-cases-table-wrap');
    const selectAll = workspace.querySelector('[data-hardware-select-all]');

    function drainHardwareRowsTrail() {
        if (trailingUserLoad) {
            const next = trailingUserLoad;
            trailingUserLoad = null;
            trailingRealtimeRefresh = false;
            void loadRows(next);

            return;
        }

        if (!trailingRealtimeRefresh) {
            return;
        }

        trailingRealtimeRefresh = false;
        if ((workspace.dataset.hardwareSearch || '').trim() !== '') {
            return;
        }

        if (realtimeTrailTimer !== null) {
            return;
        }

        const elapsed = lastRowsStartedAt > 0 ? Date.now() - lastRowsStartedAt : HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS;
        const wait = Math.max(0, HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS - elapsed);
        realtimeTrailTimer = window.setTimeout(() => {
            realtimeTrailTimer = null;
            if ((workspace.dataset.hardwareSearch || '').trim() !== '' || rowsInFlight) {
                if (rowsInFlight) {
                    trailingRealtimeRefresh = true;
                }

                return;
            }
            void loadRows({
                page: workspace.dataset.hardwarePage || '1',
                realtime: true,
                fromTrail: true,
            });
        }, wait);
    }

    const loadRows = async ({ page, subsequent = false, searchChanged = false, filterChanged = false, realtime = false, fromTrail = false } = {}) => {
        if (realtime && (workspace.dataset.hardwareSearch || '').trim() !== '') {
            trailingRealtimeRefresh = false;

            return;
        }

        const requestKey = hardwareRowsRequestKey(workspace, page ?? workspace.dataset.hardwarePage ?? '1');

        if (rowsInFlight) {
            if (realtime && requestKey === inFlightRowsKey) {
                // Same scope/filter/page/per-page/search is already loading.
                // Ignore the duplicate reconnect trigger and do not abort it.
                trailingRealtimeRefresh = true;

                return;
            }

            if (realtime) {
                trailingRealtimeRefresh = true;
            } else if (searchChanged || filterChanged) {
                queueLatestUserRows();
            } else if (!(trailingUserLoad?.searchChanged || trailingUserLoad?.filterChanged)) {
                trailingUserLoad = { page, subsequent, searchChanged };
            }

            return;
        }

        if (realtime && !fromTrail && lastRowsStartedAt > 0 && (Date.now() - lastRowsStartedAt) < HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS) {
            trailingRealtimeRefresh = true;
            drainHardwareRowsTrail();

            return;
        }

        if (searchChanged || filterChanged) {
            const liveSearch = readLiveHardwareSearch();
            if (liveSearch !== null) {
                workspace.dataset.hardwareSearch = liveSearch;
            }
            workspace.dataset.hardwarePage = '1';
            page = '1';
        }

        syncHardwareSelectionScope(workspace);
        cancelScheduledPrefetch();
        const requestGeneration = ++rowsRequestGeneration;
        const pageNum = String(page ?? workspace.dataset.hardwarePage ?? '1');
        const preserveLoadedRows = realtime === true && hasLoadedHardwareRows(tbody);

        rowsAbortController = new AbortController();
        inFlightRowsKey = hardwareRowsRequestKey(workspace, pageNum);
        rowsInFlight = true;
        lastRowsStartedAt = Date.now();
        showError(workspace, '', false);

        // Realtime trails must hit the server. The page cache would turn the
        // single follow-up refresh into a no-op after the in-flight response.
        const cached = !searchChanged && !realtime ? readHardwarePageCache(workspace, pageNum) : null;
        if (cached) {
            applyRowsPayload(workspace, tbody, paginationHost, cached.payload, { preserveLoadedRows });
            tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
            setPageLoading(workspace, false);
            initTooltips(workspace);
            bindPagination(workspace, loadRows);
        } else if (preserveLoadedRows) {
            // Background and reconnect refreshes keep the current rows on screen.
        } else if (subsequent) {
            setPageLoading(workspace, true);
            setStatus(workspace, 'Loading next hardware queue page.');
        } else if (searchChanged) {
            tableWrap?.classList.add('dashboard-hardware-table-wrap--loading');
            setStatus(workspace, 'Searching hardware queue.');
        } else if (workspace.dataset.hardwareRowsLoaded !== '1' && ! hasLoadedHardwareRows(tbody)) {
            setStatus(workspace, 'Loading hardware queue rows.');
        }

        try {
            let payload = cached?.payload ?? null;

            if (!payload) {
                payload = await fetchRowsPayload(workspace, {
                    page: pageNum,
                    origin: window.location.origin,
                }, rowsAbortController.signal);
            }

            if (requestGeneration !== rowsRequestGeneration || !payload) {
                return;
            }

            if (trailingUserLoad?.searchChanged || trailingUserLoad?.filterChanged) {
                return;
            }

            let skippedRowHtml = false;

            if (!cached) {
                tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
                skippedRowHtml = applyRowsPayload(workspace, tbody, paginationHost, payload, {
                    preserveLoadedRows,
                })?.skippedRowHtml === true;
            }

            if (! skippedRowHtml) {
                writeHardwarePageCache(workspace, pageNum, payload);
            }
            bindPagination(workspace, loadRows);

            if (selectAll) {
                selectAll.disabled = false;
            }

            initTooltips(workspace);
            workspace.dispatchEvent(new CustomEvent('hardware:rows-loaded', { bubbles: true, detail: payload }));
            syncLocationQuery(workspace);

            const rendered = visibleHardwareDataRowCount(tbody);
            if (rendered === 0) {
                const emptyText = tbody?.querySelector('[data-hardware-empty-state], td.dashboard-cases-empty')?.textContent?.trim();
                setStatus(workspace, emptyText || 'No hardware orders in this queue.');
            } else {
                const total = Number(payload.unfiltered_total ?? rendered);
                setStatus(workspace, `Loaded page ${payload.page ?? pageNum} of ${payload.last_page ?? 1} (${total > 0 ? total : rendered} matching orders).`);
            }

            if (pageNum === '1') {
                scheduleIdlePrefetch(workspace, pageNum, payload);
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }
            if (requestGeneration !== rowsRequestGeneration) {
                return;
            }
            if (trailingUserLoad?.searchChanged || trailingUserLoad?.filterChanged) {
                return;
            }
            if (cached || preserveLoadedRows) {
                setStatus(workspace, cached
                    ? 'Showing cached hardware page; refresh failed.'
                    : 'Showing the current hardware page; background refresh failed.');
            } else {
                tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
                showError(workspace, 'Hardware queue rows could not be loaded. Please retry.', true);
                setStatus(workspace, 'Hardware queue failed to load.');
            }
        } finally {
            tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
            setPageLoading(workspace, false);
            setChunkLoading(workspace, false);
            if (requestGeneration === rowsRequestGeneration) {
                rowsInFlight = false;
                inFlightRowsKey = null;
                drainHardwareRowsTrail();
            }
        }
    };

    workspace.querySelector('[data-hardware-rows-retry]')?.addEventListener('click', () => {
        clearHardwarePageCache(workspace);
        delete workspace.dataset.hardwareRowsLoaded;
        void loadRows();
    });

    bindPerPage(workspace, loadRows);
    bindPagination(workspace, loadRows);
    bindDebouncedSearch(workspace, loadRows);
    bindHardwareFilterTabs(workspace, loadRows);

    workspace.addEventListener('hardware:request-reload', () => {
        clearHardwarePageCache(workspace);
        delete workspace.dataset.hardwareRowsLoaded;
        void loadRows({ searchChanged: true });
    });

    workspace.__loadHardwareRows = loadRows;

    const rowsDone = new Promise((resolve) => {
        if (workspace.dataset.hardwareRowsLoaded === '1') {
            resolve();

            return;
        }

        const timer = window.setTimeout(resolve, 8000);
        workspace.addEventListener('hardware:rows-loaded', () => {
            window.clearTimeout(timer);
            resolve();
        }, { once: true });
    });
    const kpisDone = new Promise((resolve) => {
        root.addEventListener('dashboard:primary-kpis-loaded', () => resolve(), { once: true });
    });
    void deferHardwareTabCountsRefresh(
        () => refreshHardwareNavCounts(workspace),
        rowsDone,
        kpisDone,
    );

    void loadRows();
    void loadShiprocketBalance(workspace);
};

const selectedFulfilmentIds = (workspace) => [...workspace.querySelectorAll('[data-hardware-select]:checked')]
    .map((input) => input.getAttribute('data-hardware-fulfilment-id')
        || input.closest('tr')?.getAttribute('data-hardware-fulfilment-id'))
    .filter(Boolean);

export const refreshHardwareWorkspacePreservingOperatorState = async (root = document) => {
    const workspace = root.querySelector?.('[data-hardware-workspace]') ?? null;
    if (!workspace || typeof workspace.__loadHardwareRows !== 'function') {
        return { refreshed: false };
    }

    const dialogOpen = Boolean(document.querySelector('.modal.show, dialog[open]'));
    const selected = selectedFulfilmentIds(workspace);

    if (dialogOpen) {
        await refreshHardwareNavCounts(workspace);

        return { refreshed: 'counts', preservedDialog: true, selected };
    }

    if ((workspace.dataset.hardwareSearch || '').trim() !== '') {
        return { refreshed: false, pausedForSearch: true, selected };
    }

    await workspace.__loadHardwareRows({ page: workspace.dataset.hardwarePage || '1', realtime: true });
    selected.forEach((id) => {
        const box = workspace.querySelector(`[data-hardware-fulfilment-id="${id}"]`);
        if (box) {
            box.checked = true;
        }
    });

    return { refreshed: 'rows', preservedDialog: false, selected };
};

export const resetHardwareDashboardPrefetchForTests = () => {
    cancelScheduledPrefetch();
};

export const resetHardwareRowsFlightForTests = () => {
    trailingRealtimeRefresh = false;
    trailingUserLoad = null;
    lastRowsStartedAt = 0;
    rowsInFlight = false;
    inFlightRowsKey = null;
    rowsRequestGeneration += 1;
    if (realtimeTrailTimer !== null) {
        window.clearTimeout(realtimeTrailTimer);
        realtimeTrailTimer = null;
    }
    if (searchDebounceTimer !== null) {
        window.clearTimeout(searchDebounceTimer);
        searchDebounceTimer = null;
    }
    detachHardwareFilterClicks?.();
    rowsAbortController = null;
    cancelScheduledPrefetch();
};