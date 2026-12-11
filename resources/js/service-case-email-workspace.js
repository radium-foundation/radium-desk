import { openIncomingEmailModal } from './incoming-email-modal';
import {
    buildThreadQuery,
    canStartSend,
    highlightChannelTarget,
    isNearBottom,
    newestCursorFromMessages,
    notifyChannelFailure,
    notifyChannelSuccess,
    oldestCursorFromMessages,
    preferDefaultSubject,
    textToHtml,
    interpolateServiceCaseEmailTemplate,
    readServiceCaseEmailComposeContext,
} from './service-case-email-workspace-helpers';

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';
const replySendUrl = (messageId) => `/dashboard/incoming-email-messages/${messageId}/reply`;
const DEFAULT_POLL_MS = 30000;

const readEmailThreadPollMs = () => {
    const drawer = document.querySelector('[data-customer-360-drawer]');
    const configured = Number(drawer?.dataset.emailThreadPollMs ?? DEFAULT_POLL_MS);

    return Number.isFinite(configured) && configured > 0 ? configured : DEFAULT_POLL_MS;
};

const formatWhen = (iso) => {
    if (! iso) {
        return '';
    }

    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    return date.toLocaleString(undefined, {
        month: 'short',
        day: 'numeric',
        hour: '2-digit',
        minute: '2-digit',
    });
};

const state = {
    threadUrl: null,
    readUrl: null,
    sending: false,
    subjectTouched: false,
    defaultSubject: '',
    messages: [],
    hasMoreOlder: false,
    loadingOlder: false,
    pollTimer: null,
    visibilityBound: false,
    focusIncomingId: null,
    composeContext: {},
    templates: [],
};

const ensureEmailModalPortal = () => {
    const host = document.querySelector('[data-c360-email-modal-portal]');

    if (host instanceof HTMLElement && host.parentElement !== document.body) {
        document.body.appendChild(host);
    }
};

const getElements = () => {
    ensureEmailModalPortal();

    const modal = document.querySelector('[data-service-case-email-modal]');

    if (! modal) {
        return null;
    }

    return {
        modal,
        subtitle: modal.querySelector('[data-sc-email-modal-subtitle]'),
        metaCustomer: modal.querySelector('[data-sc-email-meta-customer]'),
        metaOwner: modal.querySelector('[data-sc-email-meta-owner]'),
        lastIn: modal.querySelector('[data-sc-email-last-in]'),
        lastOut: modal.querySelector('[data-sc-email-last-out]'),
        loading: modal.querySelector('[data-sc-email-loading]'),
        error: modal.querySelector('[data-sc-email-error]'),
        thread: modal.querySelector('[data-sc-email-thread]'),
        threadList: modal.querySelector('[data-sc-email-thread-list]'),
        loadOlder: modal.querySelector('[data-sc-email-load-older]'),
        empty: modal.querySelector('[data-sc-email-empty]'),
        composer: modal.querySelector('[data-sc-email-composer]'),
        replyHint: modal.querySelector('[data-sc-email-reply-hint]'),
        replyToggle: modal.querySelector('[data-sc-email-reply-toggle]'),
        replyCancel: modal.querySelector('[data-sc-email-reply-cancel]'),
        subject: modal.querySelector('[data-sc-email-subject]'),
        body: modal.querySelector('[data-sc-email-body]'),
        template: modal.querySelector('[data-sc-email-template]'),
        composerTitle: modal.querySelector('[data-sc-email-composer-title]'),
        send: modal.querySelector('[data-sc-email-send]'),
        sendError: modal.querySelector('[data-sc-email-send-error]'),
    };
};

const clearUnreadBadge = () => {
    document.querySelectorAll('[data-c360-email-unread-badge]').forEach((badge) => {
        badge.remove();
    });
};

const setComposerOpen = (elements, open) => {
    elements.composer.hidden = ! open;
    elements.send.hidden = ! open;
    elements.replyCancel.hidden = ! open;
    elements.replyToggle.hidden = open || elements.replyToggle.dataset.available !== 'true';
    elements.sendError.hidden = true;
    elements.sendError.textContent = '';
};

