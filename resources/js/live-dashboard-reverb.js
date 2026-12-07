import Echo from 'laravel-echo';
import Pusher from 'pusher-js';
import { HTTP_AUTH_EXPIRED_EVENT, handleHttpAuthStatus } from './core/session-lifecycle';
import {
    animateNotificationBell,
    bindNotificationDropdownSession,
    replaceNotificationBell,
    showBrowserNotification,
    updateUnreadBadge,
} from './live-notifications';
import {
    applyKpis,
    applyPartialDashboardUpdate,
    configureLiveDashboard,
} from './live-dashboard';
import {
    destroyPolling,
    startFastPolling,
    startHeartbeatPolling,
    stopPolling,
} from './live-dashboard-polling';
import { buildDashboardLiveQuery } from './dashboard-live-query';
import { isDashboardSearchActive } from './dashboard-search-mode';
import { isDashboardQuickFilterActive } from './dashboard-service-case-state';
import { getWorkspaceSession } from './workspace/session';
import { maybeShowIncomingCallCardFromNotification } from './incoming-call-bridge';
import { maybeHandleIncomingCallInteraction } from './incoming-call-interaction';
import { bindOperatorAlertsChannel } from './operator-alerts';
import { bindRealtimeNotificationsChannel } from './realtime-notifications';
import {
    cancelHybridKpiReconcile,
    scheduleHybridKpiReconcile,
} from './hybrid-kpi-reconcile';
import {
    cancelReadyQueueRowReconcile,
    notifyReadyQueueRowMutated,
    scheduleReadyQueueRowReconcile,
} from './ready-queue-row-reconcile';
import {
    applyReadyQueueCountDelta,
    commitReadyQueueListActionDelta,
    resolveReadyQueueCountDeltaFromHybrid,
    resolveReadyQueueCountDeltaFromListAction,
} from './ready-queue-count-delta';
import { setRealtimeTransportConnected } from './realtime-transport-status';
import { applyHardwareStuckOrdersRealtimePayload } from './hardware-stuck-summary-async';
import { refreshHardwareWorkspacePreservingOperatorState } from './hardware-dashboard-async';
import {
    bindHardwareWorkspaceUpdatedListener,
    clearHardwareWorkspaceRefreshBinding,
    createDebouncedHardwareWorkspaceRefresh,
} from './dashboard-staggered-refresh';

const SERVICE_CASE_EVENTS = [
    'ServiceCaseCreated',
    'TransactionAssigned',
    'ServiceCaseRemarked',
    'ServiceCaseResolved',
    'ServiceCaseClosed',
    'SlaStatusChanged',
];

const resolveListAction = (pageRoot, payload) => {
    const activeQueue = pageRoot.dataset.liveQueue ?? pageRoot.dataset.liveFilter ?? 'action_required';

    return payload.list_actions?.[activeQueue] ?? 'ignore';
};

const normalizeIncidentIds = (payload) => {
    const rawIds = Array.isArray(payload?.incident_ids)
        ? payload.incident_ids
        : (payload?.incident_id !== undefined ? [payload.incident_id] : []);

    return rawIds
        .map((id) => Number(id))
        .filter((id) => Number.isFinite(id) && id > 0);
};

const fetchLiveRowsForIncidents = async (pageRoot, incidentIds) => {
    const rowsUrl = pageRoot.dataset.liveRowsUrl;

    if (!rowsUrl || incidentIds.length === 0) {
        return {
            rows: [],
            remove_incident_ids: [],
        };
    }

    const query = buildDashboardLiveQuery(pageRoot);
    incidentIds.forEach((id) => {
        query.append('ids[]', String(id));
    });

    const response = await fetch(`${rowsUrl}?${query.toString()}`, {
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
        },
        credentials: 'same-origin',
    });

    const authResult = await handleHttpAuthStatus(response);

    if (authResult.action === 'redirect' || authResult.action === 'reload') {
        return {
            rows: [],
            remove_incident_ids: [],
        };
    }

    if (!response.ok) {
        return {
            rows: [],
            remove_incident_ids: [],
        };
    }

    const data = await response.json();

    return {
        rows: Array.isArray(data.rows) ? data.rows : [],
        remove_incident_ids: Array.isArray(data.remove_incident_ids) ? data.remove_incident_ids : [],
    };
};

const HYBRID_INCIDENT_EVENTS = [
    'ReferenceNumbersUpdated',
    'ServiceCasesAssigned',
    'ServiceCasesResolved',
    'ServiceCasesClosed',
];

