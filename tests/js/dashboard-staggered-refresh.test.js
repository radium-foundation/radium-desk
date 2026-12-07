import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS,
    bindHardwareWorkspaceUpdatedListener,
    createDebouncedHardwareWorkspaceRefresh,
    staggeredRefreshPlan,
} from '../../resources/js/dashboard-staggered-refresh';
import {
    hydrateHardwareTabCounts,
    hydrateKpiDomSnapshot,
    persistKpiDomSnapshot,
} from '../../resources/js/dashboard-last-captured';
import { refreshHardwareWorkspacePreservingOperatorState } from '../../resources/js/hardware-dashboard-async';

const memoryStorage = () => {
    const data = new Map();

    return {
        getItem: (key) => (data.has(key) ? data.get(key) : null),
        setItem: (key, value) => data.set(key, String(value)),
        removeItem: (key) => data.delete(key),
    };
};

describe('staggered dashboard refresh', () => {
    afterEach(() => {
        document.body.innerHTML = '';
    });

    it('waits five seconds before another hardware workspace refresh', () => {
        expect(HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS).toBe(5000);
    });

    it('binds HardwareWorkspaceUpdated once per page', () => {
        const pageRoot = document.createElement('div');
        const events = [];
        const channel = {
            listen: (name, handler) => {
                events.push({ name, handler });
            },
        };

        expect(bindHardwareWorkspaceUpdatedListener(pageRoot, channel, () => {})).toBe(true);
        expect(bindHardwareWorkspaceUpdatedListener(pageRoot, channel, () => {})).toBe(false);
        expect(events).toHaveLength(1);
        expect(events[0].name).toBe('.HardwareWorkspaceUpdated');
    });

    it('refreshes hardware rows before primary KPIs and secondary cards', () => {
        expect(staggeredRefreshPlan({ hasHardwareRows: true })).toEqual([
            'workspace-rows',
            'primary-kpis',
            'secondary-cards',
        ]);
        expect(staggeredRefreshPlan({ hasHardwareRows: false })).toEqual([
            'primary-kpis',
            'secondary-cards',
        ]);
    });

    it('hydrates last-captured KPI numbers from sessionStorage and persists a later paint', () => {
        const storage = memoryStorage();
        storage.setItem('desk.kpi-snapshot.7', JSON.stringify({ open_cases: 42, overdue_cases: 3 }));
        document.body.innerHTML = `
            <div id="dashboard-page" data-user-id="7">
                <div data-kpi-snapshot-key="open_cases" data-kpi-pending="1">—</div>
                <div data-kpi-snapshot-key="overdue_cases" data-kpi-pending="1">—</div>
                <div data-hardware-count-key="needs_action" data-hardware-count-pending="1">…</div>
            </div>
        `;
        storage.setItem('desk.hardware-tab-counts.7', JSON.stringify({ needs_action: 8 }));

        expect(hydrateKpiDomSnapshot(document, storage)).toBe(true);
        expect(hydrateHardwareTabCounts(document, storage)).toBe(true);
        expect(document.querySelector('[data-kpi-snapshot-key="open_cases"]').textContent).toBe('42');
        expect(document.querySelector('[data-kpi-pending]')).toBeNull();
        expect(document.querySelector('[data-hardware-count-key="needs_action"]').textContent).toBe('(8)');

        document.querySelector('[data-kpi-snapshot-key="open_cases"]').textContent = '43';
        expect(persistKpiDomSnapshot(document, storage).open_cases).toBe(43);
    });

    it('debounces HardwareWorkspaceUpdated and keeps an open dialog from replacing rows', async () => {
        const calls = [];
        const scheduler = {
            set: (fn) => {
                calls.push(fn);

                return calls.length;
            },
            clear: vi.fn(),
        };
        const refresh = vi.fn();
        const schedule = createDebouncedHardwareWorkspaceRefresh(refresh, HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS, scheduler);
        schedule();
        schedule();
        expect(scheduler.clear).toHaveBeenCalledTimes(1);
        expect(refresh).not.toHaveBeenCalled();
        calls.at(-1)();
        expect(refresh).toHaveBeenCalledTimes(1);

        document.body.innerHTML = `
            <div class="modal show"></div>
            <div data-hardware-workspace data-hardware-defer-rows="1">
                <input data-hardware-select data-hardware-fulfilment-id="15" checked>
            </div>
        `;
        const workspace = document.querySelector('[data-hardware-workspace]');
        workspace.__loadHardwareRows = vi.fn();

        const result = await refreshHardwareWorkspacePreservingOperatorState(document);

        expect(result.preservedDialog).toBe(true);
        expect(result.selected).toEqual(['15']);
        expect(workspace.__loadHardwareRows).not.toHaveBeenCalled();
    });
});
