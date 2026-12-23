import { initCustomer360Drawer } from '../customer-360-drawer';
import { initUniversalSearch } from '../universal-search';
import { initWhatsAppInboxLive } from '../whatsapp-inbox-live';
import { initInboxThreadSwap } from '../inbox-thread-swap';
import { initWaComposerControls } from '../whatsapp-inbox-composer';
import {
    initInboxInboundHindiTranslate,
    initInboxReplyTranslate,
    rehydrateInboxInboundTranslations,
} from '../inbox-reply-translate';
import { initTooltips } from '../tooltips';
import { showAppToast } from '../core/toast';

const FOUR_HOURS_MS = 4 * 60 * 60 * 1000;
const TICK_MS = 60 * 1000;

const updateWindowCountdown = (pill) => {
    if (!pill) {
        return;
    }

    const expiresRaw = pill.getAttribute('data-wa-window-expires-at');
    if (!expiresRaw) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const expiresAt = Date.parse(expiresRaw);
    if (Number.isNaN(expiresAt)) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const remainingMs = expiresAt - Date.now();
    if (remainingMs <= 0) {
        pill.textContent = 'Expired';
        pill.classList.remove('is-ok', 'is-warning');
        pill.classList.add('is-expired');

        return;
    }

    const totalMinutes = Math.floor(remainingMs / 60000);
    const hours = Math.floor(totalMinutes / 60);
    const minutes = totalMinutes % 60;
    let label = '⏱ ';
    if (hours >= 1) {
        label += `${hours}h ${minutes}m`;
    } else {
        label += `${minutes}m`;
    }

    pill.textContent = label;
    pill.classList.remove('is-ok', 'is-warning', 'is-expired');
    pill.classList.add(remainingMs >= FOUR_HOURS_MS ? 'is-ok' : 'is-warning');
};

let waWindowCountdownTimer = null;
let waImageLightboxBound = false;

const initWaWindowCountdown = (pageRoot) => {
    const pill = pageRoot.querySelector('#waWindowCountdown');
    if (!pill) {
        return;
    }

    if (waWindowCountdownTimer !== null) {
        window.clearInterval(waWindowCountdownTimer);
    }

    updateWindowCountdown(pill);
    waWindowCountdownTimer = window.setInterval(() => updateWindowCountdown(pill), TICK_MS);
};

const initWaImageLightbox = (pageRoot) => {
    const lightbox = document.getElementById('waInboxImageLightbox');
    const imgEl = document.getElementById('waInboxLightboxImg');
    const openTab = document.getElementById('waInboxLightboxOpenTab');

    if (!lightbox || !imgEl || waImageLightboxBound) {
        return;
    }

    waImageLightboxBound = true;

    let lastFocus = null;

    const closeLightbox = () => {
        lightbox.hidden = true;
        imgEl.removeAttribute('src');
        if (openTab) {
            openTab.setAttribute('href', '#');
        }
        document.body.classList.remove('wa-inbox-lightbox-open');
        if (lastFocus && typeof lastFocus.focus === 'function') {
            lastFocus.focus();
        }
        lastFocus = null;
    };

    const openLightbox = (src) => {
        if (!src) {
            return;
        }

        lastFocus = document.activeElement instanceof HTMLElement ? document.activeElement : null;
        imgEl.src = src;
        if (openTab) {
            openTab.href = src;
        }
        lightbox.hidden = false;
        document.body.classList.add('wa-inbox-lightbox-open');
        lightbox.querySelector('[data-wa-lightbox-close]')?.focus();
    };

    pageRoot.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-wa-image-lightbox]');
        if (!trigger || !pageRoot.contains(trigger)) {
            return;
        }

        event.preventDefault();
        const src = trigger.getAttribute('data-image-src')
            || trigger.querySelector('img')?.getAttribute('src')
            || '';
        openLightbox(src);
    });

    lightbox.addEventListener('click', (event) => {
        if (event.target.closest('[data-wa-lightbox-close]')) {
            event.preventDefault();
            closeLightbox();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || lightbox.hidden) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        closeLightbox();
    });
};

