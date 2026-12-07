import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    buildHardwareRowsUrl,
    hardwareLastPage,
    parsePositiveInt,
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
        expect(url.searchParams.get('hw_filter')).toBe('needs_action');
    });

    it('includes search query and resets page param in URL', () => {
        const workspace = buildWorkspace({ hardwareSearch: 'RDE123', hardwarePage: '2' });

        const url = buildHardwareRowsUrl(workspace, { page: '1' });

        expect(url.searchParams.get('q')).toBe('RDE123');
        expect(url.searchParams.get('hw_page')).toBe('1');
    });

    it('calculates mixed progressive last pages', () => {
        expect(hardwareLastPage(45, 10, 40)).toBe(2);
        expect(hardwareLastPage(8, 10, 40)).toBe(1);
        expect(hardwareLastPage(55, 10, 40)).toBe(3);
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
        const workspace = buildWorkspace({ hardwarePage: '2' });
        const url = buildHardwareRowsUrl(workspace, { page: '2' });

        expect(url.searchParams.get('hw_page')).toBe('2');
        expect(url.searchParams.get('hw_progressive')).toBe('1');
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
        resetHardwareRowsFlightForTests();
        document.body.innerHTML = `
            <div data-hardware-workspace
                 data-hardware-defer-rows="1"
                 data-hardware-progressive="1"
                 data-hardware-rows-url="/dashboard/hardware/rows"
                 data-hardware-scope="active"
                 data-hardware-filter="needs_action"
                 data-hardware-page="1"
                 data-hardware-search="">
                <table><tbody id="dashboard-hardware-body"></tbody></table>
                <div data-hardware-pagination-host></div>
            </div>
        `;
        global.fetch = vi.fn(() => new Promise((resolve) => {
            pending.push(resolve);
        }));
    });

    afterEach(async () => {
        const { resetHardwareRowsFlightForTests } = await import('../../resources/js/hardware-dashboard-async');
        resetHardwareRowsFlightForTests();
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
});