const handleHybridIncidentsUpdated = async (pageRoot, payload) => {
    if (isDashboardSearchActive() || isDashboardQuickFilterActive()) {
        return;
    }

    const incidentIds = normalizeIncidentIds(payload);

    if (incidentIds.length === 0) {
        return;
    }

    const lockedIncidentIds = getWorkspaceSession().getLockedIncidentIds();
    const fetchIds = incidentIds.filter((id) => !lockedIncidentIds.includes(id));

    if (fetchIds.length === 0) {
        return;
    }

    const { rows, remove_incident_ids: removeIncidentIds } = await fetchLiveRowsForIncidents(
        pageRoot,
        fetchIds,
    );

    if (rows.length === 0 && removeIncidentIds.length === 0) {
        return;
    }

    const unlockedRemoveIds = removeIncidentIds.filter(
        (id) => !lockedIncidentIds.includes(Number(id)),
    );

    // Prove Ready ±1 from prior DOM membership before patch/remove mutates rows.
    const readyDelta = resolveReadyQueueCountDeltaFromHybrid({
        pageRoot,
        rows,
        removeIncidentIds: unlockedRemoveIds,
    });

    if (readyDelta.safe) {
        applyReadyQueueCountDelta(readyDelta.delta, {
            rememberIn: readyDelta.rememberIn ?? [],
            rememberOut: readyDelta.rememberOut ?? [],
        });
    }

    await applyPartialDashboardUpdate({
        rows,
        remove_incident_ids: unlockedRemoveIds,
    });

    // Skip counts-only reconcile only when Ready membership deltas were proven.
    if (!readyDelta.safe) {
        scheduleHybridKpiReconcile(pageRoot);
    }
};

const handleReferenceNumbersUpdated = handleHybridIncidentsUpdated;

const shouldReconcileKpisForServiceCaseEvent = (eventName) => (
    eventName === 'ServiceCaseCreated' || eventName === 'SlaStatusChanged'
);

const handleServiceCaseEvent = async (pageRoot, payload, eventName = null) => {
    if (isDashboardSearchActive() || isDashboardQuickFilterActive()) {
        return;
    }

    const reconcileKpis = shouldReconcileKpisForServiceCaseEvent(eventName);
    const action = resolveListAction(pageRoot, payload);

    // Use list_actions.action_required (not active-queue action) + DOM presence.
    // Must run before row patch/remove so ADD vs UPDATE can be distinguished.
    const readyDelta = resolveReadyQueueCountDeltaFromListAction({
        pageRoot,
        incidentId: payload.incident_id,
        listActions: payload.list_actions,
    });

    commitReadyQueueListActionDelta(readyDelta, payload.incident_id);

    const skipReconcile = readyDelta.safe;

    const lockedIncidentIds = getWorkspaceSession().getLockedIncidentIds();
    const incidentId = Number(payload.incident_id);

    if (action === 'ignore') {
        // Not viewing this queue's row — keep absolute reconcile when Ready ±1
        // could not be proven (e.g. viewing another tab).
        if (reconcileKpis && !skipReconcile) {
            scheduleHybridKpiReconcile(pageRoot);
        } else if (readyDelta.safe && readyDelta.delta !== 0) {
            scheduleReadyQueueRowReconcile(pageRoot);
        }

        return;
    }

    let rowMutated = false;

    if (action === 'remove') {
        await applyPartialDashboardUpdate({
            remove_incident_ids: lockedIncidentIds.includes(incidentId) ? [] : [incidentId],
        });
        rowMutated = !lockedIncidentIds.includes(incidentId);
        if (rowMutated) {
            notifyReadyQueueRowMutated();
        }

        if (reconcileKpis && !skipReconcile) {
            scheduleHybridKpiReconcile(pageRoot);
        } else if (!rowMutated && readyDelta.safe && readyDelta.delta !== 0) {
            scheduleReadyQueueRowReconcile(pageRoot);
        }

        return;
    }

    if ((action === 'add' || action === 'update') && payload.html) {
        await applyPartialDashboardUpdate({
            rows: [{
                incident_id: incidentId,
                html: payload.html,
            }],
        });
        rowMutated = true;
        notifyReadyQueueRowMutated();

        if (reconcileKpis && !skipReconcile) {
            scheduleHybridKpiReconcile(pageRoot);
        }

        return;
    }

    if (!rowMutated && readyDelta.safe && readyDelta.delta !== 0) {
        scheduleReadyQueueRowReconcile(pageRoot);
    }

    if (reconcileKpis && !skipReconcile) {
        scheduleHybridKpiReconcile(pageRoot);
    }
};

const handleKpisUpdated = async (payload) => {
    if (isDashboardSearchActive() || isDashboardQuickFilterActive()) {
        return;
    }

    // Do not cancel a pending hybrid KPI reconcile. Hybrid membership changes and
    // classic KPI events can interleave; the reconciler is the authoritative catch-up
    // for Ready Queue / filter counts after assignment-style fan-out.

    const pageRoot = document.getElementById('dashboard-page');
    const liveScope = pageRoot?.dataset.liveScope ?? 'operations_scope';
    const filterCounts = payload.service_case_filter_count_variants?.[liveScope];

    await applyPartialDashboardUpdate({
        kpi_strip_html: payload.kpi_strip_html,
        service_case_filter_counts: filterCounts,
    });
};

