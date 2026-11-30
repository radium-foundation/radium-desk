import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    HTTP_AUTH_EXPIRED_EVENT,
    handleHttpAuthStatus,
    initHumanInactivityTracking,
    resetHumanInactivityForTests,
    resetSessionLifecycleForTests,
} from '../../resources/js/core/session-lifecycle';
import { initHardwareDashboardAsync } from '../../resources/js/hardware-dashboard-async';
import { initDashboardActivityRefresh, resetDashboardActivityRefreshStateForTests } from '../../resources/js/dashboard-activity-refresh';
import { reconcileReadyQueueMembership, resetReadyQueueMembershipReconcileForTests } from '../../resources/js/ready-queue-membership-reconcile';
import {
    isHttpAuthSessionExpired,
    resetHttpAuthSessionExpiredForTests,
    updateConnectionIndicator,
} from '../../resources/js/live-dashboard-reverb';
import { initServiceCasePaginationState } from '../../resources/js/dashboard-service-case-state';

const pollerTick = vi.hoisted(() => vi.fn());

vi.mock('../../resources/js/polling/visibility-aware-poller', () => ({
    createVisibilityAwarePoller: ({ tick }) => {
        pollerTick.mockImplementation(tick);

        return { stop: vi.fn() };
    },
}));

const locationMock = {
    pathname: '/dashboard',
    search: '',
    replace: vi.fn(),
    reload: vi.fn(),
};