const resetComposer = (elements) => {
    elements.subject.value = '';
    elements.body.value = '';
    elements.sendError.hidden = true;
    elements.sendError.textContent = '';
    elements.replyHint.hidden = true;
    elements.replyHint.textContent = '';
    elements.replyToggle.dataset.available = 'false';
    elements.replyToggle.hidden = true;
    elements.modal.dataset.replyToId = '';
    elements.modal.dataset.composeUrl = '';
    elements.modal.dataset.templateKey = 'blank';
    if (elements.composerTitle) {
        elements.composerTitle.textContent = 'Reply';
    }
    if (elements.template instanceof HTMLSelectElement) {
        elements.template.value = 'blank';
    }
    state.subjectTouched = false;
    state.defaultSubject = '';
    state.sending = false;
    elements.send.disabled = false;
    setComposerOpen(elements, false);
};

const loadTemplateCatalog = (modal) => {
    const catalog = modal.querySelector('[data-sc-email-template-catalog]');
    if (! catalog) {
        return state.templates;
    }

    try {
        const parsed = JSON.parse(catalog.textContent || '[]');
        state.templates = Array.isArray(parsed) ? parsed : [];
    } catch {
        state.templates = [];
    }

    return state.templates;
};

const currentTemplateKey = (elements) => {
    const fromSelect = elements.template instanceof HTMLSelectElement
        ? elements.template.value
        : '';

    return (fromSelect || elements.modal.dataset.templateKey || 'blank').trim() || 'blank';
};

export const applyServiceCaseEmailTemplate = (elements, templateKey) => {
    if (! elements) {
        return;
    }

    const key = (templateKey || 'blank').trim() || 'blank';
    const catalog = loadTemplateCatalog(elements.modal);
    const template = catalog.find((item) => item?.key === key);
    elements.modal.dataset.templateKey = template?.key || (key === 'blank' ? 'blank' : key);

    if (elements.template instanceof HTMLSelectElement) {
        elements.template.value = elements.modal.dataset.templateKey;
    }

    if (! template || elements.modal.dataset.templateKey === 'blank') {
        elements.subject.value = state.defaultSubject || '';
        elements.body.value = '';
        state.subjectTouched = false;

        return;
    }

    elements.subject.value = interpolateServiceCaseEmailTemplate(template.subject || '', state.composeContext);
    elements.body.value = interpolateServiceCaseEmailTemplate(template.body || '', state.composeContext);
    state.subjectTouched = true;
};

const createBubble = (message) => {
    const bubble = document.createElement('article');
    const inbound = message.direction === 'inbound';
    const zeptomail = message.direction === 'zeptomail';
    bubble.className = `c360-email-bubble ${inbound ? 'c360-email-bubble--in' : 'c360-email-bubble--out'}`;
    bubble.dataset.direction = message.direction;
    bubble.dataset.messageId = String(message.id);

    const meta = document.createElement('div');
    meta.className = 'c360-email-bubble-meta';
    const who = message.source_label
        ? message.source_label
        : (inbound
            ? (message.from_name || message.from_email || 'Customer')
            : (message.to_email ? `To ${message.to_email}` : 'Outbound'));
    meta.textContent = [who, message.status_label, formatWhen(message.occurred_at)]
        .filter(Boolean)
        .join(' · ');

    const subject = document.createElement('div');
    subject.className = 'c360-email-bubble-subject';
    const subjectParts = [message.subject || '(no subject)'];
    if (zeptomail) {
        subjectParts.push('ZeptoMail', message.status_label);
    }
    subject.textContent = zeptomail
        ? subjectParts.filter(Boolean).join(' · ')
        : (message.subject || '(no subject)');

    bubble.appendChild(meta);
    bubble.appendChild(subject);

    if (message.email_bounced) {
        const bounce = document.createElement('span');
        bounce.className = 'badge text-bg-danger ms-0 mt-1';
        bounce.textContent = 'Email Bounced';
        bubble.appendChild(bounce);
    }

    if (message.preview) {
        const preview = document.createElement('div');
        preview.className = 'c360-email-bubble-preview';
        preview.textContent = message.preview;
        bubble.appendChild(preview);
    }

    if (inbound && message.can_open) {
        const openBtn = document.createElement('button');
        openBtn.type = 'button';
        openBtn.className = 'btn btn-link btn-sm px-0 c360-email-bubble-open';
        openBtn.dataset.scEmailOpenFull = String(message.id);
        openBtn.textContent = 'Read full email';
        bubble.appendChild(openBtn);
    }

    return bubble;
};

