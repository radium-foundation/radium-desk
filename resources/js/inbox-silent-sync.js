import { createEchoInstance } from './live-dashboard-reverb';
import { createVisibilityAwarePoller } from './polling/visibility-aware-poller';

const DEBOUNCE_MS = 500;
const FALLBACK_INTERVAL_MS = 30000;
const HIDDEN_DISCONNECT_MS = 2 * 60 * 1000;
const RESUME_SYNC_MS = 10000;
const SCROLL_BOTTOM_THRESHOLD_PX = 80;

const debounce = (fn, waitMs) => {
    let timer = null;

    return (...args) => {
        if (timer !== null) {
            window.clearTimeout(timer);
        }

        timer = window.setTimeout(() => {
            timer = null;
            fn(...args);
        }, waitMs);
    };
};

const readSearchQueryCommitted = () => new URL(window.location.href).searchParams.get('q') ?? '';

const isSearchTypingUncommitted = (searchInputId) => {
    const input = document.getElementById(searchInputId);
    if (!(input instanceof HTMLInputElement) || document.activeElement !== input) {
        return false;
    }

    return input.value.trim() !== readSearchQueryCommitted().trim();
};

const isComposerFocused = (composerSelector) => {
    if (!composerSelector) {
        return false;
    }

    const el = document.querySelector(composerSelector);

    return el instanceof HTMLElement && document.activeElement === el;
};

const isImageLightboxOpen = () => document.body.classList.contains('wa-inbox-lightbox-open');

/**
 * @param {{
 *   pageRoot: HTMLElement,
 *   channelName: string,
 *   eventName: string,
 *   searchInputId: string,
 *   messagesContainerId: string,
 *   composerSelector: string,
 *   baseDocumentTitle: string,
 *   onAfterSync?: () => void,
 * }} config
 */
