export const SESSION_BROADCAST_CHANNEL = 'radium-session';
export const SESSION_LOGOUT_STORAGE_KEY = 'radium.session.logout.signal';
export const HTTP_AUTH_EXPIRED_EVENT = 'radium:http-auth-expired';
const SESSION_STATUS_PROBE_MIN_INTERVAL_MS = 5000;
const CSRF_RELOAD_GUARD_KEY = 'radium.session.csrf_reload_once';

let broadcastChannel = null;
let logoutRedirectPending = false;
let lastProbeAt = 0;
let probeInFlight = null;
let lifecycleInitialized = false;

const HUMAN_ACTIVITY_DEBOUNCE_MS = 30_000;
const HUMAN_INTERACTION_EVENTS = ['pointerdown', 'keydown', 'touchstart', 'wheel'];

let lastHumanInteractionAt = Date.now();
let lastHumanServerReportAt = 0;
let humanIdleTimerId = null;
let humanTrackingInitialized = false;

const parseHumanInactivityMinutes = () => {
    const parsed = Number.parseInt(document.body?.dataset?.humanInactivityMinutes ?? '', 10);

    return Number.isFinite(parsed) && parsed > 0 ? parsed : 15;
};

const reportHumanActivityToServer = async () => {
    const url = document.body?.dataset?.humanActivityUrl?.trim() ?? '';

    if (url === '') {
        return;
    }

    try {
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            body: JSON.stringify({ source: 'interaction' }),
        });

        const authResult = await handleHttpAuthStatus(response);

        if (authResult.action === 'redirect' || authResult.action === 'reload') {
            return;
        }
    } catch {
        // Ignore transient reporting failures.
    }
};

export const scheduleHumanIdleCheck = (now = Date.now()) => {
    if (humanIdleTimerId !== null) {
        window.clearTimeout(humanIdleTimerId);
        humanIdleTimerId = null;
    }

    if (document.visibilityState !== 'visible') {
        return;
    }

    const timeoutMs = parseHumanInactivityMinutes() * 60_000;
    const elapsed = now - lastHumanInteractionAt;
    const remaining = Math.max(0, timeoutMs - elapsed);

    humanIdleTimerId = window.setTimeout(() => {
        if (document.visibilityState !== 'visible') {
            return;
        }

        void probeSessionStatus().then((response) => {
            if (response?.status === 401) {
                redirectToLogin();
            }
        });
    }, remaining);
};

const onGenuineHumanInteraction = () => {
    const now = Date.now();
    lastHumanInteractionAt = now;
    scheduleHumanIdleCheck(now);

    if (now - lastHumanServerReportAt >= HUMAN_ACTIVITY_DEBOUNCE_MS) {
        lastHumanServerReportAt = now;
        void reportHumanActivityToServer();
    }
};

export const initHumanInactivityTracking = () => {
    if (humanTrackingInitialized || document.body?.dataset?.sessionLifecycle !== 'true') {
        return;
    }

    humanTrackingInitialized = true;
    lastHumanInteractionAt = Date.now();
    scheduleHumanIdleCheck();

    HUMAN_INTERACTION_EVENTS.forEach((eventName) => {
        document.addEventListener(eventName, onGenuineHumanInteraction, { passive: true });
    });

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            scheduleHumanIdleCheck();
        } else if (humanIdleTimerId !== null) {
            window.clearTimeout(humanIdleTimerId);
            humanIdleTimerId = null;
        }
    });
};

export const resetHumanInactivityForTests = () => {
    humanTrackingInitialized = false;
    lastHumanInteractionAt = Date.now();
    lastHumanServerReportAt = 0;

    if (humanIdleTimerId !== null) {
        window.clearTimeout(humanIdleTimerId);
        humanIdleTimerId = null;
    }
};

const canUseSessionStorage = () => {
    try {
        return typeof window !== 'undefined' && typeof window.sessionStorage !== 'undefined';
    } catch {
        return false;
    }
};

const initBroadcastChannel = () => {
    if (typeof BroadcastChannel === 'undefined') {
        return;
    }

    try {
        broadcastChannel = new BroadcastChannel(SESSION_BROADCAST_CHANNEL);
        broadcastChannel.addEventListener('message', (event) => {
            if (event.data?.type === 'logout') {
                redirectToLogin({ broadcast: false });
            }
        });
    } catch {
        broadcastChannel = null;
    }
};

const initStorageFallback = () => {
    window.addEventListener('storage', (event) => {
        if (event.key !== SESSION_LOGOUT_STORAGE_KEY || event.newValue === null) {
            return;
        }

        redirectToLogin({ broadcast: false });

        try {
            window.localStorage.removeItem(SESSION_LOGOUT_STORAGE_KEY);
        } catch {
            // Ignore quota / private mode errors.
        }
    });
};

const ensureBroadcastChannel = () => {
    if (broadcastChannel !== null) {
        return;
    }

    initBroadcastChannel();
};

export const broadcastSessionLogout = () => {
    ensureBroadcastChannel();

    const payload = { type: 'logout', at: Date.now() };

    broadcastChannel?.postMessage(payload);

    try {
        window.localStorage.setItem(SESSION_LOGOUT_STORAGE_KEY, String(payload.at));
        window.localStorage.removeItem(SESSION_LOGOUT_STORAGE_KEY);
    } catch {
        // Ignore storage failures.
    }
};