const renderThreadList = (elements, messages, { prepend = false } = {}) => {
    if (! prepend) {
        elements.threadList.innerHTML = '';
    }

    const fragment = document.createDocumentFragment();
    messages.forEach((message) => {
        if (elements.threadList.querySelector(`[data-message-id="${message.id}"][data-direction="${message.direction}"]`)) {
            return;
        }

        fragment.appendChild(createBubble(message));
    });

    if (prepend) {
        elements.threadList.prepend(fragment);
    } else {
        elements.threadList.appendChild(fragment);
    }
};

const updateLoadOlder = (elements) => {
    if (! elements.loadOlder) {
        return;
    }

    elements.loadOlder.hidden = ! state.hasMoreOlder;
};

const updateHeaderStats = (elements, payload) => {
    if (elements.metaCustomer) {
        elements.metaCustomer.textContent = payload.customer_label || 'Customer';
    }

    if (elements.metaOwner) {
        elements.metaOwner.textContent = payload.owner_label || 'Unassigned';
    }

    if (elements.lastIn) {
        elements.lastIn.textContent = payload.last_customer_email_at
            ? formatWhen(payload.last_customer_email_at)
            : '—';
    }

    if (elements.lastOut) {
        elements.lastOut.textContent = payload.last_outgoing_email_at
            ? formatWhen(payload.last_outgoing_email_at)
            : '—';
    }
};

const escapeFeedText = (value) => String(value ?? '')
    .replaceAll('&', '&amp;')
    .replaceAll('<', '&lt;')
    .replaceAll('>', '&gt;')
    .replaceAll('"', '&quot;');

const reflectOutboundEmailInConversationFeed = ({ subject, occurredAt }) => {
    const feed = document.querySelector('[data-c360-v2-feed]');

    if (! feed) {
        return;
    }

    feed.querySelector('[data-c360-feed-empty]')?.remove();

    const time = formatWhen(occurredAt) || '';
    const article = document.createElement('article');
    article.className = 'c360-v2-feed-row';
    article.dataset.c360V2FeedRow = '';
    article.innerHTML = `
        <details class="c360-feed-comm" data-c360-feed-comm>
            <summary class="c360-feed-comm-summary">
                <i class="bi bi-envelope" aria-hidden="true"></i>
                <span class="c360-feed-comm-line">Email · ${escapeFeedText(subject || 'Email')}${time ? ` · ${escapeFeedText(time)}` : ''}</span>
                <span class="c360-feed-comm-pill">Sent</span>
                <i class="bi bi-chevron-down c360-feed-comm-chevron" aria-hidden="true"></i>
            </summary>
            <div class="c360-feed-comm-details">
                <p class="mb-0 c360-feed-preview c360-feed-preview--compact">${escapeFeedText(subject || 'Email')}</p>
            </div>
        </details>
    `;

    const firstRow = feed.querySelector('[data-c360-v2-feed-row]');
    if (firstRow) {
        feed.insertBefore(article, firstRow);
    } else {
        feed.appendChild(article);
    }

    if (! feed.querySelector('[data-c360-feed-status="email"]')) {
        const status = document.createElement('p');
        status.className = 'c360-v2-feed-status mb-2';
        status.dataset.c360FeedStatus = 'email';
        status.innerHTML = `<span>Email</span> <span>Sent</span>${time ? ` <time>${escapeFeedText(time)}</time>` : ''}`;
        feed.prepend(status);
    }
};

