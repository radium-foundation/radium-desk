import { handleHttpAuthStatus } from './core/session-lifecycle';
import { csrfToken } from './workspace/http';
import { getWorkspaceSession } from './workspace/session';
import { maybeShowIncomingCallCardFromNotification } from './incoming-call-bridge';
import { maybeHandleIncomingCallInteraction } from './incoming-call-interaction';
import { logRefreshLifecycle } from './dashboard-refresh-lifecycle';
import { createVisibilityAwarePoller } from './polling/visibility-aware-poller';
import { isRealtimeTransportConnected } from './realtime-transport-status';

/** Safety-net interval while Ably/Reverb delivers NotificationCreated. */
const REALTIME_CONNECTED_POLL_MS = 60_000;

const animateNotificationBell = () => {
    const bellButton = document.querySelector('.notification-bell-btn');

    if (!bellButton) {
        return;
    }

    bellButton.classList.remove('notification-bell-animate');
    void bellButton.offsetWidth;
    bellButton.classList.add('notification-bell-animate');
    bellButton.addEventListener('animationend', () => {
        bellButton.classList.remove('notification-bell-animate');
    }, { once: true });
};

const showBrowserNotification = (item) => {
    if (!('Notification' in window) || Notification.permission !== 'granted') {
        return;
    }

    try {
        const notification = new Notification(item.title, {
            body: item.message,
            tag: item.id,
        });

        notification.onclick = () => {
            window.focus();

            if (item.url) {
                window.location.href = item.url;
            }

            notification.close();
        };
    } catch (error) {
        // Gracefully ignore blocked or unsupported browser notifications.
    }
};

const replaceNotificationBell = (html) => {
    const root = document.getElementById('notification-bell-root');

    if (!root || !html) {
        return;
    }

    root.innerHTML = html;
    bindNotificationDropdownSession(root);
};

const updateUnreadBadge = (root, unreadCount) => {
    const bellButton = root.querySelector('.notification-bell-btn');

    if (!bellButton) {
        return;
    }

    let badge = bellButton.querySelector('.notification-count-badge');

    if (unreadCount <= 0) {
        badge?.remove();

        return;
    }

    if (!badge) {
        badge = document.createElement('span');
        badge.className = 'position-absolute top-0 start-100 translate-middle badge rounded-pill bg-danger notification-count-badge';
        bellButton.appendChild(badge);
    }

    badge.textContent = String(unreadCount);
};

let pendingBellHtml = null;
let activePoller = null;

const flushPendingBellHtml = () => {
    if (!pendingBellHtml) {
        return;
    }

    const html = pendingBellHtml;
    pendingBellHtml = null;
    replaceNotificationBell(html);
};

const clearBellUnreadStyling = (root) => {
    root.querySelectorAll('.notification-dropdown-item--unread').forEach((item) => {
        item.classList.remove('notification-dropdown-item--unread');
    });
    root.querySelector('[data-notification-mark-all-read]')?.remove();
};

const bindNotificationMarkAllRead = (root) => {
    const button = root.querySelector('[data-notification-mark-all-read]');
    const readAllUrl = root.dataset.readAllUrl;

    if (!button || !readAllUrl || button.dataset.markAllBound === 'true') {
        return;
    }

    button.dataset.markAllBound = 'true';

    button.addEventListener('click', async (event) => {
        event.preventDefault();
        event.stopPropagation();

        if (button.disabled) {
            return;
        }

        button.disabled = true;

        try {
            const response = await fetch(readAllUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-CSRF-TOKEN': csrfToken(),
                },
            });

            const authResult = await handleHttpAuthStatus(response);

            if (authResult.action === 'redirect' || authResult.action === 'reload' || !response.ok) {
                return;
            }

            const data = await response.json();
            const unreadCount = Number(data.unread_count ?? 0);

            updateUnreadBadge(root, unreadCount);
            clearBellUnreadStyling(root);
        } catch (error) {
            // Ignore transient network errors; user can retry or use the inbox page.
        } finally {
            button.disabled = false;
        }
    });
};

