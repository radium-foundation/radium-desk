import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    HARDWARE_PER_PAGE_STORAGE_KEY,
    buildHardwareRowsUrl,
    hardwareLastPage,
    parsePositiveInt,
    resolveHardwarePerPage,
    shouldAcceptRowsResponse,
} from '../../resources/js/hardware-dashboard-progressive';

const buildWorkspace = (overrides = {}) => {
    const element = document.createElement('div');
    element.dataset.hardwareRowsUrl = '/dashboard/hardware/rows';
    element.dataset.hardwareScope = 'active';
    element.dataset.hardwareFilter = 'needs_action';
    element.dataset.hardwarePage = '1';
    element.dataset.hardwareProgressive = '1';
    element.dataset.hardwareSearch = '';
    Object.assign(element.dataset, overrides);

    return element;
};

describe('hardware dashboard progressive helpers', () => {
    it('parses positive integers with fallback', () => {
        expect(parsePositiveInt('10', 40)).toBe(10);
        expect(parsePositiveInt('0', 40)).toBe(40);
        expect(parsePositiveInt('abc', 7)).toBe(7);
    });

    it('builds first-page progressive rows URL with ten-row semantics', () => {
        const workspace = buildWorkspace();

        const url = buildHardwareRowsUrl(workspace, { page: '1' });

        expect(url.searchParams.get('hw_progressive')).toBe('1');
        expect(url.searchParams.get('hw_page')).toBe('1');
        expect(url.searchParams.get('hw_per_page')).toBe('25');
        expect(url.searchParams.get('hw_filter')).toBe('needs_action');
    });

    it('includes search query and resets page param in URL', () => {
        const workspace = buildWorkspace({ hardwareSearch: 'RDE123', hardwarePage: '2' });

        const url = buildHardwareRowsUrl(workspace, { page: '1' });

        expect(url.searchParams.get('q')).toBe('RDE123');
        expect(url.searchParams.get('hw_page')).toBe('1');
    });

    it('calculates last pages from the selected page size', () => {
        expect(hardwareLastPage(63, 25)).toBe(3);
        expect(hardwareLastPage(8, 25)).toBe(1);
        expect(hardwareLastPage(100, 50)).toBe(2);
        expect(resolveHardwarePerPage('500', 25)).toBe(25);
        expect(resolveHardwarePerPage('100', 25)).toBe(100);
    });

    it('rejects stale async responses by generation', () => {
        expect(shouldAcceptRowsResponse(2, 2)).toBe(true);
        expect(shouldAcceptRowsResponse(1, 2)).toBe(false);
    });
});

describe('hardware dashboard async search debounce contract', () => {
    beforeEach(() => {
        vi.useFakeTimers();
    });

    afterEach(() => {
        vi.useRealTimers();
    });

    it('debounces search scheduling before firing load', () => {
        const calls = [];
        const debounceMs = 300;
        let timer = null;

        const schedule = (value) => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                calls.push(value);
            }, debounceMs);
        };

        schedule('a');
        schedule('ab');
        vi.advanceTimersByTime(299);
        expect(calls).toEqual([]);
        vi.advanceTimersByTime(1);
        expect(calls).toEqual(['ab']);
    });
});

describe('hardware dashboard pagination transitions', () => {
    it('builds page-two URL while keeping progressive flag', () => {
        const workspace = buildWorkspace({ hardwarePage: '2', hardwarePerPage: '50' });
        const url = buildHardwareRowsUrl(workspace, { page: '2' });

        expect(url.searchParams.get('hw_page')).toBe('2');
        expect(url.searchParams.get('hw_progressive')).toBe('1');
        expect(url.searchParams.get('hw_per_page')).toBe('50');
    });

    it('adds chunk and skip-count params when requested', () => {
        const workspace = buildWorkspace();
        const url = buildHardwareRowsUrl(workspace, {
            page: '1',
            chunkOffset: 4,
            chunkLimit: 3,
            skipCounts: true,
        });

        expect(url.searchParams.get('hw_chunk_offset')).toBe('4');
        expect(url.searchParams.get('hw_chunk_limit')).toBe('3');
        expect(url.searchParams.get('hw_skip_counts')).toBe('1');
    });
});