const applyReplyState = (elements, payload) => {
    if (payload.can_compose && payload.compose_url && ! payload.reply_to_incoming_email_message_id) {
        elements.modal.dataset.replyToId = '';
        elements.modal.dataset.composeUrl = String(payload.compose_url);
        state.defaultSubject = payload.default_subject || '';
        elements.subject.value = preferDefaultSubject(
            elements.subject.value,
            state.defaultSubject,
            state.subjectTouched,
        );
        elements.replyToggle.dataset.available = 'false';
        elements.replyToggle.hidden = true;
        if (elements.composerTitle) {
            elements.composerTitle.textContent = 'New email';
        }
        if (payload.to_email) {
            elements.replyHint.textContent = `To ${payload.to_email}`;
            elements.replyHint.hidden = false;
        }
        setComposerOpen(elements, true);
        elements.replyCancel.hidden = true;

        return;
    }

    elements.modal.dataset.composeUrl = '';

    if (! payload.can_reply || ! payload.reply_to_incoming_email_message_id) {
        elements.replyToggle.dataset.available = 'false';
        elements.replyToggle.hidden = true;

        if (payload.reply_reason && Array.isArray(payload.messages) && payload.messages.length > 0) {
            elements.replyHint.textContent = 'Reply is not available for your role on this conversation.';
            elements.replyHint.hidden = false;
            elements.composer.hidden = false;
        }

        return;
    }

    if (elements.composerTitle) {
        elements.composerTitle.textContent = 'Reply';
    }
    elements.modal.dataset.replyToId = String(payload.reply_to_incoming_email_message_id);
    state.defaultSubject = payload.default_subject || '';
    elements.subject.value = preferDefaultSubject(
        elements.subject.value,
        state.defaultSubject,
        state.subjectTouched,
    );
    elements.replyToggle.dataset.available = 'true';
    elements.replyToggle.hidden = ! elements.composer.hidden;
};

const highlightMessage = (elements, messageId) => {
    if (! messageId) {
        return;
    }

    const target = elements.threadList.querySelector(`[data-message-id="${messageId}"][data-direction="inbound"]`)
        || elements.threadList.querySelector(`[data-message-id="${messageId}"]`);

    if (! target) {
        return;
    }

    target.scrollIntoView({ block: 'center' });
    highlightChannelTarget(target);
};

const markThreadRead = async (payload) => {
    if (! state.readUrl || ! payload?.latest_inbound_id) {
        clearUnreadBadge();

        return;
    }

    try {
        await fetch(state.readUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ latest_inbound_id: payload.latest_inbound_id }),
        });
    } catch {
        // Best-effort.
    }

    clearUnreadBadge();
};