const bindNotificationDropdownSession = (root) => {
    const dropdown = root.querySelector('.dropdown');

    if (!dropdown || dropdown.dataset.sessionBound === 'true') {
        bindNotificationMarkAllRead(root);

        return;
    }

    dropdown.dataset.sessionBound = 'true';
    const session = getWorkspaceSession();

    dropdown.addEventListener('show.bs.dropdown', () => {
        session.acquire('notification-dropdown');
    });

    dropdown.addEventListener('hidden.bs.dropdown', () => {
        session.release('notification-dropdown');
        flushPendingBellHtml();
    });

    bindNotificationMarkAllRead(root);
};

const resolveNotificationPollIntervalMs = (root) => {
    const configuredMs = Number(root?.dataset.pollInterval ?? 20000);
    const baseMs = Number.isFinite(configuredMs) && configuredMs > 0 ? configuredMs : 20000;

    if (isRealtimeTransportConnected()) {
        return Math.max(baseMs, REALTIME_CONNECTED_POLL_MS);
    }

    return baseMs;
};

const pollNotifications = async (state) => {
    const root = document.getElementById('notification-bell-root');
    const pollUrl = root?.dataset.pollUrl;

    if (!pollUrl || document.hidden) {
        return;
    }

    const url = new URL(pollUrl, window.location.origin);

    if (state.since) {
        url.searchParams.set('since', state.since);
    }

    try {
        const response = await fetch(url.toString(), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        const authResult = await handleHttpAuthStatus(response);

        if (authResult.action === 'redirect' || authResult.action === 'reload') {
            return;
        }

        if (!response.ok) {
            logRefreshLifecycle(document.getElementById('dashboard-page'), 'notifications_poll_response_ignored', {
                status: response.status,
                source: 'notifications-poll',
            });

            return;
        }

        const data = await response.json();
        const unreadCount = Number(data.unread_count ?? 0);

        if (state.unreadCount !== null && unreadCount !== state.unreadCount) {
            animateNotificationBell();
        }

        if (getWorkspaceSession().isActive('notification-dropdown')) {
            pendingBellHtml = data.bell_html;
            updateUnreadBadge(root, unreadCount);
        } else {
            pendingBellHtml = null;
            replaceNotificationBell(data.bell_html);
        }

        state.unreadCount = unreadCount;
        state.since = new Date().toISOString();

        (data.new_notifications ?? []).forEach((item) => {
            showBrowserNotification(item);
            maybeShowIncomingCallCardFromNotification(item);
            maybeHandleIncomingCallInteraction(item.interaction);
        });
    } catch (error) {
        logRefreshLifecycle(document.getElementById('dashboard-page'), 'notifications_poll_request_failed', {
            source: 'notifications-poll',
            errorName: error?.name ?? null,
            errorMessage: error?.message ?? String(error),
        });
        // Ignore transient network errors during background polling.
    }
};

export const initLiveNotifications = () => {
    const root = document.getElementById('notification-bell-root');

    if (!root?.dataset.pollUrl) {
        return;
    }

    bindNotificationDropdownSession(root);
    activePoller?.stop?.();

    const state = {
        unreadCount: null,
        since: null,
    };

    activePoller = createVisibilityAwarePoller({
        getIntervalMs: () => resolveNotificationPollIntervalMs(root),
        tick: () => pollNotifications(state),
        runImmediately: true,
    });
};

export const resetLiveNotificationsForTests = () => {
    activePoller?.stop?.();
    activePoller = null;
    pendingBellHtml = null;
};

export {
    animateNotificationBell,
    bindNotificationDropdownSession,
    flushPendingBellHtml,
    pollNotifications,
    replaceNotificationBell,
    resolveNotificationPollIntervalMs,
    showBrowserNotification,
    updateUnreadBadge,
};