const normalizePathForAuthLoopCheck = (pathname) => {
    const trimmed = (pathname ?? '/').replace(/\/+$/, '');

    return trimmed === '' ? '/' : trimmed;
};

const emitHttpAuthSessionExpired = () => {
    document.dispatchEvent(new CustomEvent(HTTP_AUTH_EXPIRED_EVENT, { bubbles: true }));
};

export const buildLoginRedirectUrl = ({ includeExpiredNotice = true } = {}) => {
    const pathname = window.location.pathname ?? '/';
    const search = window.location.search ?? '';
    const normalized = normalizePathForAuthLoopCheck(pathname);

    if (normalized === '/login' || normalized === '/logout') {
        return '/login';
    }

    const relativeTarget = `${pathname}${search}`;
    const params = new URLSearchParams();

    params.set('intended', relativeTarget);

    if (includeExpiredNotice) {
        params.set('expired', '1');
    }

    return `/login?${params.toString()}`;
};

export const redirectToLogin = ({ broadcast = true } = {}) => {
    if (logoutRedirectPending) {
        return;
    }

    logoutRedirectPending = true;
    emitHttpAuthSessionExpired();

    if (broadcast) {
        broadcastSessionLogout();
    }

    window.location.replace(buildLoginRedirectUrl());
};

export const isAuthHttpStatus = (status) => status === 401 || status === 419;

export const handleHttpAuthStatus = async (response, { retryAfterCsrf = false } = {}) => {
    if (!response) {
        return { action: 'none' };
    }

    if (response.status === 401) {
        redirectToLogin();

        return { action: 'redirect' };
    }

    if (response.status === 403) {
        return { action: 'forbidden' };
    }

    if (response.status !== 419) {
        return { action: 'none' };
    }

    const statusResponse = await probeSessionStatus();

    if (statusResponse === null) {
        return { action: 'network' };
    }

    if (statusResponse.status === 401) {
        redirectToLogin();

        return { action: 'redirect' };
    }

    if (statusResponse.ok) {
        if (retryAfterCsrf || !canUseSessionStorage()) {
            window.location.reload();

            return { action: 'reload' };
        }

        const alreadyReloaded = window.sessionStorage.getItem(CSRF_RELOAD_GUARD_KEY) === '1';

        if (alreadyReloaded) {
            return { action: 'csrf_stale' };
        }

        window.sessionStorage.setItem(CSRF_RELOAD_GUARD_KEY, '1');
        window.location.reload();

        return { action: 'reload' };
    }

    return { action: 'none' };
};

export const probeSessionStatus = async () => {
    const url = document.body?.dataset?.sessionStatusUrl?.trim() ?? '';

    if (url === '' || document.body?.dataset?.sessionLifecycle !== 'true') {
        return null;
    }

    const now = Date.now();

    if (now - lastProbeAt < SESSION_STATUS_PROBE_MIN_INTERVAL_MS && probeInFlight !== null) {
        return probeInFlight;
    }

    lastProbeAt = now;

    const request = fetch(url, {
        method: 'GET',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (request === undefined || typeof request?.catch !== 'function') {
        probeInFlight = null;

        return null;
    }

    probeInFlight = request.catch(() => null).finally(() => {
        probeInFlight = null;
    });

    return probeInFlight;
};

const runResumeProbe = () => {
    if (document.body?.dataset?.sessionLifecycle !== 'true') {
        return;
    }

    if (document.visibilityState === 'hidden') {
        return;
    }

    void probeSessionStatus().then((response) => {
        if (response === null) {
            return;
        }

        if (response.status === 401) {
            redirectToLogin();
        }
    });
};

const bindLogoutForms = () => {
    document.querySelectorAll('[data-session-logout-form]').forEach((form) => {
        if (!(form instanceof HTMLFormElement) || form.dataset.sessionLogoutBound === 'true') {
            return;
        }

        form.dataset.sessionLogoutBound = 'true';
        form.addEventListener('submit', () => {
            broadcastSessionLogout();
        });
    });
};

export const initSessionLifecycle = () => {
    if (lifecycleInitialized || document.body?.dataset?.sessionLifecycle !== 'true') {
        return;
    }

    lifecycleInitialized = true;
    initBroadcastChannel();
    initStorageFallback();
    bindLogoutForms();
    initHumanInactivityTracking();

    const onResume = () => runResumeProbe();

    document.addEventListener('visibilitychange', onResume);
    window.addEventListener('focus', onResume);
    window.addEventListener('pageshow', (event) => {
        if (document.visibilityState === 'hidden') {
            return;
        }

        if (event.persisted || event.wasDiscarded === true) {
            onResume();

            return;
        }

        onResume();
    });
};

export const resetSessionLifecycleForTests = () => {
    logoutRedirectPending = false;
    lastProbeAt = 0;
    probeInFlight = null;
    lifecycleInitialized = false;
    resetHumanInactivityForTests();
    broadcastChannel?.close?.();
    broadcastChannel = null;
};