export const refreshCustomer360TimelineAfterEmail = async () => {
    const section = document.querySelector('[data-customer-360-timeline-section]');
    const refreshUrl = section?.dataset?.timelineRefreshUrl?.trim() ?? '';

    if (! refreshUrl || ! section) {
        document.dispatchEvent(new CustomEvent('customer360:email-sent'));

        return;
    }

    try {
        const response = await fetch(`${refreshUrl}?offset=0`, {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (! response.ok) {
            return;
        }

        const payload = await response.json();

        if (typeof payload.html === 'string' && payload.html !== '') {
            section.outerHTML = payload.html;
            const { initUnifiedTimeline } = await import('./unified-timeline');
            initUnifiedTimeline(document.querySelector('[data-customer-360-content-host]') ?? document);
            document.dispatchEvent(new CustomEvent('customer360:timeline-refreshed'));
        }
    } catch {
        // Best-effort.
    }
};

const stopPolling = () => {
    if (state.pollTimer) {
        clearInterval(state.pollTimer);
        state.pollTimer = null;
    }
};

const pollForNewer = async () => {
    const elements = getElements();

    if (! elements || ! state.threadUrl || state.sending || document.hidden) {
        return;
    }

    const cursor = newestCursorFromMessages(state.messages);

    if (! cursor) {
        return;
    }

    try {
        const response = await fetch(buildThreadQuery(state.threadUrl, { ...cursor, limit: 50 }), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (! response.ok) {
            return;
        }

        const payload = await response.json();
        const newer = payload.messages || [];

        if (newer.length === 0) {
            return;
        }

        const stickToBottom = isNearBottom(elements.thread);
        state.messages = [...state.messages, ...newer];
        renderThreadList(elements, newer, { prepend: false });
        updateHeaderStats(elements, payload);
        applyReplyState(elements, payload);

        if (stickToBottom) {
            elements.thread.scrollTop = elements.thread.scrollHeight;
        }

        await refreshCustomer360TimelineAfterEmail();
        await markThreadRead(payload);
    } catch {
        // Ignore transient poll failures.
    }
};

const startPolling = () => {
    stopPolling();
    bindEmailPollingVisibility();

    if (document.hidden) {
        return;
    }

    state.pollTimer = window.setInterval(pollForNewer, readEmailThreadPollMs());
};

const bindEmailPollingVisibility = () => {
    if (state.visibilityBound) {
        return;
    }

    state.visibilityBound = true;

    document.addEventListener('visibilitychange', () => {
        if (document.hidden) {
            stopPolling();

            return;
        }

        if (state.threadUrl) {
            void pollForNewer();
            startPolling();
        }
    });
};

const loadOlderMessages = async (elements) => {
    if (! state.threadUrl || ! state.hasMoreOlder || state.loadingOlder) {
        return;
    }

    const cursor = oldestCursorFromMessages(state.messages);

    if (! cursor) {
        return;
    }

    state.loadingOlder = true;
    const previousHeight = elements.thread.scrollHeight;
    const previousTop = elements.thread.scrollTop;

    try {
        const response = await fetch(buildThreadQuery(state.threadUrl, { ...cursor, limit: 50 }), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (! response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const payload = await response.json();
        const older = payload.messages || [];
        state.hasMoreOlder = Boolean(payload.has_more_older);
        state.messages = [...older, ...state.messages];
        renderThreadList(elements, older, { prepend: true });
        updateLoadOlder(elements);
        elements.thread.scrollTop = elements.thread.scrollHeight - previousHeight + previousTop;
    } catch {
            notifyChannelFailure('Unable to load older messages.');
    } finally {
        state.loadingOlder = false;
    }
};

export const relocateServiceCaseEmailModalFromContent = (contentRoot) => {
    if (!(contentRoot instanceof HTMLElement)) {
        return;
    }

    const legacyModal = contentRoot.querySelector('[data-service-case-email-modal]');

    if (legacyModal instanceof HTMLElement) {
        const host = document.querySelector('[data-c360-email-modal-portal]')
            ?? (() => {
                const portal = document.createElement('div');
                portal.className = 'c360-email-modal-portal';
                portal.dataset.c360EmailModalPortal = '';
                document.body.appendChild(portal);

                return portal;
            })();

        if (legacyModal.parentElement !== host) {
            host.appendChild(legacyModal);
        }
    }

    ensureEmailModalPortal();
};

export const openServiceCaseEmailWorkspace = async ({
    threadUrl,
    readUrl = null,
    focusIncomingId = null,
    composeContext = null,
} = {}) => {
    if (! threadUrl) {
        notifyChannelFailure('Email conversation is unavailable for this case.');

        return;
    }

    if (! globalThis.bootstrap?.Modal) {
        notifyChannelFailure('Unable to open email workspace. Please refresh the page and try again.');

        return;
    }

    const elements = getElements();

    if (! elements) {
        notifyChannelFailure('Email workspace is not ready. Close and reopen Customer 360, then try again.');

        return;
    }

    const modalInstance = globalThis.bootstrap.Modal.getOrCreateInstance(elements.modal);
    state.composeContext = composeContext && typeof composeContext === 'object' ? composeContext : state.composeContext;
    state.threadUrl = threadUrl;
    state.readUrl = readUrl;
    state.focusIncomingId = focusIncomingId;
    state.messages = [];
    state.hasMoreOlder = false;
    state.subjectTouched = false;
    stopPolling();

    elements.error.hidden = true;
    elements.error.textContent = '';
    elements.loading.hidden = false;
    elements.thread.hidden = true;
    elements.empty.hidden = true;
    updateHeaderStats(elements, {});
    resetComposer(elements);
    if (elements.subtitle) {
        elements.subtitle.textContent = 'Service Case conversation';
    }

    modalInstance.show();

    try {
        const response = await fetch(buildThreadQuery(threadUrl, { limit: 50 }), {
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (! response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }

        const payload = await response.json();
        elements.loading.hidden = true;
        state.messages = payload.messages || [];
        state.hasMoreOlder = Boolean(payload.has_more_older);

        if (state.messages.length === 0) {
            elements.thread.hidden = true;
            elements.empty.hidden = false;
        } else {
            elements.empty.hidden = true;
            elements.thread.hidden = false;
            renderThreadList(elements, state.messages);
            updateLoadOlder(elements);
            elements.thread.scrollTop = elements.thread.scrollHeight;
        }

        updateHeaderStats(elements, payload);
        applyReplyState(elements, payload);
        await markThreadRead(payload);

        if (focusIncomingId) {
            highlightMessage(elements, focusIncomingId);
        }

        startPolling();
    } catch {
        elements.loading.hidden = true;
        elements.error.textContent = 'Unable to load the email conversation. Please try again.';
        elements.error.hidden = false;
    }
};

const sendReply = async (elements) => {
    const messageId = elements.modal.dataset.replyToId;
    const composeUrl = elements.modal.dataset.composeUrl || '';
    const endpoint = messageId ? replySendUrl(messageId) : composeUrl;

    if (! endpoint || ! canStartSend({ sending: state.sending, body: elements.body.value })) {
        if (! state.sending && String(elements.body.value || '').trim() === '') {
            elements.sendError.textContent = 'Write a message before sending.';
            elements.sendError.hidden = false;
            elements.body.focus();
        }

        return;
    }

    state.sending = true;
    elements.sendError.hidden = true;
    elements.send.disabled = true;

    const draftSubject = elements.subject.value;
    const draftBody = elements.body.value;

    try {
        const response = await fetch(endpoint, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({
                subject: draftSubject,
                body_html: textToHtml(draftBody),
                template_key: currentTemplateKey(elements),
            }),
        });

        const payload = await response.json().catch(() => ({}));

        if (! response.ok) {
            elements.subject.value = draftSubject;
            elements.body.value = draftBody;
            elements.sendError.textContent = payload.error || payload.message || (messageId ? 'Failed to send reply.' : 'Failed to send email.');
            elements.sendError.hidden = false;
            notifyChannelFailure(messageId ? 'Email reply failed.' : 'Email send failed.');
            elements.body.focus();

            return;
        }

        const outgoing = payload.outgoing_email_message || {};
        const bubble = {
            id: outgoing.id,
            direction: 'outbound',
            subject: draftSubject,
            preview: draftBody.slice(0, 280),
            to_email: outgoing.to_email,
            status: outgoing.status || 'sent',
            status_label: outgoing.status || 'Sent',
            occurred_at: outgoing.sent_at || new Date().toISOString(),
            can_open: false,
        };

        state.messages = [...state.messages, bubble];
        elements.empty.hidden = true;
        elements.thread.hidden = false;
        renderThreadList(elements, [bubble]);
        elements.thread.scrollTop = elements.thread.scrollHeight;
        elements.body.value = '';
        state.subjectTouched = false;
        if (messageId) {
            setComposerOpen(elements, false);
        } else if (elements.template instanceof HTMLSelectElement) {
            applyServiceCaseEmailTemplate(elements, 'blank');
        }
        reflectOutboundEmailInConversationFeed({
            subject: draftSubject,
            occurredAt: bubble.occurred_at,
        });
        notifyChannelSuccess(messageId ? 'Reply sent.' : 'Email sent.');
        await refreshCustomer360TimelineAfterEmail();
        const lastBubble = elements.threadList.lastElementChild;
        highlightChannelTarget(lastBubble);
    } catch {
        elements.subject.value = draftSubject;
        elements.body.value = draftBody;
        elements.sendError.textContent = messageId
            ? 'Failed to send reply. Please try again.'
            : 'Failed to send email. Please try again.';
        elements.sendError.hidden = false;
        notifyChannelFailure(messageId ? 'Email reply failed.' : 'Email send failed.');
        elements.body.focus();
    } finally {
        state.sending = false;
        elements.send.disabled = false;
    }
};

const resolveThreadUrlsFromDrawer = () => {
    const button = document.querySelector('[data-c360-email-open]');

    return {
        threadUrl: button?.dataset?.c360EmailThreadUrl || state.threadUrl,
        readUrl: button?.dataset?.c360EmailReadUrl || state.readUrl,
    };
};

export const initServiceCaseEmailWorkspace = () => {
    if (document.body.dataset.serviceCaseEmailWorkspaceBound === 'true') {
        return;
    }

    document.body.dataset.serviceCaseEmailWorkspaceBound = 'true';
    ensureEmailModalPortal();

    // Capture runs before the drawer panel stops the click from bubbling.
    document.body.addEventListener('click', (event) => {
        const openButton = event.target.closest('[data-c360-email-open]');

        if (openButton instanceof HTMLElement) {
            event.preventDefault();
            const contentRoot = openButton.closest('[data-customer-360-content]');
            if (contentRoot instanceof HTMLElement) {
                relocateServiceCaseEmailModalFromContent(contentRoot);
            }
            ensureEmailModalPortal();
            openServiceCaseEmailWorkspace({
                threadUrl: openButton.dataset.c360EmailThreadUrl,
                readUrl: openButton.dataset.c360EmailReadUrl,
                composeContext: readServiceCaseEmailComposeContext(openButton),
            });

            return;
        }

        const jumpButton = event.target.closest('[data-c360-email-jump]');

        if (jumpButton instanceof HTMLElement) {
            event.preventDefault();
            const urls = resolveThreadUrlsFromDrawer();
            openServiceCaseEmailWorkspace({
                threadUrl: urls.threadUrl,
                readUrl: urls.readUrl,
                focusIncomingId: jumpButton.dataset.c360EmailJump,
            });

            return;
        }

        const readFull = event.target.closest('[data-sc-email-open-full]');

        if (readFull instanceof HTMLElement) {
            event.preventDefault();
            const messageId = readFull.dataset.scEmailOpenFull;

            if (messageId) {
                openIncomingEmailModal(messageId);
            }

            return;
        }

        const elements = getElements();

        if (! elements) {
            return;
        }

        if (event.target.closest('[data-sc-email-load-older]')) {
            loadOlderMessages(elements);

            return;
        }

        if (event.target.closest('[data-sc-email-reply-toggle]')) {
            setComposerOpen(elements, true);
            elements.subject.value = preferDefaultSubject(
                elements.subject.value,
                state.defaultSubject,
                state.subjectTouched,
            );
            elements.body.focus();

            return;
        }

        if (event.target.closest('[data-sc-email-reply-cancel]')) {
            setComposerOpen(elements, false);

            return;
        }

        if (event.target.closest('[data-sc-email-send]')) {
            sendReply(elements);
        }
    }, true);

    document.body.addEventListener('change', (event) => {
        const select = event.target;

        if (! (select instanceof HTMLSelectElement) || ! select.matches('[data-sc-email-template]')) {
            return;
        }

        const elements = getElements();
        if (elements) {
            applyServiceCaseEmailTemplate(elements, select.value);
        }
    });

    document.body.addEventListener('input', (event) => {
        const target = event.target;

        if (! (target instanceof HTMLElement)) {
            return;
        }

        if (target.matches('[data-sc-email-subject]')) {
            state.subjectTouched = true;
        }
    });

    document.body.addEventListener('hidden.bs.modal', (event) => {
        if (event.target?.matches?.('[data-service-case-email-modal]')) {
            stopPolling();
        }
    });
};