const isWaInboxThreadLink = (element) => element instanceof HTMLAnchorElement
    && element.classList.contains('wa-inbox-thread');

const isWaInboxTypingTarget = (element) => {
    if (!(element instanceof HTMLElement)) {
        return false;
    }

    if (isWaInboxThreadLink(element)) {
        return false;
    }

    if (element === document.body) {
        return false;
    }

    const tag = element.tagName;
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') {
        return true;
    }

    if (tag === 'BUTTON' || tag === 'A') {
        return true;
    }

    return element.isContentEditable;
};

const canWaInboxEnterOpenCustomer360 = (element) => {
    if (!(element instanceof HTMLElement)) {
        return element === null;
    }

    if (element === document.body || isWaInboxThreadLink(element)) {
        return true;
    }

    return ! isWaInboxTypingTarget(element);
};

const isWaInboxOverlayOpen = () => {
    const lightbox = document.getElementById('waInboxImageLightbox');
    if (lightbox && !lightbox.hidden) {
        return true;
    }

    const drawer = document.querySelector('[data-customer-360-drawer].is-open');
    if (drawer) {
        return true;
    }

    const templatesPanel = document.getElementById('waTemplatesPanel');
    if (templatesPanel && !templatesPanel.hidden) {
        return true;
    }

    if (document.querySelector('.modal.show, [role="dialog"]:not([hidden])')) {
        return true;
    }

    return false;
};

const openWaCustomer360FromButton = (button) => {
    const incidentId = button.getAttribute('data-incident-id');
    if (!incidentId) {
        return;
    }

    const referenceLabel = button.getAttribute('data-reference-label') ?? '';

    document.dispatchEvent(new CustomEvent('customer360:open', {
        detail: {
            incidentId,
            referenceLabel,
        },
    }));
};

const initWaCustomer360Button = (pageRoot) => {
    const button = pageRoot.querySelector('#waOpenCustomer360');
    if (!button) {
        return;
    }

    button.addEventListener('click', () => {
        openWaCustomer360FromButton(button);
    });
};

const initWaCustomer360EnterShortcut = () => {
    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Enter' || event.defaultPrevented) {
            return;
        }

        if (! canWaInboxEnterOpenCustomer360(document.activeElement)) {
            return;
        }

        if (isWaInboxOverlayOpen()) {
            return;
        }

        const button = document.getElementById('waOpenCustomer360');
        if (!button || button.disabled) {
            return;
        }

        event.preventDefault();
        openWaCustomer360FromButton(button);
    });
};

const loadedMediaHtml = (url, kind) => {
    if (kind === 'image') {
        return '<button type="button" class="wa-inbox-media-img-btn" data-wa-image-lightbox data-image-src="'
            + url
            + '"><img src="'
            + url
            + '" class="wa-inbox-media-img" alt="WhatsApp media"></button>';
    }
    if (kind === 'video') {
        return '<video controls autoplay playsinline class="wa-inbox-media-video" src="' + url + '"></video>';
    }
    if (kind === 'audio') {
        return '<audio controls autoplay class="wa-inbox-media-audio" src="' + url + '"></audio>';
    }

    return '';
};

const initWaMediaLoadDelegation = (pageRoot) => {
    if (pageRoot.dataset.waMediaDelegateBound === '1') {
        return;
    }

    pageRoot.dataset.waMediaDelegateBound = '1';

    pageRoot.addEventListener('click', (event) => {
        const btn = event.target.closest('[data-wa-load-media]');
        if (!btn || !pageRoot.contains(btn)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const url = btn.getAttribute('data-media-url');
        const kind = btn.getAttribute('data-media-kind');
        if (!url || !kind) {
            return;
        }

        const placeholder = btn.matches('.wa-inbox-media-placeholder--load')
            ? btn
            : btn.closest('.wa-inbox-media-placeholder');
        if (!placeholder) {
            return;
        }

        const mount = document.createElement('div');
        mount.innerHTML = loadedMediaHtml(url, kind);
        const node = mount.firstElementChild;
        if (node) {
            placeholder.replaceWith(node);
        }
    });
};

const initInboxSearchClear = ({
    form,
    input,
    clearButton,
    onClearNavigate,
}) => {
    if (!form || !input || !clearButton) {
        return;
    }

    const syncClearVisibility = () => {
        const hasValue = input.value.trim() !== '';
        clearButton.classList.toggle('d-none', !hasValue);
    };

    syncClearVisibility();
    input.addEventListener('input', syncClearVisibility);

    clearButton.addEventListener('click', () => {
        input.value = '';
        syncClearVisibility();
        if (typeof onClearNavigate === 'function') {
            onClearNavigate();
        } else {
            form.requestSubmit();
        }
    });

    input.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        event.preventDefault();
        input.value = '';
        syncClearVisibility();
        if (typeof onClearNavigate === 'function') {
            onClearNavigate();
        } else {
            form.requestSubmit();
        }
    });
};