describe('hardware dashboard page cache', () => {
    it('stores and returns cached page payloads', async () => {
        const {
            readHardwarePageCache,
            resetHardwarePageCacheForTests,
            writeHardwarePageCache,
        } = await import('../../resources/js/hardware-dashboard-page-cache');

        resetHardwarePageCacheForTests();
        const workspace = buildWorkspace({ hardwarePage: '2', hardwarePageCacheMax: '3' });
        writeHardwarePageCache(workspace, '2', { rows_html: '<tr id="cached"></tr>', pagination_html: '' });

        const cached = readHardwarePageCache(workspace, '2');
        expect(cached?.rowsHtml).toContain('cached');
    });
});

describe('hardware rows single-flight refresh', () => {
    const payload = {
        rows_html: '<tr data-hardware-order></tr>',
        pagination_html: '',
        page: 1,
        last_page: 1,
        unfiltered_total: 1,
        scope_counts: {},
        filter_counts: {},
        chunk: { enabled: true, complete: true },
    };

    const jsonResponse = () => ({
        ok: true,
        status: 200,
        json: async () => payload,
    });

    let pending = [];

    const rowsFetches = () => global.fetch.mock.calls.filter(([url]) => String(url).includes('/dashboard/hardware/rows')).length;

    beforeEach(async () => {
        vi.useFakeTimers();
        pending = [];
        const { resetHardwareRowsFlightForTests } = await import('../../resources/js/hardware-dashboard-async');
        const { resetHardwarePageCacheForTests } = await import('../../resources/js/hardware-dashboard-page-cache');
        resetHardwareRowsFlightForTests();
        resetHardwarePageCacheForTests();
        window.localStorage.clear();
        window.history.replaceState({}, '', '/dashboard?workspace=hardware');
        document.body.innerHTML = `
            <div class="dashboard-service-cases-card">
                <div class="dashboard-hardware-nav">
                    <div role="tablist">
                        <a class="dashboard-case-filter-chip is-active"
                           aria-selected="true"
                           href="/dashboard?workspace=hardware&amp;hw_scope=active&amp;hw_filter=needs_action">Needs Action</a>
                        <a class="dashboard-case-filter-chip"
                           aria-selected="false"
                           href="/dashboard?workspace=hardware&amp;hw_scope=active&amp;hw_filter=all">All</a>
                    </div>
                </div>
                <form data-hardware-quick-filter>
                    <input data-hardware-quick-filter-input value="">
                </form>
                <div data-hardware-workspace
                     data-hardware-defer-rows="1"
                     data-hardware-progressive="1"
                     data-hardware-rows-url="/dashboard/hardware/rows"
                     data-hardware-scope="active"
                     data-hardware-filter="needs_action"
                     data-hardware-page="1"
                     data-hardware-search="">
                    <div data-hardware-rows-error class="d-none" hidden>
                        <p data-hardware-rows-error-text></p>
                    </div>
                    <div class="dashboard-cases-table-wrap">
                        <table><tbody id="dashboard-hardware-body"></tbody></table>
                    </div>
                    <div data-hardware-pagination-host></div>
                </div>
            </div>
        `;
        global.fetch = vi.fn(() => new Promise((resolve) => {
            pending.push(resolve);
        }));
    });

    afterEach(async () => {
        const { resetHardwareRowsFlightForTests } = await import('../../resources/js/hardware-dashboard-async');
        const { resetHardwarePageCacheForTests } = await import('../../resources/js/hardware-dashboard-page-cache');
        resetHardwareRowsFlightForTests();
        resetHardwarePageCacheForTests();
        pending.splice(0).forEach((resolve) => resolve(jsonResponse()));
        await vi.advanceTimersByTimeAsync(0);
        resetHardwareRowsFlightForTests();
        document.body.innerHTML = '';
        vi.useRealTimers();
    });

    const settleInFlight = async () => {
        const resolve = pending.shift();
        if (typeof resolve === 'function') {
            resolve(jsonResponse());
        }
        await vi.advanceTimersByTimeAsync(0);
    };

    it('keeps one rows request in flight and runs a single trailing refresh after the cooldown', async () => {
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        expect(rowsFetches()).toBe(1);

        const workspace = document.querySelector('[data-hardware-workspace]');
        await workspace.__loadHardwareRows({ realtime: true });
        await workspace.__loadHardwareRows({ realtime: true });
        initHardwareDashboardAsync(document);
        expect(rowsFetches()).toBe(1);

        await settleInFlight();
        expect(rowsFetches()).toBe(1);
        await vi.advanceTimersByTimeAsync(4999);
        expect(rowsFetches()).toBe(1);
        await vi.advanceTimersByTimeAsync(5);
        expect(rowsFetches()).toBe(2);
    });

    it('does not abort an in-flight hardware rows request when a duplicate realtime refresh arrives', async () => {
        const abortSpy = vi.spyOn(AbortController.prototype, 'abort');
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);

        const signal = global.fetch.mock.calls[0][1].signal;
        const workspace = document.querySelector('[data-hardware-workspace]');
        await workspace.__loadHardwareRows({
            realtime: true,
            page: '1',
        });
        await workspace.__loadHardwareRows({
            realtime: true,
            page: '1',
        });

        expect(signal.aborted).toBe(false);
        expect(abortSpy).not.toHaveBeenCalled();
        expect(rowsFetches()).toBe(1);
        abortSpy.mockRestore();
    });

    it('does not replace loaded hardware rows with grey skeletons on a background refresh', async () => {
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        await settleInFlight();

        const tbody = document.querySelector('#dashboard-hardware-body');
        const tableWrap = document.querySelector('.dashboard-cases-table-wrap');
        expect(tbody.innerHTML).toContain('data-hardware-order');
        expect(tbody.querySelector('.dashboard-hardware-skeleton-row')).toBeNull();

        const workspace = document.querySelector('[data-hardware-workspace]');
        const loadedHtml = tbody.innerHTML;
        await workspace.__loadHardwareRows({ realtime: true });
        expect(tbody.innerHTML).toBe(loadedHtml);
        expect(tableWrap.classList.contains('dashboard-hardware-table-wrap--loading')).toBe(false);

        await vi.advanceTimersByTimeAsync(5000);
        expect(rowsFetches()).toBe(2);
        expect(tbody.innerHTML).toBe(loadedHtml);
        expect(tbody.querySelector('.dashboard-hardware-skeleton-row')).toBeNull();
        expect(tableWrap.classList.contains('dashboard-hardware-table-wrap--loading')).toBe(false);

        const resolve = pending.shift();
        resolve({
            ok: true,
            status: 200,
            json: async () => ({
                ...payload,
                rows_html: '<tr class="dashboard-hardware-skeleton-row" aria-hidden="true"><td><span class="dashboard-hardware-skeleton-row__bar"></span></td></tr>',
            }),
        });
        await vi.advanceTimersByTimeAsync(0);

        expect(tbody.querySelector('.dashboard-hardware-skeleton-row')).toBeNull();
        expect(tbody.innerHTML).toContain('data-hardware-order');
        expect(tableWrap.classList.contains('dashboard-hardware-table-wrap--loading')).toBe(false);
    });

    it('does not reload rows for realtime events while a search is active', async () => {
        const { initHardwareDashboardAsync, refreshHardwareWorkspacePreservingOperatorState } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        await settleInFlight();

        const workspace = document.querySelector('[data-hardware-workspace]');
        workspace.dataset.hardwareSearch = 'RDP151';
        const before = rowsFetches();
        const result = await refreshHardwareWorkspacePreservingOperatorState(document);
        await vi.advanceTimersByTimeAsync(5000);

        expect(result.pausedForSearch).toBe(true);
        expect(result.refreshed).toBe(false);
        expect(rowsFetches()).toBe(before);
    });

    const rowsUrl = (callIndex) => new URL(String(global.fetch.mock.calls[callIndex][0]), 'https://desk.example');

    it('keeps the latest typed search when a rows request is already in flight', async () => {
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        expect(rowsFetches()).toBe(1);

        const input = document.querySelector('[data-hardware-quick-filter-input]');
        input.value = 'RDP18';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        input.value = 'RDP184';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        expect(rowsFetches()).toBe(1);

        await settleInFlight();
        expect(rowsFetches()).toBe(2);
        expect(rowsUrl(1).searchParams.get('q')).toBe('RDP184');
        expect(document.querySelector('[data-hardware-rows-error]').hidden).toBe(true);
    });

    it('fires the latest filter with the typed search after the in-flight request', async () => {
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);

        const input = document.querySelector('[data-hardware-quick-filter-input]');
        input.value = 'RDP184';
        input.dispatchEvent(new Event('input', { bubbles: true }));
        document.querySelector('a[href*="hw_filter=all"]').click();
        expect(rowsFetches()).toBe(1);

        await settleInFlight();
        expect(rowsFetches()).toBe(2);
        expect(rowsUrl(1).searchParams.get('q')).toBe('RDP184');
        expect(rowsUrl(1).searchParams.get('hw_filter')).toBe('all');
        expect(rowsUrl(1).searchParams.get('hw_per_page')).toBe('25');
        expect(rowsUrl(1).searchParams.get('hw_page')).toBe('1');
        expect(document.querySelector('a[href*="hw_filter=all"]').classList.contains('is-active')).toBe(true);
    });

    it('retries HTTP 429 once before showing the hardware rows banner', async () => {
        let calls = 0;
        global.fetch = vi.fn(async () => {
            calls += 1;
            if (calls === 1) {
                return {
                    ok: false,
                    status: 429,
                    headers: { get: (name) => (name === 'Retry-After' ? '5' : null) },
                    json: async () => ({}),
                };
            }

            return {
                ...jsonResponse(),
                headers: { get: () => null },
            };
        });

        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        await vi.advanceTimersByTimeAsync(999);
        expect(calls).toBe(1);

        await vi.advanceTimersByTimeAsync(1);
        expect(calls).toBe(2);
        const error = document.querySelector('[data-hardware-rows-error]');
        expect(error.hidden).toBe(true);
        expect(error.classList.contains('d-none')).toBe(true);
        expect(document.querySelector('#dashboard-hardware-body').innerHTML).toContain('data-hardware-order');
    });

    it('shows the rows banner only after a second HTTP 429', async () => {
        global.fetch = vi.fn(async () => ({
            ok: false,
            status: 429,
            headers: { get: (name) => (name === 'Retry-After' ? '1' : null) },
            json: async () => ({}),
        }));

        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        await vi.advanceTimersByTimeAsync(1000);

        expect(global.fetch).toHaveBeenCalledTimes(2);
        const error = document.querySelector('[data-hardware-rows-error]');
        expect(error.hidden).toBe(false);
        expect(error.textContent).toContain('Hardware queue rows could not be loaded. Please retry.');
    });

    it('persists 25/50/100, resets to page 1, and updates the footer', async () => {
        document.querySelector('.dashboard-hardware-nav').insertAdjacentHTML('beforeend', `
            <div class="dropdown dashboard-hardware-per-page" data-hardware-per-page-control>
                <button type="button" data-hardware-per-page-toggle><span data-hardware-per-page-label>25</span> ▾</button>
                <button type="button" data-hardware-per-page-option="25">25 / page</button>
                <button type="button" data-hardware-per-page-option="50">50 / page</button>
                <button type="button" data-hardware-per-page-option="100">100 / page</button>
            </div>
        `);
        window.localStorage.setItem(HARDWARE_PER_PAGE_STORAGE_KEY, '100');

        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        expect(rowsFetches()).toBe(1);
        expect(rowsUrl(0).searchParams.get('hw_per_page')).toBe('100');
        expect(rowsUrl(0).searchParams.get('hw_page')).toBe('1');
        expect(rowsUrl(0).searchParams.get('hw_chunk_limit')).toBeNull();
        await settleInFlight();

        const workspace = document.querySelector('[data-hardware-workspace]');
        workspace.dataset.hardwarePage = '2';
        document.querySelector('[data-hardware-per-page-option="50"]').click();

        expect(workspace.dataset.hardwarePage).toBe('1');
        expect(workspace.dataset.hardwarePerPage).toBe('50');
        expect(window.localStorage.getItem(HARDWARE_PER_PAGE_STORAGE_KEY)).toBe('50');
        expect(rowsFetches()).toBe(2);
        expect(rowsUrl(1).searchParams.get('hw_per_page')).toBe('50');
        expect(rowsUrl(1).searchParams.get('hw_page')).toBe('1');
        expect(new URL(window.location.href).searchParams.get('hw_per_page')).toBe('50');
        expect(new URL(window.location.href).searchParams.get('hw_page')).toBeNull();

        const resolve = pending.shift();
        resolve({
            ok: true,
            status: 200,
            json: async () => ({
                ...payload,
                per_page: 50,
                page: 1,
                last_page: 2,
                unfiltered_total: 80,
                pagination_html: '<nav data-hardware-pagination><p data-hardware-pagination-summary>Showing 1–50 of 80</p><a data-hardware-pagination-link data-hardware-page-target="2">Next ›</a></nav>',
            }),
        });
        await vi.advanceTimersByTimeAsync(0);

        expect(document.querySelector('[data-hardware-pagination-summary]').textContent).toBe('Showing 1–50 of 80');
        expect(document.querySelector('[data-hardware-per-page-label]').textContent).toBe('50');
        expect(document.querySelector('[data-hardware-per-page-option="50"]').classList.contains('is-active')).toBe(true);
        expect(document.querySelector('[data-hardware-per-page-option="50"]').textContent).toContain('✓');
        expect(document.querySelector('[data-hardware-load-more]')).toBeNull();
    });

    it('does not fetch another page when a leftover load more button is clicked', async () => {
        document.querySelector('[data-hardware-pagination-host]').innerHTML = '<button type="button" data-hardware-load-more>Load more</button>';
        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        const before = rowsFetches();

        document.querySelector('[data-hardware-load-more]').click();

        expect(rowsFetches()).toBe(before);
        await settleInFlight();
        expect(rowsFetches()).toBe(before);
    });

    it('keeps SR on the wallet pill and updates the merged shipping dropdown', async () => {
        const nav = document.querySelector('.dashboard-hardware-nav [role="tablist"]');
        nav.insertAdjacentHTML('beforeend', `
            <div data-shiprocket-balance>
                <span class="dashboard-shiprocket-balance__brand">Shiprocket</span>
            </div>
            <div data-hardware-lifecycle>
                <button type="button" data-hardware-lifecycle-toggle class="dashboard-case-filter-chip dashboard-case-filter-chip--warning" aria-selected="false">
                    <span data-hardware-lifecycle-label>Shipping</span>
                    <span data-hardware-lifecycle-count data-hardware-filter-count="shipping" data-hardware-count-key="shipping">(0)</span>
                </button>
                <a data-hardware-lifecycle-option="ready_for_pickup" href="/dashboard?workspace=hardware&amp;hw_scope=active&amp;hw_filter=ready_for_pickup">
                    <span>Pickup</span>
                    <span data-hardware-filter-count="ready_for_pickup">(0)</span>
                </a>
                <a data-hardware-lifecycle-option="shipping" href="/dashboard?workspace=hardware&amp;hw_scope=active&amp;hw_filter=shipping">
                    <span>Shipping</span>
                    <span data-hardware-filter-count="shipping">(0)</span>
                </a>
                <a data-hardware-lifecycle-option="completed" href="/dashboard?workspace=hardware&amp;hw_scope=shipped&amp;hw_filter=completed">
                    <span>Completed</span>
                    <span data-hardware-filter-count="completed">(0)</span>
                </a>
            </div>
        `);
        const workspace = document.querySelector('[data-hardware-workspace]');
        workspace.dataset.hardwareShiprocketUrl = '/dashboard/hardware/shiprocket-balance';

        global.fetch = vi.fn(async (url) => {
            if (String(url).includes('shiprocket-balance')) {
                return {
                    ok: true,
                    status: 200,
                    json: async () => ({
                        html: '<div data-shiprocket-balance title="Checked just now" aria-label="Shiprocket balance ₹2,245.07"><span class="dashboard-shiprocket-balance__brand">Shiprocket</span><span class="dashboard-shiprocket-balance__value">₹2,245.07</span></div>',
                    }),
                };
            }

            return {
                ok: true,
                status: 200,
                json: async () => ({
                    ...payload,
                    filter_counts: {
                        needs_action: 3,
                        ready_for_pickup: 4,
                        shipping: 61,
                        completed: 12,
                    },
                    scope_counts: { active: 80 },
                }),
            };
        });

        const { initHardwareDashboardAsync } = await import('../../resources/js/hardware-dashboard-async');
        initHardwareDashboardAsync(document);
        await vi.advanceTimersByTimeAsync(0);
        await Promise.resolve();

        const balance = document.querySelector('[data-shiprocket-balance]');
        expect(balance.querySelector('.dashboard-shiprocket-balance__brand').textContent).toBe('SR');
        expect(balance.getAttribute('title')).toBe('Shiprocket wallet balance');
        expect(balance.getAttribute('aria-label')).toBe('Shiprocket wallet balance');
        expect(balance.textContent).toContain('₹2,245.07');
        expect(document.querySelector('[data-hardware-lifecycle-option="shipping"] [data-hardware-filter-count]').textContent).toBe('(61)');
        expect(document.querySelector('[data-hardware-lifecycle-option="ready_for_pickup"] [data-hardware-filter-count]').textContent).toBe('(4)');
        expect(document.querySelector('[data-hardware-lifecycle-option="completed"] [data-hardware-filter-count]').textContent).toBe('(12)');

        document.querySelector('[data-hardware-lifecycle-option="ready_for_pickup"]').click();
        expect(document.querySelector('[data-hardware-lifecycle-label]').textContent).toBe('Pickup');
        expect(document.querySelector('[data-hardware-lifecycle-toggle]').classList.contains('is-active')).toBe(true);
        expect(document.querySelector('[data-hardware-lifecycle-count]').textContent).toBe('(4)');
        expect(document.querySelector('[data-hardware-lifecycle-count]').getAttribute('data-hardware-filter-count')).toBe('ready_for_pickup');
        expect(document.querySelector('[data-hardware-lifecycle-option="ready_for_pickup"]').getAttribute('aria-current')).toBe('page');
        expect(document.querySelector('a[href*="hw_filter=needs_action"]').classList.contains('is-active')).toBe(false);

        workspace.dataset.hardwareFilter = 'shipping';
        workspace.dataset.hardwareScope = 'active';
        document.querySelector('[data-hardware-lifecycle-option="shipping"]').click();
        await vi.advanceTimersByTimeAsync(0);
        await Promise.resolve();
        expect(document.querySelector('[data-hardware-lifecycle-label]').textContent).toBe('Shipping');
        expect(document.querySelector('[data-hardware-lifecycle-toggle]').classList.contains('is-active')).toBe(true);
        expect(workspace.dataset.hardwareFilter).toBe('shipping');
        const rowsCalls = global.fetch.mock.calls.filter(([url]) => String(url).includes('/dashboard/hardware/rows'));
        const lastRowsUrl = new URL(String(rowsCalls.at(-1)[0]), 'https://desk.example');
        expect(lastRowsUrl.searchParams.get('hw_filter')).toBe('shipping');
    });
});