describe('P-30-17 client 401 hardening', () => {
    beforeEach(() => {
        resetSessionLifecycleForTests();
        resetHumanInactivityForTests();
        resetReadyQueueMembershipReconcileForTests();
        resetHttpAuthSessionExpiredForTests();
        resetDashboardActivityRefreshStateForTests();
        pollerTick.mockClear();
        vi.stubGlobal('fetch', vi.fn());
        Object.defineProperty(window, 'location', { configurable: true, value: locationMock });
        locationMock.replace.mockClear();
        document.body.innerHTML = '';
        document.body.dataset.sessionLifecycle = 'true';
        document.body.dataset.sessionStatusUrl = '/session/status';
    });

    afterEach(() => {
        resetSessionLifecycleForTests();
        resetHumanInactivityForTests();
        resetHttpAuthSessionExpiredForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    const buildHardwareWorkspace = () => {
        document.body.innerHTML = `
            <div class="dashboard-service-cases-card">
                <span data-shiprocket-balance>—</span>
                <div data-hardware-workspace
                     data-hardware-defer-rows="1"
                     data-hardware-progressive="0"
                     data-hardware-rows-url="/dashboard/hardware/rows"
                     data-hardware-counts-url="/dashboard/hardware/counts"
                     data-hardware-shiprocket-url="/dashboard/hardware/shiprocket-balance"
                     data-hardware-scope="active"
                     data-hardware-filter="needs_action">
                    <div class="dashboard-cases-table-wrap"></div>
                    <tbody id="dashboard-hardware-body"></tbody>
                    <div data-hardware-pagination-host></div>
                </div>
            </div>
        `;
    };

    it('hardware rows 401 uses shared auth handler and does not treat body as JSON', async () => {
        buildHardwareWorkspace();

        fetch.mockResolvedValueOnce(new Response('not-json', { status: 401 }));

        initHardwareDashboardAsync();
        await vi.waitFor(() => expect(locationMock.replace).toHaveBeenCalled());
    });

    it('hardware counts 401 invokes auth handler', async () => {
        buildHardwareWorkspace();
        const authSpy = vi.spyOn(await import('../../resources/js/core/session-lifecycle'), 'handleHttpAuthStatus');
        authSpy.mockImplementation(async (response) => {
            if (response.status === 401) {
                return { action: 'redirect' };
            }

            return { action: 'none' };
        });

        fetch
            .mockResolvedValueOnce(new Response(JSON.stringify({ rows_html: '<tr></tr>', page: 1, last_page: 1, unfiltered_total: 0 }), { status: 200 }))
            .mockResolvedValueOnce(new Response(null, { status: 401 }))
            .mockResolvedValueOnce(new Response(JSON.stringify({ html: '<span>ok</span>' }), { status: 200 }));

        initHardwareDashboardAsync();
        await vi.waitFor(() => expect(fetch).toHaveBeenCalledTimes(2));
        expect(authSpy).toHaveBeenCalled();
    });

    it('shiprocket balance 401 invokes auth handler', async () => {
        buildHardwareWorkspace();
        const authSpy = vi.spyOn(await import('../../resources/js/core/session-lifecycle'), 'handleHttpAuthStatus');
        authSpy.mockResolvedValue({ action: 'none' });

        fetch
            .mockResolvedValueOnce(new Response(JSON.stringify({ rows_html: '<tr></tr>', page: 1, last_page: 1, unfiltered_total: 0 }), { status: 200 }))
            .mockResolvedValueOnce(new Response(JSON.stringify({ scope_counts: {}, filter_counts: {} }), { status: 200 }))
            .mockResolvedValueOnce(new Response(null, { status: 401 }));

        initHardwareDashboardAsync();
        await vi.waitFor(() => expect(fetch.mock.calls.some(([u]) => String(u).includes('shiprocket'))));
        expect(authSpy).toHaveBeenCalled();
    });

    it('human-activity POST 401 redirects once via shared handler', async () => {
        vi.useFakeTimers();
        document.body.dataset.humanActivityUrl = '/session/human-activity';
        document.body.dataset.humanInactivityMinutes = '60';

        fetch.mockResolvedValue(new Response(null, { status: 401 }));

        initHumanInactivityTracking();
        document.dispatchEvent(new Event('pointerdown'));
        await vi.advanceTimersByTimeAsync(30_000);

        expect(fetch).toHaveBeenCalled();
        expect(locationMock.replace).toHaveBeenCalledTimes(1);
        vi.useRealTimers();
    });

    it('ready-queue membership reconcile handles 401 before JSON parse', async () => {
        document.body.innerHTML = `
            <div id="dashboard-page"
                 data-live-url="/dashboard/live"
                 data-live-queue="action_required"
                 data-live-filter="action_required"></div>
            <div class="dashboard-service-cases-card">
                <tbody id="dashboard-service-cases-body"></tbody>
            </div>
        `;
        initServiceCasePaginationState(document);

        fetch.mockResolvedValueOnce(new Response(null, { status: 401 }));

        const pageRoot = document.getElementById('dashboard-page');
        const result = await reconcileReadyQueueMembership(pageRoot, 'test');

        expect(result).toBeNull();
        expect(locationMock.replace).toHaveBeenCalled();
    });

    it('dashboard activity refresh handles 401', async () => {
        document.body.innerHTML = `
            <div id="dashboard-page">
                <div data-dashboard-activity-feed data-activity-refresh-url="/dashboard/activity"></div>
            </div>
        `;

        fetch.mockResolvedValueOnce(new Response(null, { status: 401 }));

        const pageRoot = document.getElementById('dashboard-page');
        initDashboardActivityRefresh(pageRoot);
        await pollerTick();

        expect(locationMock.replace).toHaveBeenCalled();
    });

    it('auth expiry event marks session expired for realtime transport', () => {
        document.body.innerHTML = `
            <div class="app-version-footer">
                <span class="app-version-footer__content">
                    <span class="app-version-footer__collapsed-line">
                        <span class="app-version-footer__short">v4.2.6</span>
                    </span>
                </span>
            </div>
            <div id="dashboard-page" data-realtime-connection-indicator="1"></div>
        `;
        const pageRoot = document.getElementById('dashboard-page');

        updateConnectionIndicator(pageRoot, 'connected', {});
        document.dispatchEvent(new CustomEvent(HTTP_AUTH_EXPIRED_EVENT));
        updateConnectionIndicator(pageRoot, 'offline', { lastDisconnectReason: 'Session expired' });

        const indicator = document.getElementById('dashboard-realtime-connection-indicator');
        expect(indicator?.classList.contains('dashboard-realtime-connection-indicator--connected')).toBe(false);
        expect(indicator?.classList.contains('dashboard-realtime-connection-indicator--disconnected')).toBe(true);
    });

    it('concurrent 401 handling does not multiply login redirects', async () => {
        await Promise.all([
            handleHttpAuthStatus(new Response(null, { status: 401 })),
            handleHttpAuthStatus(new Response(null, { status: 401 })),
        ]);

        expect(locationMock.replace).toHaveBeenCalledTimes(1);
    });
});