const handleNotificationCreated = (pageRoot, payload) => {
    const root = document.getElementById('notification-bell-root');

    if (!root) {
        maybeShowIncomingCallCardFromNotification(payload);
        maybeHandleIncomingCallInteraction(payload.interaction);

        return;
    }

    if (payload.bell_html) {
        animateNotificationBell();

        const unreadCount = Number(payload.unread_count ?? 0);

        if (getWorkspaceSession().isActive('notification-dropdown')) {
            updateUnreadBadge(root, unreadCount);
        } else {
            replaceNotificationBell(payload.bell_html);
        }
    }

    const desktopNotificationsEnabled = pageRoot?.dataset.realtimeDesktopNotifications !== '0';

    if (desktopNotificationsEnabled && payload.title && payload.message && !payload.suppress_desktop_notification) {
        showBrowserNotification({
            id: payload.id,
            title: payload.title,
            message: payload.message,
            url: payload.url,
        });
    }

    maybeShowIncomingCallCardFromNotification(payload);
    maybeHandleIncomingCallInteraction(payload.interaction);
};

const REALTIME_LOG_EVENTS = new Set([
    'provider_change',
    'connection_established',
    'disconnect',
    'fallback_activated',
    'reconnect_success',
    'stale_websocket_detected',
    'stale_websocket_recovered',
]);

/** No application WebSocket payload received for this long while still "connected". */
const DEFAULT_STALE_WEBSOCKET_MS = 3 * 60_000;
const STALE_WEBSOCKET_CHECK_MS = 30_000;

let activeRealtimeSession = null;
let httpAuthSessionExpired = false;

export const isHttpAuthSessionExpired = () => httpAuthSessionExpired;

export const resetHttpAuthSessionExpiredForTests = () => {
    httpAuthSessionExpired = false;
};

const reportRealtimeConnectionStatus = async (pageRoot, status, message = null, { force = false } = {}) => {
    const statusUrl = pageRoot?.dataset.realtimeStatusUrl;

    if (!statusUrl) {
        return;
    }

    const now = Date.now();
    const throttleMs = 5000;
    const lastReportAt = Number(pageRoot.dataset.realtimeLastStatusReportAt ?? 0);

    if (! force && status !== 'connected' && status !== 'error' && now - lastReportAt < throttleMs) {
        return;
    }

    pageRoot.dataset.realtimeLastStatusReportAt = String(now);

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    try {
        await fetch(statusUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken ?? '',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
            body: JSON.stringify({
                status,
                provider: pageRoot.dataset.realtimeProvider ?? 'polling',
                message,
            }),
        });
    } catch (error) {
        // Ignore transient status reporting failures.
    }
};

const logRealtime = (pageRoot, event, detail = null) => {
    if (! REALTIME_LOG_EVENTS.has(event)) {
        return;
    }

    debugRealtime(pageRoot, event, detail);
};

const debugRealtime = (pageRoot, message, detail = null) => {
    if (pageRoot?.dataset.realtimeDebug !== '1') {
        return;
    }

    if (detail !== null) {
        console.debug(`[realtime] ${message}`, detail);

        return;
    }

    console.debug(`[realtime] ${message}`);
};

const isRealtimeLifecycleDebugEnabled = (pageRoot) => (
    pageRoot?.dataset.realtimeLifecycleDebug === '1'
    || pageRoot?.dataset.realtimeDebug === '1'
);

const connectionLifecycleSnapshot = (liveConnection) => ({
    connectionState: liveConnection?.state ?? null,
    socketId: liveConnection?.socket_id ?? null,
});

const logRealtimeLifecycle = (pageRoot, event, detail = null) => {
    if (! isRealtimeLifecycleDebugEnabled(pageRoot)) {
        return;
    }

    const payload = {
        event,
        at: new Date().toISOString(),
        navigatorOnLine: typeof navigator !== 'undefined' ? navigator.onLine : null,
        ...(detail ?? {}),
    };

    console.warn('[realtime-lifecycle]', payload);
};

const formatTooltip = (pageRoot, metadata) => {
    const provider = pageRoot?.dataset.realtimeProvider ?? 'polling';
    const lastConnected = metadata.lastConnectedAt ?? 'Never';
    const lastDisconnect = metadata.lastDisconnectReason ?? 'None';

    return `Provider: ${provider}\nLast connected: ${lastConnected}\nLast disconnect: ${lastDisconnect}`;
};

const CONNECTED_STATUS_TOOLTIP = 'Live · Connected';
const RECONNECTING_STATUS_TOOLTIP = 'Reconnecting...';
const DISCONNECTED_STATUS_TOOLTIP = 'Disconnected';

const RECONNECTING_ICON_MARKUP = `
<span class="dashboard-realtime-connection-indicator__icon-wrap" aria-hidden="true">
<svg class="dashboard-realtime-connection-indicator__icon dashboard-realtime-connection-indicator__icon--sync" width="12" height="12" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
<path d="M21 12a9 9 0 1 1-2.64-6.36" stroke="#f59e0b" stroke-width="2" stroke-linecap="round"/>
<path d="M21 3v6h-6" stroke="#f59e0b" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/>
</svg>
</span>
<span class="visually-hidden">${RECONNECTING_STATUS_TOOLTIP}</span>`;

