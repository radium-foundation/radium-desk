import { refreshDashboard } from './live-dashboard';

/**
 * Hardware workspace SSR omits service-case KPIs; load authoritative strip via kpis_only.
 */
export const initHardwareDashboardKpiStrip = (pageRoot = document, { defer = false } = {}) => {
    if (pageRoot.dataset.hardwareKpiRefresh !== '1') {
        return null;
    }

    const refresh = () => refreshDashboard(pageRoot, 'hardware-kpi-initial', { kpisOnly: true });

    if (!defer) {
        void refresh();
    }

    return refresh;
};