export const initInboxSilentSync = (config) => {
    const {
        pageRoot,
        channelName,
        eventName,
        searchInputId,
        messagesContainerId,
        composerSelector,
        baseDocumentTitle,
        onAfterSync,
    } = config;

    let dirty = false;
    let hiddenSince = null;
    let lastVisibleAt = Date.now();
    let echoConnected = false;
    let pendingEventThreadKey = null;
    let echo = null;
    let channel = null;
    let fallbackPoller = null;
    let hiddenDisconnectTimer = null;
    let syncInFlight = false;

    const hasEcho = Boolean(pageRoot.dataset.echoKey) && Boolean(pageRoot.dataset.echoBroadcaster);

    const openThreadKey = () => pageRoot.dataset.activeThread?.trim() ?? '';

    const updateDocumentTitle = (count) => {
        const safeCount = Number(count) || 0;
        document.title = safeCount > 0 ? `(${safeCount}) ${baseDocumentTitle}` : baseDocumentTitle;
    };

    const updateNeedsReplyBadge = (count) => {
        const link = pageRoot.querySelector('.wa-inbox-needs-reply');
        if (!link) {
            return;
        }

        let badge = link.querySelector('.wa-inbox-needs-reply-count');
        const safeCount = Number(count) || 0;
        const needsReplyActive = link.classList.contains('is-active');

        if (!needsReplyActive || safeCount <= 0) {
            badge?.remove();

            return;
        }

        if (!badge) {
            badge = document.createElement('sup');
            badge.className = 'wa-inbox-needs-reply-count';
            link.appendChild(badge);
        }

        badge.textContent = String(safeCount);
        badge.setAttribute('aria-label', `${safeCount} need reply`);
    };

    const swapThreadListHtml = (listHtml) => {
        const list = pageRoot.querySelector('.wa-inbox-thread-list');
        if (!list || typeof listHtml !== 'string' || listHtml.trim() === '') {
            return;
        }

        const scrollTop = list.scrollTop;
        const temp = document.createElement('div');
        temp.innerHTML = listHtml.trim();
        const nextList = temp.querySelector('.wa-inbox-thread-list');
        if (!nextList) {
            return;
        }

        list.replaceWith(nextList);
        nextList.scrollTop = scrollTop;
    };

    const swapMessagesHtml = (messagesHtml) => {
        if (typeof messagesHtml !== 'string' || messagesHtml.trim() === '') {
            return;
        }

        const current = document.getElementById(messagesContainerId);
        if (!current) {
            return;
        }

        const wasNearBottom = current.scrollHeight - current.scrollTop - current.clientHeight <= SCROLL_BOTTOM_THRESHOLD_PX;

        const temp = document.createElement('div');
        temp.innerHTML = messagesHtml.trim();
        const next = temp.querySelector(`#${messagesContainerId}`);
        if (!next) {
            return;
        }

        current.replaceWith(next);

        if (wasNearBottom) {
            next.scrollTop = next.scrollHeight;
        }
    };

    const fetchPartial = async (eventThreadKey = null) => {
        const headers = {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-Inbox-List-Partial': '1',
        };

        if (eventThreadKey) {
            headers['X-Inbox-Event-Thread'] = eventThreadKey;
        }

        const fetchUrl = new URL(window.location.href, window.location.origin);
        fetchUrl.searchParams.set('list_partial', '1');

        const response = await fetch(fetchUrl.toString(), {
            credentials: 'same-origin',
            cache: 'no-store',
            headers,
        });

        if (!response.ok) {
            throw new Error('partial fetch failed');
        }

        const contentType = response.headers.get('content-type') ?? '';
        if (!contentType.includes('application/json')) {
            throw new Error('partial fetch expected JSON');
        }

        return response.json();
    };

    const runSilentSync = async (eventThreadKey = null) => {
        if (syncInFlight) {
            dirty = true;

            return;
        }

        if (document.visibilityState !== 'visible') {
            dirty = true;

            return;
        }

        if (isSearchTypingUncommitted(searchInputId)) {
            dirty = true;

            return;
        }

        if (isComposerFocused(composerSelector) || isImageLightboxOpen()) {
            dirty = true;

            return;
        }

        syncInFlight = true;

        try {
            const payload = await fetchPartial(eventThreadKey ?? pendingEventThreadKey);
            pendingEventThreadKey = null;
            dirty = false;

            if (typeof payload.list_html === 'string') {
                swapThreadListHtml(payload.list_html);
            }

            updateNeedsReplyBadge(payload.needs_reply_count);
            updateDocumentTitle(payload.needs_reply_count);

            const activeKey = openThreadKey();
            if (activeKey !== '' && typeof payload.active_messages_html === 'string') {
                swapMessagesHtml(payload.active_messages_html);
            }

            if (typeof onAfterSync === 'function') {
                onAfterSync();
            }
        } catch {
            dirty = true;
        } finally {
            syncInFlight = false;
        }
    };

    const scheduleSync = debounce((eventThreadKey) => {
        if (eventThreadKey) {
            pendingEventThreadKey = eventThreadKey;
        }

        if (document.visibilityState !== 'visible') {
            dirty = true;

            return;
        }

        void runSilentSync(eventThreadKey);
    }, DEBOUNCE_MS);

    const stopFallbackPoller = () => {
        fallbackPoller?.stop();
        fallbackPoller = null;
    };

    const startFallbackPoller = () => {
        if (fallbackPoller || echoConnected) {
            return;
        }

        fallbackPoller = createVisibilityAwarePoller({
            getIntervalMs: () => FALLBACK_INTERVAL_MS,
            tick: async () => {
                await runSilentSync();
            },
            shouldRun: () => !echoConnected,
        });
    };

    const teardownEcho = () => {
        if (channel && echo) {
            echo.leave?.(channelName);
        }

        echo?.disconnect?.();
        channel = null;
        echo = null;
        echoConnected = false;
        startFallbackPoller();
    };

    const connectionIsAlreadyUp = (instance) => {
        const state = instance?.connector?.pusher?.connection?.state;

        return state === 'connected';
    };

    const bindEchoConnection = () => {
        const connection = echo?.connector?.pusher?.connection;
        if (!connection) {
            echoConnected = false;
            startFallbackPoller();

            return;
        }

        connection.bind('connected', () => {
            echoConnected = true;
            stopFallbackPoller();
        });

        connection.bind('disconnected', () => {
            echoConnected = false;
            startFallbackPoller();
        });

        connection.bind('failed', () => {
            echoConnected = false;
            startFallbackPoller();
        });

        connection.bind('unavailable', () => {
            echoConnected = false;
            startFallbackPoller();
        });
    };

    const connectEcho = () => {
        teardownEcho();

        if (!hasEcho) {
            startFallbackPoller();

            return;
        }

        echo = createEchoInstance(pageRoot);
        if (!echo) {
            startFallbackPoller();

            return;
        }

        bindEchoConnection();
        channel = echo.private(channelName);
        channel.listen(`.${eventName}`, (payload) => {
            const threadKey = String(payload?.thread_key ?? '');
            scheduleSync(threadKey !== '' ? threadKey : null);
        });

        if (connectionIsAlreadyUp(echo)) {
            echoConnected = true;
            stopFallbackPoller();
        } else {
            startFallbackPoller();
        }
    };

    const onVisibilityChange = () => {
        if (document.visibilityState === 'hidden') {
            hiddenSince = Date.now();
            if (hiddenDisconnectTimer !== null) {
                window.clearTimeout(hiddenDisconnectTimer);
            }

            hiddenDisconnectTimer = window.setTimeout(() => {
                if (document.visibilityState === 'hidden') {
                    teardownEcho();
                }
            }, HIDDEN_DISCONNECT_MS);

            return;
        }

        if (hiddenDisconnectTimer !== null) {
            window.clearTimeout(hiddenDisconnectTimer);
            hiddenDisconnectTimer = null;
        }

        const awayMs = hiddenSince ? Date.now() - hiddenSince : 0;
        hiddenSince = null;
        const sinceVisibleMs = Date.now() - lastVisibleAt;
        lastVisibleAt = Date.now();

        connectEcho();

        if (dirty || awayMs >= RESUME_SYNC_MS || sinceVisibleMs >= RESUME_SYNC_MS) {
            void runSilentSync();
        }
    };

    document.addEventListener('visibilitychange', onVisibilityChange);

    connectEcho();
    if (!hasEcho) {
        startFallbackPoller();
    }

    return {
        destroy: () => {
            document.removeEventListener('visibilitychange', onVisibilityChange);
            if (hiddenDisconnectTimer !== null) {
                window.clearTimeout(hiddenDisconnectTimer);
            }
            stopFallbackPoller();
            teardownEcho();
        },
        /** @internal test hook */
        __runSilentSyncForTests: runSilentSync,
    };
};