const DISCONNECTED_ICON_MARKUP = `
<span class="dashboard-realtime-connection-indicator__icon-wrap" aria-hidden="true">
<svg class="dashboard-realtime-connection-indicator__icon dashboard-realtime-connection-indicator__icon--offline" width="12" height="12" viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true" focusable="false">
<path d="M12 20h.01" stroke="#ef4444" stroke-width="2" stroke-linecap="round"/>
<path d="M8.5 16.429a5 5 0 0 1 7 0" stroke="#ef4444" stroke-width="2" stroke-linecap="round"/>
<path d="M5 12.859a10 10 0 0 1 3.89-2.618" stroke="#ef4444" stroke-width="2" stroke-linecap="round"/>
<path d="M2 8.82a15 15 0 0 1 4.12-2.12" stroke="#ef4444" stroke-width="2" stroke-linecap="round"/>
<path d="m2 2 20 20" stroke="#ef4444" stroke-width="2" stroke-linecap="round"/>
</svg>
</span>
<span class="visually-hidden">${DISCONNECTED_STATUS_TOOLTIP}</span>`;

const resolveConnectionIndicatorHost = () => {
    if (document.documentElement.classList.contains('sidebar-expanded')) {
        return document.querySelector('.app-version-footer__title-row');
    }

    return document.querySelector('.app-version-footer__collapsed-line');
};

const ensureConnectionIndicator = (pageRoot) => {
    if (pageRoot?.dataset.realtimeConnectionIndicator !== '1') {
        return null;
    }

    const host = resolveConnectionIndicatorHost();

    if (!host) {
        return null;
    }

    let indicator = document.getElementById('dashboard-realtime-connection-indicator');

    if (!indicator) {
        indicator = document.createElement('span');
        indicator.id = 'dashboard-realtime-connection-indicator';
        indicator.className = 'dashboard-realtime-connection-indicator';
        indicator.setAttribute('aria-live', 'polite');
        indicator.setAttribute('role', 'status');
        host.insertBefore(indicator, host.firstChild);
    } else if (indicator.parentElement !== host) {
        host.insertBefore(indicator, host.firstChild);
    }

    return indicator;
};

const updateConnectionIndicator = (pageRoot, status, metadata = {}) => {
    const indicator = ensureConnectionIndicator(pageRoot);

    if (!indicator) {
        return;
    }

    const statusClassPrefix = 'dashboard-realtime-connection-indicator--';

    indicator.className = 'dashboard-realtime-connection-indicator';
    indicator.classList.add(`${statusClassPrefix}${status}`);

    if (status === 'connected') {
        indicator.innerHTML = '<span class="dashboard-realtime-connection-indicator__dot" aria-hidden="true"></span>';
        indicator.setAttribute('aria-label', CONNECTED_STATUS_TOOLTIP);
        indicator.title = CONNECTED_STATUS_TOOLTIP;

        return;
    }

    if (status === 'connecting' || status === 'polling') {
        indicator.innerHTML = RECONNECTING_ICON_MARKUP;
        indicator.setAttribute('aria-label', RECONNECTING_STATUS_TOOLTIP);
        indicator.title = RECONNECTING_STATUS_TOOLTIP;
        indicator.classList.add(`${statusClassPrefix}reconnecting`);

        return;
    }

    indicator.innerHTML = DISCONNECTED_ICON_MARKUP;
    indicator.setAttribute('aria-label', DISCONNECTED_STATUS_TOOLTIP);
    indicator.title = DISCONNECTED_STATUS_TOOLTIP;
    indicator.classList.add(`${statusClassPrefix}disconnected`);
};

const createEchoInstance = (pageRoot) => {
    window.Pusher = Pusher;

    const broadcaster = pageRoot.dataset.echoBroadcaster;
    const scheme = pageRoot.dataset.echoScheme ?? 'https';
    const host = pageRoot.dataset.echoHost ?? window.location.hostname;
    const port = Number(pageRoot.dataset.echoPort ?? (scheme === 'https' ? 443 : 80));
    const key = pageRoot.dataset.echoKey;

    if (!key || !broadcaster) {
        return null;
    }

    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

    return new Echo({
        broadcaster,
        key,
        wsHost: host,
        wsPort: port,
        wssPort: port,
        forceTLS: scheme === 'https',
        encrypted: scheme === 'https',
        disableStats: true,
        enabledTransports: ['ws', 'wss'],
        authEndpoint: '/broadcasting/auth',
        auth: {
            headers: {
                'X-CSRF-TOKEN': csrfToken ?? '',
                Accept: 'application/json',
            },
        },
    });
};