const initWaInboxSearchToggle = () => {
    const toggle = document.getElementById('waInboxSearchToggle');
    const panel = document.getElementById('waInboxSearchPanel');
    const input = document.getElementById('waInboxSearchInput');

    if (!toggle || !panel) {
        return;
    }

    const setExpanded = (expanded) => {
        panel.classList.toggle('is-collapsed', !expanded);
        toggle.classList.toggle('is-active', expanded);
        toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
        if (expanded) {
            input?.focus();
        }
    };

    toggle.addEventListener('click', () => {
        setExpanded(panel.classList.contains('is-collapsed'));
    });

    input?.addEventListener('search', () => {
        if (input.value.trim() === '') {
            setExpanded(false);
        }
    });
};

const initWaComposerTabs = (pageRoot) => {
    const form = pageRoot.querySelector('#waInboxComposer');
    if (!form) {
        return;
    }

    const withinWindow = form.dataset.withinWindow === '1';
    const replyActions = pageRoot.querySelector('#waComposerReplyActions');
    const noteActions = pageRoot.querySelector('#waComposerNoteActions');
    const tabs = pageRoot.querySelectorAll('[data-wa-composer-tab]');
    const textarea = pageRoot.querySelector('#waComposerTextarea');

    const setMode = (mode) => {
        form.dataset.composerMode = mode;
        tabs.forEach((tab) => {
            const active = tab.getAttribute('data-wa-composer-tab') === mode;
            tab.classList.toggle('is-active', active);
            tab.setAttribute('aria-selected', active ? 'true' : 'false');
        });

        replyActions?.classList.toggle('d-none', mode !== 'reply');
        noteActions?.classList.toggle('d-none', mode !== 'note');

        if (textarea) {
            textarea.placeholder = mode === 'note'
                ? 'Add an internal note…'
                : 'Type a reply…  /';
        }
    };

    tabs.forEach((tab) => {
        tab.addEventListener('click', () => {
            if (tab.disabled) {
                return;
            }

            setMode(tab.getAttribute('data-wa-composer-tab') || 'reply');
        });
    });

    setMode(withinWindow ? 'reply' : 'note');
};

const reloadWaInboxPane = async (pageRoot) => {
    const shell = pageRoot.querySelector('.wa-inbox-shell');
    const currentPane = shell?.querySelector('section.wa-inbox-chat');
    if (!shell || !currentPane) {
        window.location.reload();

        return;
    }

    const response = await fetch(window.location.href, {
        credentials: 'same-origin',
        headers: {
            Accept: 'text/html',
            'X-Inbox-Partial': '1',
            'X-Requested-With': 'XMLHttpRequest',
        },
    });

    if (!response.ok) {
        throw new Error('pane reload failed');
    }

    const html = await response.text();
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const nextPane = doc.querySelector('section.wa-inbox-chat');
    if (!nextPane) {
        throw new Error('pane missing');
    }

    currentPane.replaceWith(nextPane);
    bindWhatsAppInboxRightPane(pageRoot);
};

