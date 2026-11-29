import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { resetSessionLifecycleForTests } from '../../resources/js/core/session-lifecycle';
import { fetchDashboardLiveCount } from '../../resources/js/dashboard-live-counts';

describe('dashboard polling auth handling', () => {
    const locationMock = {
        pathname: '/dashboard',
        search: '',
        replace: vi.fn(),
        reload: vi.fn(),
    };

    beforeEach(() => {
        resetSessionLifecycleForTests();
        vi.clearAllMocks();
        document.body.innerHTML = `
            <div id="dashboard-page" data-live-counts-url="/dashboard/live/counts"></div>
        `;
        vi.stubGlobal('fetch', vi.fn());
        Object.defineProperty(window, 'location', {
            configurable: true,
            value: locationMock,
        });
    });

    afterEach(() => {
        resetSessionLifecycleForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('401 on live count fetch invokes shared auth handling and redirects', async () => {
        fetch.mockResolvedValueOnce(new Response(null, { status: 401 }));

        const pageRoot = document.getElementById('dashboard-page');
        const result = await fetchDashboardLiveCount(pageRoot, 'active_cases');

        expect(locationMock.replace).toHaveBeenCalledWith('/login?intended=%2Fdashboard&expired=1');
        expect(result).toBeNull();
    });

    it('419 on live count fetch triggers shared auth flow', async () => {
        document.body.dataset.sessionLifecycle = 'true';
        document.body.dataset.sessionStatusUrl = '/session/status';

        fetch
            .mockResolvedValueOnce(new Response(null, { status: 419 }))
            .mockResolvedValueOnce(new Response(JSON.stringify({ authenticated: true }), { status: 200 }));

        const pageRoot = document.getElementById('dashboard-page');
        const result = await fetchDashboardLiveCount(pageRoot, 'active_cases');

        expect(locationMock.reload).toHaveBeenCalled();
        expect(result).toBeNull();
    });

    it('403 on live count fetch does not redirect to login', async () => {
        fetch.mockResolvedValueOnce(new Response(null, { status: 403 }));

        const pageRoot = document.getElementById('dashboard-page');

        await expect(fetchDashboardLiveCount(pageRoot, 'active_cases')).rejects.toThrow();
        expect(locationMock.replace).not.toHaveBeenCalled();
    });

    it('network failure on live count fetch does not redirect', async () => {
        fetch.mockRejectedValueOnce(new Error('offline'));

        const pageRoot = document.getElementById('dashboard-page');

        await expect(fetchDashboardLiveCount(pageRoot, 'active_cases')).rejects.toThrow();
        expect(locationMock.replace).not.toHaveBeenCalled();
    });
});