const bindConnectionHandlers = ({
    pageRoot,
    connection,
    metadata,
    startFastPolling: startFastPollingFn,
    stopPolling: stopPollingFn,
    dashboardLiveUpdates,
    getConnected,
    setConnected,
    onWebSocketConnected,
    onWebSocketDisconnected,
}) => {
    const handlers = [];

    const bind = (event, handler) => {
        connection.bind(event, handler);
        handlers.push({ event, handler });
    };

    const logHandlerInvoked = (handlerName, detail = null) => {
        logRealtimeLifecycle(pageRoot, 'bindConnectionHandlers_callback_invoked', {
            handler: handlerName,
            ...connectionLifecycleSnapshot(connection),
            ...(detail ?? {}),
        });
    };

    /** Fast fallback mode: aggressive HTTP polling when the socket is down or stale. */
    const activateFastPollingFallback = (reason) => {
        if (httpAuthSessionExpired) {
            return;
        }

        if (! dashboardLiveUpdates || ! startFastPollingFn) {
            return;
        }

        logRealtimeLifecycle(pageRoot, 'fast_polling_started', {
            source: 'activateFastPollingFallback',
            reason,
            ...connectionLifecycleSnapshot(connection),
        });
        startFastPollingFn(pageRoot);
        metadata.lastDisconnectReason = reason;
        updateConnectionIndicator(pageRoot, 'polling', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'polling', `fallback_activated: ${reason}`);
        logRealtime(pageRoot, 'fallback_activated', { reason });
        onWebSocketDisconnected?.();
    };

    bind('connected', () => {
        logHandlerInvoked('connected');

        if (httpAuthSessionExpired) {
            logRealtimeLifecycle(pageRoot, 'connected_ignored_auth_expired', connectionLifecycleSnapshot(connection));
            setConnected(false);
            connection.disconnect?.();
            metadata.lastDisconnectReason = 'Session expired';
            updateConnectionIndicator(pageRoot, 'offline', metadata);
            stopPollingFn?.();

            return;
        }

        logRealtimeLifecycle(pageRoot, 'connected', connectionLifecycleSnapshot(connection));
        const wasConnected = getConnected();
        setConnected(true);
        metadata.lastConnectedAt = new Date().toLocaleString();
        metadata.lastDisconnectReason = null;
        updateConnectionIndicator(pageRoot, 'connected', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'connected', null, { force: true });
        logRealtime(pageRoot, wasConnected ? 'reconnect_success' : 'connection_established');

        // Phase 1: Ably is the primary transport while connected — stop HTTP fallback
        // timers and rely on realtime events + hybrid /dashboard/live/rows updates.
        stopPollingFn?.();

        onWebSocketConnected?.();
    });

    bind('disconnected', () => {
        logHandlerInvoked('disconnected');
        logRealtimeLifecycle(pageRoot, 'disconnected', connectionLifecycleSnapshot(connection));
        setConnected(false);

        if (httpAuthSessionExpired) {
            metadata.lastDisconnectReason = 'Session expired';
            updateConnectionIndicator(pageRoot, 'offline', metadata);
            stopPollingFn?.();

            return;
        }
        const reason = 'WebSocket disconnected';
        metadata.lastDisconnectReason = reason;
        updateConnectionIndicator(pageRoot, 'polling', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'disconnected', reason, { force: true });
        logRealtime(pageRoot, 'disconnect', { reason });
        stopPollingFn?.();
        activateFastPollingFallback(reason);
    });

    bind('error', (error) => {
        const message = error?.error?.data?.message ?? error?.error?.message ?? 'Connection error';
        logHandlerInvoked('error', { message });
        logRealtimeLifecycle(pageRoot, 'failed', {
            message,
            ...connectionLifecycleSnapshot(connection),
        });
        setConnected(false);
        metadata.lastDisconnectReason = message;
        updateConnectionIndicator(pageRoot, 'offline', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'error', message, { force: true });
        logRealtime(pageRoot, 'disconnect', { reason: message });

        if (! getConnected()) {
            stopPollingFn?.();
            activateFastPollingFallback(message);
        }
    });

    bind('unavailable', () => {
        logHandlerInvoked('unavailable');
        logRealtimeLifecycle(pageRoot, 'unavailable', connectionLifecycleSnapshot(connection));
    });

    bind('failed', () => {
        logHandlerInvoked('failed');
        logRealtimeLifecycle(pageRoot, 'failed', connectionLifecycleSnapshot(connection));
    });

    bind('state_change', (states) => {
        const previous = states?.previous ?? null;
        const current = states?.current ?? null;

        if (current) {
            logRealtimeLifecycle(pageRoot, current, {
                previous,
                ...connectionLifecycleSnapshot(connection),
            });
        }

        if (current === 'connecting' && previous && previous !== 'connecting') {
            logRealtimeLifecycle(pageRoot, 'reconnecting', {
                previous,
                ...connectionLifecycleSnapshot(connection),
            });
        }

        if (states.current === 'connecting') {
            updateConnectionIndicator(pageRoot, 'connecting', metadata);
        }
    });

    return handlers;
};

