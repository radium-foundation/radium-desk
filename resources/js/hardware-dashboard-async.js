import { handleHttpAuthStatus } from './core/session-lifecycle';
import { initTooltips } from './tooltips';
import { buildHardwareRowsUrl, parsePositiveInt } from './hardware-dashboard-progressive';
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
let rowsRequestGeneration = 0;
let prefetchIdleHandle = null;
let prefetchGeneration = 0;
let trailingRealtimeRefresh = false;
let trailingUserLoad = null;
let lastRowsStartedAt = 0;
let realtimeTrailTimer = null;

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

const parseChunkSizes = (workspace) => ({
    first: parsePositiveInt(workspace.dataset.hardwareFirstChunk, 4),
    followUp: parsePositiveInt(workspace.dataset.hardwareRowChunk, 3),
});

const fetchRowsPayload = async (workspace, options, signal) => {
    const response = await fetch(buildHardwareRowsUrl(workspace, options), {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
        signal,
    });

    const authResult = await handleHttpAuthStatus(response);

    if (authResult.action === 'redirect' || authResult.action === 'reload') {
        throw new Error('HTTP 401');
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

const syncLoadMoreButton = (workspace, payload) => {
    const host = workspace.querySelector('[data-hardware-load-more-host]');
    const button = workspace.querySelector('[data-hardware-load-more]');
    if (!host && !button) {
        return;
    }

    const chunk = payload?.chunk ?? {};
    const chunkPending = chunk.enabled === true && chunk.complete === false;
    const total = Number(payload?.unfiltered_total ?? workspace.dataset.hardwareUnfilteredTotal ?? 0);
    const loaded = visibleHardwareDataRowCount(workspace.querySelector('#dashboard-hardware-body'));
    const page = Number(payload?.page ?? workspace.dataset.hardwarePage ?? 1);
    const lastPage = Number(payload?.last_page ?? workspace.dataset.hardwareLastPage ?? 1);
    const more = !chunkPending && (loaded < total || page < lastPage);
    if (host) {
        host.hidden = !more;
        host.classList.toggle('d-none', !more);
    }
    if (button) {
        button.hidden = !more;
        button.disabled = rowsInFlight;
    }
};

const applyRowsPayload = (workspace, tbody, paginationHost, payload, { appendRows = false, refreshPagination = false } = {}) => {
    if (tbody && typeof payload.rows_html === 'string') {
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

    workspace.dataset.hardwareInspectedCount = String(payload.inspected_fulfilment_count ?? '');
    workspace.dataset.hardwareRowsLoaded = '1';
    updateCounts(workspace, payload.scope_counts ?? {}, payload.filter_counts ?? {});
    syncLoadMoreButton(workspace, payload);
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

    if (page === '1') {
        url.searchParams.delete('hw_page');
    } else {
        url.searchParams.set('hw_page', page);
    }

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
    } catch {
        // Informational widget only.
    }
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
    let debounceTimer = null;

    const scheduleSearch = () => {
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(() => {
            const nextSearch = input.value.trim();
            if (nextSearch === (workspace.dataset.hardwareSearch || '')) {
                return;
            }
            clearHardwarePageCache(workspace);
            workspace.dataset.hardwareSearch = nextSearch;
            workspace.dataset.hardwarePage = '1';
            syncLocationQuery(workspace);
            void loadRows({ page: '1', searchChanged: true });
        }, debounceMs);
    };

    input.addEventListener('input', scheduleSearch);
    form?.addEventListener('submit', (event) => {
        event.preventDefault();
        window.clearTimeout(debounceTimer);
        clearHardwarePageCache(workspace);
        workspace.dataset.hardwareSearch = input.value.trim();
        workspace.dataset.hardwarePage = '1';
        syncLocationQuery(workspace);
        void loadRows({ page: '1', searchChanged: true });
    });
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

    const loadChunkedPage = async (requestGeneration, page) => {
        const { first } = parseChunkSizes(workspace);
        const initialPerPage = parsePositiveInt(workspace.dataset.hardwareInitialPerPage, 10);

        const firstPayload = await fetchRowsPayload(workspace, {
            page,
            chunkOffset: 0,
            chunkLimit: first,
            origin: window.location.origin,
        }, rowsAbortController.signal);

        if (requestGeneration !== rowsRequestGeneration) {
            return null;
        }

        tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
        applyRowsPayload(workspace, tbody, paginationHost, firstPayload);

        let mergedPayload = { ...firstPayload };
        const chunk = firstPayload.chunk ?? {};

        if (chunk.complete === false) {
            const nextOffset = Number(chunk.next_offset ?? first);
            const pageRowTotal = Number(chunk.page_row_total ?? initialPerPage);
            const remainder = Math.max(0, pageRowTotal - nextOffset);

            if (remainder > 0) {
                setChunkLoading(workspace, true);

                const remainderPayload = await fetchRowsPayload(workspace, {
                    page,
                    chunkOffset: nextOffset,
                    chunkLimit: remainder,
                    skipCounts: true,
                    origin: window.location.origin,
                }, rowsAbortController.signal);

                if (requestGeneration !== rowsRequestGeneration) {
                    return null;
                }

                applyRowsPayload(workspace, tbody, paginationHost, remainderPayload, { appendRows: true });
                mergedPayload = {
                    ...mergedPayload,
                    inspected_fulfilment_count: remainderPayload.inspected_fulfilment_count,
                    chunk: remainderPayload.chunk,
                };
            }
        }

        setChunkLoading(workspace, false);
        if (tbody) {
            mergedPayload.rows_html = tbody.innerHTML;
        }

        return mergedPayload;
    };

    function drainHardwareRowsTrail() {
        if (trailingUserLoad) {
            const next = trailingUserLoad;
            trailingUserLoad = null;
            trailingRealtimeRefresh = false;
            if (next.loadMore) {
                void loadMore();

                return;
            }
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

    const loadMore = async () => {
        if (rowsInFlight) {
            trailingUserLoad = { loadMore: true };

            return;
        }

        const currentPage = parsePositiveInt(workspace.dataset.hardwarePage, 1);
        const lastPage = parsePositiveInt(workspace.dataset.hardwareLastPage, 1);
        const loaded = visibleHardwareDataRowCount(tbody);
        const total = Number(workspace.dataset.hardwareUnfilteredTotal ?? 0);
        if (loaded >= total && currentPage >= lastPage) {
            return;
        }

        const requestGeneration = ++rowsRequestGeneration;
        cancelScheduledPrefetch();
        rowsAbortController = new AbortController();
        rowsInFlight = true;
        lastRowsStartedAt = Date.now();
        showError(workspace, '', false);
        setPageLoading(workspace, true);
        setStatus(workspace, 'Loading more hardware orders.');

        try {
            const payload = await fetchRowsPayload(workspace, {
                page: String(currentPage + 1),
                skipCounts: true,
                origin: window.location.origin,
            }, rowsAbortController.signal);

            if (requestGeneration !== rowsRequestGeneration || !payload) {
                return;
            }

            applyRowsPayload(workspace, tbody, paginationHost, payload, {
                appendRows: true,
                refreshPagination: true,
            });
            workspace.dataset.hardwarePage = String(payload.page ?? (currentPage + 1));
            bindPagination(workspace, loadRows);
            initTooltips(workspace);
            workspace.dispatchEvent(new CustomEvent('hardware:rows-loaded', { bubbles: true, detail: payload }));

            const rendered = visibleHardwareDataRowCount(tbody);
            const matching = Number(payload.unfiltered_total ?? rendered);
            setStatus(workspace, `Loaded ${rendered} of ${matching > 0 ? matching : rendered} hardware orders.`);
        } catch (error) {
            if (error?.name === 'AbortError' || requestGeneration !== rowsRequestGeneration) {
                return;
            }
            showError(workspace, 'More hardware orders could not be loaded. Please retry.', true);
            setStatus(workspace, 'Hardware queue failed to load more orders.');
        } finally {
            if (requestGeneration === rowsRequestGeneration) {
                setPageLoading(workspace, false);
                rowsInFlight = false;
                syncLoadMoreButton(workspace, {
                    unfiltered_total: Number(workspace.dataset.hardwareUnfilteredTotal ?? 0),
                    page: Number(workspace.dataset.hardwarePage ?? 1),
                    last_page: Number(workspace.dataset.hardwareLastPage ?? 1),
                    chunk: { enabled: true, complete: true },
                });
                drainHardwareRowsTrail();
            }
        }
    };

    const loadRows = async ({ page, subsequent = false, searchChanged = false, realtime = false, fromTrail = false } = {}) => {
        if (realtime && (workspace.dataset.hardwareSearch || '').trim() !== '') {
            trailingRealtimeRefresh = false;

            return;
        }

        if (rowsInFlight) {
            if (realtime) {
                trailingRealtimeRefresh = true;
            } else {
                trailingUserLoad = { page, subsequent, searchChanged };
            }

            return;
        }

        if (realtime && !fromTrail && lastRowsStartedAt > 0 && (Date.now() - lastRowsStartedAt) < HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS) {
            trailingRealtimeRefresh = true;
            drainHardwareRowsTrail();

            return;
        }

        syncHardwareSelectionScope(workspace);
        cancelScheduledPrefetch();
        const requestGeneration = ++rowsRequestGeneration;
        const pageNum = String(page ?? workspace.dataset.hardwarePage ?? '1');

        rowsAbortController = new AbortController();
        rowsInFlight = true;
        lastRowsStartedAt = Date.now();
        showError(workspace, '', false);

        // Realtime trails must hit the server. The page cache would turn the
        // single follow-up refresh into a no-op after the in-flight response.
        const cached = !searchChanged && !realtime ? readHardwarePageCache(workspace, pageNum) : null;
        if (cached) {
            applyRowsPayload(workspace, tbody, paginationHost, cached.payload);
            tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
            setPageLoading(workspace, false);
            initTooltips(workspace);
            bindPagination(workspace, loadRows);
        } else if (subsequent) {
            setPageLoading(workspace, true);
            setStatus(workspace, 'Loading next hardware queue page.');
        } else if (searchChanged) {
            tableWrap?.classList.add('dashboard-hardware-table-wrap--loading');
            setStatus(workspace, 'Searching hardware queue.');
        } else if (workspace.dataset.hardwareRowsLoaded !== '1') {
            setStatus(workspace, 'Loading hardware queue rows.');
        }

        try {
            const useChunked = workspace.dataset.hardwareProgressive === '1' && !cached;
            let payload = cached?.payload ?? null;

            if (!payload) {
                payload = useChunked
                    ? await loadChunkedPage(requestGeneration, pageNum)
                    : await fetchRowsPayload(workspace, { page: pageNum, origin: window.location.origin }, rowsAbortController.signal);
            }

            if (requestGeneration !== rowsRequestGeneration || !payload) {
                return;
            }

            if (!cached && !useChunked) {
                tableWrap?.classList.remove('dashboard-hardware-table-wrap--loading');
                applyRowsPayload(workspace, tbody, paginationHost, payload);
            }

            writeHardwarePageCache(workspace, pageNum, payload);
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
            if (cached) {
                setStatus(workspace, 'Showing cached hardware page; refresh failed.');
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
                drainHardwareRowsTrail();
            }
        }
    };

    workspace.querySelector('[data-hardware-rows-retry]')?.addEventListener('click', () => {
        clearHardwarePageCache(workspace);
        delete workspace.dataset.hardwareRowsLoaded;
        void loadRows();
    });

    bindPagination(workspace, loadRows);
    bindDebouncedSearch(workspace, loadRows);
    workspace.addEventListener('click', (event) => {
        const button = event.target.closest?.('[data-hardware-load-more]');
        if (!button || !workspace.contains(button)) {
            return;
        }
        event.preventDefault();
        void loadMore();
    });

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
    rowsRequestGeneration += 1;
    if (realtimeTrailTimer !== null) {
        window.clearTimeout(realtimeTrailTimer);
        realtimeTrailTimer = null;
    }
    rowsAbortController = null;
    cancelScheduledPrefetch();
};