const initWaSecondaryContactLinkDelegation = (pageRoot) => {
    if (pageRoot.dataset.waSecondaryLinkBound === '1') {
        return;
    }

    pageRoot.dataset.waSecondaryLinkBound = '1';
    const csrf = pageRoot.dataset.csrf ?? '';

    pageRoot.addEventListener('click', async (event) => {
        const linkBtn = event.target.closest('[data-wa-secondary-link]');
        const unlinkBtn = event.target.closest('[data-wa-secondary-unlink]');
        const button = linkBtn ?? unlinkBtn;
        if (!button || !pageRoot.contains(button)) {
            return;
        }

        event.preventDefault();

        try {
            if (linkBtn) {
                const orderCode = window.prompt('Enter Order ID (e.g. RDS10713)');
                if (!orderCode || orderCode.trim() === '') {
                    return;
                }

                const response = await fetch(linkBtn.getAttribute('data-link-url') ?? '', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ order_code: orderCode.trim() }),
                });

                if (response.status === 422) {
                    showAppToast('No order matches that Order ID.');

                    return;
                }

                if (!response.ok) {
                    throw new Error('link failed');
                }
            } else if (unlinkBtn) {
                const linkedOrderId = unlinkBtn.getAttribute('data-linked-order-id') ?? '';
                if (!window.confirm(`Unlink this secondary number from ${linkedOrderId}?`)) {
                    return;
                }

                const response = await fetch(unlinkBtn.getAttribute('data-unlink-url') ?? '', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (!response.ok) {
                    throw new Error('unlink failed');
                }
            }

            await reloadWaInboxPane(pageRoot);
        } catch {
            showAppToast('Could not update secondary link. Please try again.');
        }
    });
};

const bindWhatsAppInboxRightPane = (pageRoot) => {
    initWaWindowCountdown(pageRoot);
    initWaCustomer360Button(pageRoot);
    initWaComposerTabs(pageRoot);
    initWaComposerControls(pageRoot, {
        onNoteSaved: () => reloadWaInboxPane(pageRoot),
    });
    initInboxReplyTranslate(pageRoot);
    rehydrateInboxInboundTranslations(pageRoot);
};

document.addEventListener('DOMContentLoaded', () => {
    const pageRoot = document.getElementById('whatsapp-inbox-page');
    if (!pageRoot) {
        return;
    }

    const customer360Drawer = initCustomer360Drawer({
        pageRoot,
        showToast: showAppToast,
        initTooltips,
    });

    initUniversalSearch({
        showToast: showAppToast,
        dashboardIntegration: null,
        inboxIntegration: {
            openDrawer: (incidentId, referenceLabel, options) => (
                options?.historicalInvoice
                    ? customer360Drawer?.open(incidentId, referenceLabel, options)
                    : customer360Drawer?.open(incidentId, referenceLabel)
            ),
        },
    });

    initWhatsAppInboxLive(pageRoot);
    initInboxInboundHindiTranslate(pageRoot);

    initWaCustomer360EnterShortcut();
    initWaInboxSearchToggle();
    initWaMediaLoadDelegation(pageRoot);
    initInboxSearchClear({
        form: document.getElementById('waInboxSearchPanel'),
        input: document.getElementById('waInboxSearchInput'),
        clearButton: document.getElementById('waInboxSearchClear'),
        onClearNavigate: () => {
            const form = document.getElementById('waInboxSearchPanel');
            if (!form) {
                return;
            }
            const qInput = form.querySelector('input[name="q"]');
            if (qInput instanceof HTMLInputElement) {
                qInput.remove();
            }
            const url = new URL(form.action, window.location.origin);
            const formData = new FormData(form);
            formData.delete('q');
            formData.forEach((value, key) => {
                if (value !== '') {
                    url.searchParams.set(key, String(value));
                }
            });
            url.searchParams.set('needs_reply', '1');
            url.searchParams.delete('q');
            window.location.assign(url.toString());
        },
    });
    initWaImageLightbox(pageRoot);
    initWaSecondaryContactLinkDelegation(pageRoot);
    bindWhatsAppInboxRightPane(pageRoot);

    initInboxThreadSwap({
        pageRoot,
        onPaneSwapped: () => {
            bindWhatsAppInboxRightPane(pageRoot);
        },
    });
});