const unbindConnectionHandlers = (connection, handlers) => {
    handlers.forEach(({ event, handler }) => {
        connection.unbind(event, handler);
    });
};

const destroyEchoInstance = (echo) => {
    if (! echo) {
        return;
    }

    try {
        echo.connector?.pusher?.connection?.disconnect();
        echo.disconnect();
    } catch (error) {
        // Ignore teardown errors during navigation.
    }
};

export const destroyLiveDashboardRealtime = () => {
    if (! activeRealtimeSession) {
        return;
    }

    activeRealtimeSession.destroy();
    activeRealtimeSession = null;
};

export const forceLiveDashboardRealtimeReconnect = () => {
    activeRealtimeSession?.forceReconnect();
};

export const initLiveDashboardReverb = ({
    pageRoot,
    hooks = {},
    dashboardLiveUpdates = true,
} = {}) => {
    destroyLiveDashboardRealtime();

    if (!pageRoot?.dataset.echoKey) {
        if (dashboardLiveUpdates) {
            logRealtimeLifecycle(pageRoot, 'fast_polling_started', {
                source: 'echo_unavailable',
            });
            startFastPolling(pageRoot);
            updateConnectionIndicator(pageRoot, 'polling', {});
            reportRealtimeConnectionStatus(pageRoot, 'polling', 'fallback_activated: echo_unavailable');
        }

        return { connected: false, destroy: destroyLiveDashboardRealtime };
    }

    configureLiveDashboard(hooks);

    const metadata = {
        lastConnectedAt: null,
        lastDisconnectReason: null,
    };

    let echo = createEchoInstance(pageRoot);
    const userId = pageRoot.dataset.userId;

    if (!echo || !userId) {
        if (dashboardLiveUpdates) {
            logRealtimeLifecycle(pageRoot, 'fast_polling_started', {
                source: 'echo_or_user_missing',
            });
            startFastPolling(pageRoot);
            updateConnectionIndicator(pageRoot, 'polling', metadata);
        }

        return { connected: false, destroy: destroyLiveDashboardRealtime };
    }

    let reverbConnected = false;
    let connectionHandlers = [];
    let onlineHandler = null;
    let offlineHandler = null;
    let beforeUnloadHandler = null;
    let authExpiredHandler = null;
    let destroyed = false;

    const staleWebSocketMs = Number(pageRoot.dataset.liveStaleWebsocketMs ?? DEFAULT_STALE_WEBSOCKET_MS);
    let lastWebSocketMessageAt = Date.now();
    let staleReconnectAttempted = false;
    let staleRecoveryFastPoll = false;
    let staleWatchdogIntervalId = null;

    const touchWebSocketActivity = () => {
        lastWebSocketMessageAt = Date.now();

        if (staleRecoveryFastPoll && !httpAuthSessionExpired) {
            staleRecoveryFastPoll = false;
            staleReconnectAttempted = false;
            stopPolling();

            updateConnectionIndicator(pageRoot, 'connected', metadata);
            logRealtime(pageRoot, 'stale_websocket_recovered');
        }
    };

    const resetStaleWatchdogState = () => {
        lastWebSocketMessageAt = Date.now();
        staleReconnectAttempted = false;
        staleRecoveryFastPoll = false;
    };

    const stopStaleWatchdog = () => {
        if (staleWatchdogIntervalId !== null) {
            window.clearInterval(staleWatchdogIntervalId);
            staleWatchdogIntervalId = null;
        }
    };

    /**
     * Stale websocket detection: transport can stay "connected" while application events stop flowing.
     * Try one forced reconnect, then temporarily use fast fallback polling until events resume.
     */
    const startStaleWatchdog = (forceReconnect) => {
        stopStaleWatchdog();

        staleWatchdogIntervalId = window.setInterval(() => {
            if (destroyed || ! reverbConnected || document.hidden) {
                return;
            }

            if (Date.now() - lastWebSocketMessageAt < staleWebSocketMs) {
                return;
            }

            logRealtime(pageRoot, 'stale_websocket_detected', {
                silentForMs: Date.now() - lastWebSocketMessageAt,
            });

            if (! staleReconnectAttempted) {
                staleReconnectAttempted = true;
                forceReconnect();

                return;
            }

            if (! staleRecoveryFastPoll && dashboardLiveUpdates) {
                staleRecoveryFastPoll = true;
                logRealtimeLifecycle(pageRoot, 'fast_polling_started', {
                    source: 'stale_watchdog',
                    silentForMs: Date.now() - lastWebSocketMessageAt,
                    ...connectionLifecycleSnapshot(echo?.connector?.pusher?.connection),
                });
                startFastPolling(pageRoot);
                updateConnectionIndicator(pageRoot, 'polling', metadata);
                reportRealtimeConnectionStatus(
                    pageRoot,
                    'polling',
                    'stale_websocket_fast_poll',
                );
            }
        }, STALE_WEBSOCKET_CHECK_MS);
    };

    const instrumentChannelForActivity = (channel) => {
        if (! channel?.listen || channel.__activityInstrumented) {
            return channel;
        }

        const originalListen = channel.listen.bind(channel);

        channel.listen = (event, handler) => originalListen(event, (...args) => {
            touchWebSocketActivity();

            return handler(...args);
        });
        channel.__activityInstrumented = true;

        return channel;
    };

    const dashboardChannel = instrumentChannelForActivity(echo.private(`dashboard.${userId}`));
    const notificationsChannel = instrumentChannelForActivity(echo.private(`notifications.${userId}`));

    if (dashboardLiveUpdates) {
        SERVICE_CASE_EVENTS.forEach((eventName) => {
            dashboardChannel.listen(`.${eventName}`, (payload) => {
                handleServiceCaseEvent(pageRoot, payload, eventName);
            });
        });

        HYBRID_INCIDENT_EVENTS.forEach((eventName) => {
            dashboardChannel.listen(`.${eventName}`, (payload) => {
                handleHybridIncidentsUpdated(pageRoot, payload);
            });
        });

        dashboardChannel.listen('.DashboardKpisUpdated', (payload) => {
            handleKpisUpdated(payload);
        });

        dashboardChannel.listen('.HardwareStuckOrdersUpdated', (payload) => {
            applyHardwareStuckOrdersRealtimePayload(pageRoot, payload);
        });
    }

    if (pageRoot.dataset.hardwareKpiRefresh === '1' || pageRoot.dataset.liveQueue === 'hardware') {
        const scheduleHardwareWorkspaceRefresh = createDebouncedHardwareWorkspaceRefresh(() => {
            void refreshHardwareWorkspacePreservingOperatorState(pageRoot);
        });
        bindHardwareWorkspaceUpdatedListener(pageRoot, dashboardChannel, () => {
            scheduleHardwareWorkspaceRefresh();
        });
    }

    notificationsChannel.listen('.NotificationCreated', (payload) => {
        handleNotificationCreated(pageRoot, payload);
    });

    bindOperatorAlertsChannel(notificationsChannel);
    bindRealtimeNotificationsChannel(notificationsChannel);

    const connection = echo.connector?.pusher?.connection;

    const teardown = () => {
        if (destroyed) {
            return;
        }

        destroyed = true;
        reverbConnected = false;
        setRealtimeTransportConnected(false);
        cancelHybridKpiReconcile();
        cancelReadyQueueRowReconcile();
        stopStaleWatchdog();
        stopPolling();
        clearHardwareWorkspaceRefreshBinding(pageRoot);

        if (onlineHandler) {
            window.removeEventListener('online', onlineHandler);
        }

        if (offlineHandler) {
            window.removeEventListener('offline', offlineHandler);
        }

        if (authExpiredHandler) {
            document.removeEventListener(HTTP_AUTH_EXPIRED_EVENT, authExpiredHandler);
            authExpiredHandler = null;
        }

        if (beforeUnloadHandler) {
            window.removeEventListener('beforeunload', beforeUnloadHandler);
        }

        if (connection && connectionHandlers.length > 0) {
            unbindConnectionHandlers(connection, connectionHandlers);
            connectionHandlers = [];
        }

        destroyEchoInstance(echo);
        echo = null;
        destroyPolling();
    };

    const forceReconnect = () => {
        logRealtimeLifecycle(pageRoot, 'forceReconnect_entered', {
            destroyed,
            hasEcho: Boolean(echo),
            reverbConnected,
            ...connectionLifecycleSnapshot(echo?.connector?.pusher?.connection),
        });

        if (httpAuthSessionExpired || destroyed || ! echo) {
            return;
        }

        reverbConnected = false;
        setRealtimeTransportConnected(false);
        const liveConnection = echo.connector?.pusher?.connection;

        if (! liveConnection) {
            logRealtimeLifecycle(pageRoot, 'forceReconnect_aborted', {
                reason: 'missing_live_connection',
            });

            return;
        }

        updateConnectionIndicator(pageRoot, 'connecting', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'connecting', null, { force: true });
        logRealtimeLifecycle(pageRoot, 'liveConnection.disconnect', {
            before: connectionLifecycleSnapshot(liveConnection),
        });
        liveConnection.disconnect();
        logRealtimeLifecycle(pageRoot, 'liveConnection.connect', {
            afterDisconnect: connectionLifecycleSnapshot(liveConnection),
        });
        liveConnection.connect();
    };

    const setupConnection = () => {
        if (! echo || destroyed) {
            return;
        }

        const liveConnection = echo.connector?.pusher?.connection;

        if (! liveConnection) {
            return;
        }

        if (connectionHandlers.length > 0) {
            unbindConnectionHandlers(liveConnection, connectionHandlers);
        }

        connectionHandlers = bindConnectionHandlers({
            pageRoot,
            connection: liveConnection,
            metadata,
            startFastPolling: (root) => {
                logRealtimeLifecycle(pageRoot, 'fast_polling_started', {
                    source: 'startFastPolling_wrapper',
                    ...connectionLifecycleSnapshot(liveConnection),
                });
                startFastPolling(root);
            },
            stopPolling,
            dashboardLiveUpdates,
            getConnected: () => reverbConnected,
            setConnected: (value) => {
                reverbConnected = value;
                setRealtimeTransportConnected(value);
            },
            onWebSocketConnected: () => {
                resetStaleWatchdogState();
                startStaleWatchdog(forceReconnect);
                startHeartbeatPolling(pageRoot);
            },
            onWebSocketDisconnected: stopStaleWatchdog,
        });

        updateConnectionIndicator(pageRoot, 'connecting', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'connecting');
        logRealtimeLifecycle(pageRoot, 'connecting', {
            source: 'setupConnection',
            ...connectionLifecycleSnapshot(liveConnection),
        });
    };

    if (connection) {
        logRealtimeLifecycle(pageRoot, 'initialized', {
            userId,
            initialConnectionState: connection.state ?? null,
            navigatorOnLine: navigator.onLine,
        });

        setupConnection();

        onlineHandler = () => {
            const liveConnection = echo?.connector?.pusher?.connection;

            logRealtimeLifecycle(pageRoot, 'online_event_fired', {
                destroyed,
                navigatorOnLine: navigator.onLine,
                ...connectionLifecycleSnapshot(liveConnection),
            });

            if (httpAuthSessionExpired || destroyed || ! navigator.onLine) {
                logRealtimeLifecycle(pageRoot, 'online_event_ignored', {
                    reason: httpAuthSessionExpired
                        ? 'auth_expired'
                        : (destroyed ? 'destroyed' : 'navigator_offline'),
                    ...connectionLifecycleSnapshot(liveConnection),
                });

                return;
            }

            if (liveConnection && liveConnection.state !== 'connected') {
                logRealtimeLifecycle(pageRoot, 'online_handler_action', {
                    action: 'liveConnection.connect',
                    ...connectionLifecycleSnapshot(liveConnection),
                });
                updateConnectionIndicator(pageRoot, 'connecting', metadata);
                liveConnection.connect();

                return;
            }

            logRealtimeLifecycle(pageRoot, 'online_handler_action', {
                action: 'none',
                reason: 'connection_already_connected',
                ...connectionLifecycleSnapshot(liveConnection),
            });
        };

        offlineHandler = () => {
            const liveConnection = echo?.connector?.pusher?.connection;

            logRealtimeLifecycle(pageRoot, 'offline_event_fired', {
                ...connectionLifecycleSnapshot(liveConnection),
            });

            metadata.lastDisconnectReason = 'Browser offline';
            updateConnectionIndicator(pageRoot, 'offline', metadata);
            reportRealtimeConnectionStatus(pageRoot, 'offline', 'Browser offline', { force: true });
            logRealtime(pageRoot, 'disconnect', { reason: 'Browser offline' });
        };

        window.addEventListener('online', onlineHandler);
        window.addEventListener('offline', offlineHandler);
    }

    authExpiredHandler = () => {
        httpAuthSessionExpired = true;
        reverbConnected = false;
        setRealtimeTransportConnected(false);
        stopStaleWatchdog();
        stopPolling();

        const liveConnection = echo?.connector?.pusher?.connection;

        metadata.lastDisconnectReason = 'Session expired';
        updateConnectionIndicator(pageRoot, 'offline', metadata);
        reportRealtimeConnectionStatus(pageRoot, 'offline', 'Session expired', { force: true });
        logRealtime(pageRoot, 'disconnect', { reason: 'Session expired' });
        liveConnection?.disconnect?.();
    };

    document.addEventListener(HTTP_AUTH_EXPIRED_EVENT, authExpiredHandler);

    beforeUnloadHandler = () => {
        teardown();
        activeRealtimeSession = null;
    };

    window.addEventListener('beforeunload', beforeUnloadHandler);

    if (pageRoot.dataset.realtimeForceReconnectAt) {
        forceReconnect();
    }

    bindNotificationDropdownSession(document.getElementById('notification-bell-root'));

    const session = {
        destroy: teardown,
        forceReconnect,
        echo: () => echo,
        isReverbConnected: () => reverbConnected,
    };

    activeRealtimeSession = session;

    return {
        connected: true,
        echo,
        destroy: teardown,
        forceReconnect,
        isReverbConnected: () => reverbConnected,
    };
};

export {
    createEchoInstance,
    ensureConnectionIndicator,
    fetchLiveRowsForIncidents,
    handleHybridIncidentsUpdated,
    handleKpisUpdated,
    handleNotificationCreated,
    handleReferenceNumbersUpdated,
    handleServiceCaseEvent,
    normalizeIncidentIds,
    resolveListAction,
    updateConnectionIndicator,
};
