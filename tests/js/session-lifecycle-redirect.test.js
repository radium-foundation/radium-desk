import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import {
    buildLoginRedirectUrl,
    initSessionLifecycle,
    probeSessionStatus,
    redirectToLogin,
    resetSessionLifecycleForTests,
} from '../../resources/js/core/session-lifecycle';

const setLocation = ({ pathname, search = '' }) => {
    Object.defineProperty(window, 'location', {
        configurable: true,
        value: {
            pathname,
            search,
            replace: vi.fn(),
        },
    });
};

describe('session-lifecycle login redirect', () => {
    beforeEach(() => {
        resetSessionLifecycleForTests();
        document.body.innerHTML = '';
        document.body.dataset.sessionLifecycle = 'true';
        document.body.dataset.sessionStatusUrl = '/session/status';
        vi.stubGlobal('fetch', vi.fn());
        setLocation({ pathname: '/dashboard', search: '?filter=ready' });
    });

    afterEach(() => {
        resetSessionLifecycleForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('buildLoginRedirectUrl encodes pathname and query', () => {
        expect(buildLoginRedirectUrl()).toBe(
            '/login?intended=%2Fdashboard%3Ffilter%3Dready&expired=1',
        );
    });

    it('buildLoginRedirectUrl excludes login and logout paths', () => {
        setLocation({ pathname: '/login', search: '?foo=1' });
        expect(buildLoginRedirectUrl()).toBe('/login');

        setLocation({ pathname: '/logout/' });
        expect(buildLoginRedirectUrl()).toBe('/login');
    });

    it('redirectToLogin uses relative intended path only', () => {
        redirectToLogin();
        expect(window.location.replace).toHaveBeenCalledWith(
            '/login?intended=%2Fdashboard%3Ffilter%3Dready&expired=1',
        );
    });

    it('redirectToLogin prevents repeated redirects', () => {
        redirectToLogin();
        redirectToLogin();
        expect(window.location.replace).toHaveBeenCalledTimes(1);
    });
});

describe('session-lifecycle pageshow resume probe', () => {
    beforeEach(() => {
        resetSessionLifecycleForTests();
        document.body.innerHTML = '';
        document.body.dataset.sessionLifecycle = 'true';
        document.body.dataset.sessionStatusUrl = '/session/status';
        vi.stubGlobal('fetch', vi.fn().mockResolvedValue(new Response(JSON.stringify({ authenticated: true }), { status: 200 })));
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'visible',
        });
        setLocation({ pathname: '/dashboard' });
    });

    afterEach(() => {
        resetSessionLifecycleForTests();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('probes on persisted pageshow', async () => {
        initSessionLifecycle();
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalled();
        });
    });

    it('probes on non-persisted visible pageshow', async () => {
        initSessionLifecycle();
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: false }));

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalled();
        });
    });

    it('does not probe when hidden on pageshow', async () => {
        Object.defineProperty(document, 'visibilityState', {
            configurable: true,
            get: () => 'hidden',
        });
        initSessionLifecycle();
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));

        await new Promise((resolve) => setTimeout(resolve, 20));
        expect(fetch).not.toHaveBeenCalled();
    });

    it('shares throttle across resume probes', async () => {
        initSessionLifecycle();
        window.dispatchEvent(new PageTransitionEvent('pageshow', { persisted: true }));
        document.dispatchEvent(new Event('visibilitychange'));

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalled();
        });

        const callCount = fetch.mock.calls.length;
        window.dispatchEvent(new Event('focus'));
        await new Promise((resolve) => setTimeout(resolve, 20));
        expect(fetch.mock.calls.length).toBe(callCount);
    });
});