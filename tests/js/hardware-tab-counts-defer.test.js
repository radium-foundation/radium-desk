import { afterEach, describe, expect, it, vi } from 'vitest';
import { hydrateHardwareTabCounts } from '../../resources/js/dashboard-last-captured';
import {
    HARDWARE_TAB_COUNTS_STAGGER_MS,
    deferHardwareTabCountsRefresh,
} from '../../resources/js/hardware-dashboard-async';

describe('hardware tab counts', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        vi.useRealTimers();
    });

    it('hydrates sessionStorage immediately and waits for rows and KPIs before refreshing counts', async () => {
        const storage = {
            getItem: () => JSON.stringify({ needs_action: 228, active: 1695 }),
        };
        document.body.innerHTML = `
            <div id="dashboard-page" data-user-id="7">
                <span data-hardware-count-key="needs_action" data-hardware-count-pending="1">…</span>
                <span data-hardware-count-key="active" data-hardware-count-pending="1">…</span>
            </div>
        `;

        expect(hydrateHardwareTabCounts(document, storage)).toBe(true);
        expect(document.querySelector('[data-hardware-count-key="needs_action"]').textContent).toBe('(228)');
        expect(document.querySelector('[data-hardware-count-key="active"]').textContent).toBe('(1,695)');
        expect(document.querySelector('[data-hardware-count-pending]')).toBeNull();

        const calls = [];
        let resolveRows;
        let resolveKpis;
        const pending = deferHardwareTabCountsRefresh(
            () => calls.push('counts'),
            new Promise((resolve) => {
                resolveRows = resolve;
            }),
            new Promise((resolve) => {
                resolveKpis = resolve;
            }),
        );

        resolveRows();
        await Promise.resolve();
        expect(calls).toEqual([]);

        resolveKpis();
        await pending;
        expect(calls).toEqual(['counts']);
    });

    it('starts the counts refresh after the stagger when KPIs never signal', async () => {
        vi.useFakeTimers();
        let refreshed = false;
        const pending = deferHardwareTabCountsRefresh(
            () => {
                refreshed = true;
            },
            Promise.resolve(),
            new Promise(() => {}),
            HARDWARE_TAB_COUNTS_STAGGER_MS,
        );

        await vi.advanceTimersByTimeAsync(HARDWARE_TAB_COUNTS_STAGGER_MS - 1);
        expect(refreshed).toBe(false);

        await vi.advanceTimersByTimeAsync(1);
        await pending;
        expect(refreshed).toBe(true);
        expect(HARDWARE_TAB_COUNTS_STAGGER_MS).toBe(2500);
    });
});
