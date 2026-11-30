import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    initHumanInactivityTracking,
    initSessionLifecycle,
    probeSessionStatus,
    resetHumanInactivityForTests,
    resetSessionLifecycleForTests,
    scheduleHumanIdleCheck,
} from '../../resources/js/core/session-lifecycle';
import { updateConnectionIndicator } from '../../resources/js/live-dashboard-reverb';

describe('human inactivity client timer', () => {
    const locationMock = {
        pathname: '/dashboard',
        search: '',
        replace: vi.fn(),
        reload: vi.fn(),
    };

    beforeEach(() => {
        vi.useFakeTimers();
        resetSessionLifecycleForTests();
        resetHumanInactivityForTests();
        vi.stubGlobal(
            'fetch',
            vi.fn(() => Promise.resolve(new Response(JSON.stringify({ authenticated: true }), { status: 200 }))),
        );
        Object.defineProperty(window, 'location', { configurable: true, value: locationMock });
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
        document.body.innerHTML = '';
        document.body.dataset.sessionLifecycle = 'true';
        document.body.dataset.sessionStatusUrl = '/session/status';
        document.body.dataset.humanActivityUrl = '/session/human-activity';
        document.body.dataset.humanInactivityMinutes = '15';
    });

    afterEach(() => {
        resetSessionLifecycleForTests();
        vi.useRealTimers();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('schedules expiry probe at staff fifteen minute boundary', async () => {
        initHumanInactivityTracking();

        fetch.mockResolvedValueOnce(new Response(null, { status: 401 }));

        await vi.advanceTimersByTimeAsync(15 * 60 * 1000);

        expect(fetch).toHaveBeenCalled();
        expect(locationMock.replace).toHaveBeenCalled();
    });

    it('uses sixty minute boundary for super admin dataset', async () => {
        document.body.dataset.humanInactivityMinutes = '60';
        initHumanInactivityTracking();

        fetch.mockResolvedValue(new Response(null, { status: 401 }));

        await vi.advanceTimersByTimeAsync(30 * 60 * 1000);
        expect(locationMock.replace).not.toHaveBeenCalled();

        await vi.advanceTimersByTimeAsync(31 * 60 * 1000);
        expect(locationMock.replace).toHaveBeenCalled();
    });

    it('resets idle deadline on genuine pointer interaction', async () => {
        initHumanInactivityTracking();
        fetch.mockResolvedValue(new Response(JSON.stringify({ recorded: true }), { status: 200 }));

        await vi.advanceTimersByTimeAsync(14 * 60 * 1000);
        document.dispatchEvent(new Event('pointerdown'));
        await vi.advanceTimersByTimeAsync(14 * 60 * 1000);

        expect(locationMock.replace).not.toHaveBeenCalled();
    });

    it('does not reset idle timer from scheduleHumanIdleCheck alone', async () => {
        initHumanInactivityTracking();
        fetch.mockResolvedValue(new Response(null, { status: 401 }));

        await vi.advanceTimersByTimeAsync(14 * 60 * 1000);
        scheduleHumanIdleCheck();
        await vi.advanceTimersByTimeAsync(2 * 60 * 1000);

        expect(locationMock.replace).toHaveBeenCalled();
    });
});

describe('connected dot glow styles', () => {
    beforeEach(() => {
        const style = document.createElement('style');
        style.textContent = `
            @keyframes dashboard-connection-glow-breathe { from { opacity: 1; } to { opacity: 1; } }
            .dashboard-realtime-connection-indicator__dot {
                animation: dashboard-connection-glow-breathe 2.6s ease-in-out infinite;
            }
            @media (prefers-reduced-motion: reduce) {
                .dashboard-realtime-connection-indicator__dot { animation: none; }
            }
        `;
        document.head.appendChild(style);
        document.body.innerHTML = `
            <div class="app-version-footer">
                <span class="app-version-footer__content">
                    <span class="app-version-footer__collapsed-line">
                        <span class="app-version-footer__short">v4.2.3</span>
                    </span>
                    <span class="app-version-footer__expanded-block">
                        <span class="app-version-footer__title-row"></span>
                    </span>
                </span>
            </div>
            <div id="dashboard-page" data-realtime-connection-indicator="1"></div>
        `;
    });

    it('applies breathing animation for connected state only', () => {
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'connected', {});
        const dot = document.querySelector('.dashboard-realtime-connection-indicator__dot');
        expect(getComputedStyle(dot).animationName).not.toBe('none');
    });

    it('keeps warning labels for degraded states', () => {
        const pageRoot = document.getElementById('dashboard-page');
        updateConnectionIndicator(pageRoot, 'connecting', {});
        expect(document.getElementById('dashboard-realtime-connection-indicator')?.title).toBe('Reconnecting...');
        updateConnectionIndicator(pageRoot, 'offline', {});
        expect(document.getElementById('dashboard-realtime-connection-indicator')?.title).toBe('Disconnected');
    });
});