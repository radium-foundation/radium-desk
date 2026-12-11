import { createEchoInstance } from './live-dashboard-reverb';
import { createVisibilityAwarePoller } from './polling/visibility-aware-poller';
import { isRealtimeTransportConnected, setRealtimeTransportConnected } from './realtime-transport-status';

const POLL_MS = 30_000;
const POLL_CONNECTED_MS = 60_000;

const composerTyping = () => {
    const body = document.getElementById('emailInboxComposerBody');

    return body instanceof HTMLTextAreaElement && document.activeElement === body;
};

export const initEmailInboxLive = (pageRoot) => {
    if (!pageRoot) {
        return { destroy: () => {} };
    }

    const signatureUrl = pageRoot.dataset.liveSignatureUrl ?? '';
    let lastSignature = pageRoot.dataset.liveSignature ?? '';
    let poller = null;
    let echo = null;
    let channel = null;

    const refreshIfChanged = async () => {
        if (!signatureUrl || document.hidden || composerTyping()) {
            return;
        }

        try {
            const response = await fetch(signatureUrl, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            });

            if (!response.ok) {
                return;
            }

            const payload = await response.json();
            const signature = String(payload?.signature ?? '');

            if (signature === '' || signature === lastSignature) {
                return;
            }

            lastSignature = signature;
            window.location.reload();
        } catch {
            // Ignore transient polling errors.
        }
    };

    const startPoller = () => {
        poller?.stop?.();
        poller = createVisibilityAwarePoller({
            getIntervalMs: () => (isRealtimeTransportConnected() ? POLL_CONNECTED_MS : POLL_MS),
            shouldRun: () => !composerTyping(),
            tick: () => refreshIfChanged(),
            runImmediately: false,
        });
    };

    const userId = pageRoot.dataset.userId;
    const hasEcho = Boolean(pageRoot.dataset.echoKey) && userId;

    if (hasEcho) {
        echo = createEchoInstance(pageRoot);

        if (echo) {
            channel = echo.private(`email-inbox.${userId}`);
            channel.listen('.EmailInboxUpdated', (payload) => {
                const signature = String(payload?.signature ?? '');

                if (signature !== '' && signature !== lastSignature && !composerTyping()) {
                    lastSignature = signature;
                    window.location.reload();
                }
            });

            const connection = echo.connector?.pusher?.connection;
            connection?.bind?.('connected', () => {
                setRealtimeTransportConnected(true);
                startPoller();
            });
            connection?.bind?.('disconnected', () => {
                setRealtimeTransportConnected(false);
                startPoller();
            });

            if (connection?.state === 'connected') {
                setRealtimeTransportConnected(true);
            }
        }
    }

    startPoller();

    return {
        destroy: () => {
            poller?.stop?.();

            if (channel) {
                echo?.leave?.(`email-inbox.${userId}`);
            }

            echo?.disconnect?.();
        },
    };
};