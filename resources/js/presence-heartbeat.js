import { handleHttpAuthStatus } from './core/session-lifecycle';
import { csrfToken } from './workspace/http';
import { logRefreshLifecycle } from './dashboard-refresh-lifecycle';
import { deskDeviceHint } from './desk-device-hint';

const parseInterval = (value, fallback = 120) => {
    const parsed = Number.parseInt(String(value ?? ''), 10);

    return Number.isFinite(parsed) && parsed >= 30 ? parsed : fallback;
};

export const initPresenceHeartbeat = () => {
    if (!configEnabled()) {
        return;
    }

    const root = document.body;
    const url = root.dataset.presenceHeartbeatUrl;

    if (root.dataset.presenceHeartbeat !== 'true' || !url) {
        return;
    }

    const intervalMs = parseInterval(root.dataset.presenceHeartbeatInterval, 120) * 1000;
    let timerId = null;
    let currentIntervalMs = intervalMs;

    const clearTimer = () => {
        if (timerId === null) {
            return;
        }

        window.clearInterval(timerId);
        timerId = null;
    };

    const startTimer = (nextIntervalMs = currentIntervalMs) => {
        currentIntervalMs = nextIntervalMs;
        clearTimer();

        if (document.visibilityState !== 'visible') {
            return;
        }

        timerId = window.setInterval(sendHeartbeat, currentIntervalMs);
    };

    const sendHeartbeat = async () => {
        if (document.visibilityState !== 'visible') {
            return;
        }

        try {
            const response = await fetch(url, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                    'X-Desk-Device-Hint': deskDeviceHint(),
                },
                body: JSON.stringify({ source: 'heartbeat' }),
            });

            const authResult = await handleHttpAuthStatus(response);

            if (authResult.action === 'redirect' || authResult.action === 'reload') {
                return;
            }

            if (!response.ok) {
                logRefreshLifecycle(document.getElementById('dashboard-page'), 'presence_heartbeat_response_ignored', {
                    status: response.status,
                    source: 'presence-heartbeat',
                });

                return;
            }

            const data = await response.json();
            const nextInterval = parseInterval(data.next_heartbeat_seconds, 120) * 1000;
            startTimer(nextInterval);
        } catch (error) {
            logRefreshLifecycle(document.getElementById('dashboard-page'), 'presence_heartbeat_request_failed', {
                source: 'presence-heartbeat',
                errorMessage: error?.message ?? String(error),
            });
            // Ignore transient network failures.
        }
    };

    document.addEventListener('visibilitychange', () => {
        if (document.visibilityState === 'visible') {
            sendHeartbeat();
            startTimer();

            return;
        }

        clearTimer();
    });

    sendHeartbeat();
    startTimer();
};

const configEnabled = () => {
    const root = document.body;

    return root.dataset.presenceHeartbeatEnabled !== 'false';
};
