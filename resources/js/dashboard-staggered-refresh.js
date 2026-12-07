import { initHardwareDashboardKpiStrip } from './hardware-dashboard-kpi';
import { initHardwareStuckSummaryAsync } from './hardware-stuck-summary-async';

export const HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS = 5000;

export const bindHardwareWorkspaceUpdatedListener = (pageRoot, channel, onUpdated) => {
    if (!pageRoot || pageRoot.dataset.hardwareWorkspaceRefreshBound === '1') {
        return false;
    }

    if (typeof channel?.listen !== 'function') {
        return false;
    }

    pageRoot.dataset.hardwareWorkspaceRefreshBound = '1';
    channel.listen('.HardwareWorkspaceUpdated', onUpdated);

    return true;
};

export const clearHardwareWorkspaceRefreshBinding = (pageRoot) => {
    if (pageRoot?.dataset) {
        delete pageRoot.dataset.hardwareWorkspaceRefreshBound;
    }
};

export const staggeredRefreshPlan = ({ hasHardwareRows = false } = {}) => (
    hasHardwareRows
        ? ['workspace-rows', 'primary-kpis', 'secondary-cards']
        : ['primary-kpis', 'secondary-cards']
);

export const createDebouncedHardwareWorkspaceRefresh = (
    refresh,
    wait = HARDWARE_WORKSPACE_REFRESH_DEBOUNCE_MS,
    scheduler = { set: (fn, ms) => setTimeout(fn, ms), clear: (id) => clearTimeout(id) },
) => {
    let timer = null;

    return () => {
        if (timer !== null) {
            scheduler.clear(timer);
        }
        timer = scheduler.set(() => {
            timer = null;
            refresh();
        }, wait);
    };
};

const wait = (ms) => new Promise((resolve) => {
    window.setTimeout(resolve, ms);
});

const waitForHardwareRows = (workspace) => new Promise((resolve) => {
    const timer = window.setTimeout(resolve, 8000);
    workspace.addEventListener('hardware:rows-loaded', () => {
        window.clearTimeout(timer);
        resolve();
    }, { once: true });
});

export const beginStaggeredDashboardRefresh = (pageRoot = document) => {
    const indicator = pageRoot.querySelector?.('[data-dashboard-refresh-indicator]');
    const hardware = pageRoot.querySelector?.('[data-hardware-workspace][data-hardware-defer-rows="1"]');
    const refreshKpis = initHardwareDashboardKpiStrip(pageRoot, { defer: true });
    const refreshSecondary = initHardwareStuckSummaryAsync(pageRoot, { deferInitial: true });
    const plan = staggeredRefreshPlan({ hasHardwareRows: Boolean(hardware) });

    if (!refreshKpis && !refreshSecondary && !hardware) {
        return Promise.resolve(plan);
    }

    if (indicator) {
        indicator.hidden = false;
    }

    const sequence = (hardware ? waitForHardwareRows(hardware) : Promise.resolve())
        .then(async () => {
            if (refreshKpis) {
                await refreshKpis();

                return;
            }

            await wait(200);
            await refreshSecondary?.();
        })
        .finally(() => {
            pageRoot.dispatchEvent?.(new CustomEvent('dashboard:primary-kpis-loaded'));
        });

    return sequence.finally(() => {
        if (indicator) {
            indicator.hidden = true;
        }
    }).then(() => plan);
};
