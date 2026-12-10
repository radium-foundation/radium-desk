import { initCustomer360Drawer } from '../customer-360-drawer';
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

const initWaWindowCountdown = () => {
    const pill = document.getElementById('waWindowCountdown');
    if (!pill) {
        return;
    }

    updateWindowCountdown(pill);
    window.setInterval(() => updateWindowCountdown(pill), TICK_MS);
};

const initWaImageLightbox = () => {
    const lightbox = document.getElementById('waInboxImageLightbox');
    const imgEl = document.getElementById('waInboxLightboxImg');
    const openTab = document.getElementById('waInboxLightboxOpenTab');
    const messagesEl = document.getElementById('waInboxMessages');

    if (!lightbox || !imgEl || !messagesEl) {
        return;
    }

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

    messagesEl.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-wa-image-lightbox]');
        if (!trigger || !messagesEl.contains(trigger)) {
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

const initWaCustomer360Button = () => {
    const button = document.getElementById('waOpenCustomer360');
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

    input?.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        event.preventDefault();
        if (input.value.trim() === '') {
            setExpanded(false);
        }
    });

    input?.addEventListener('search', () => {
        if (input.value.trim() === '') {
            setExpanded(false);
        }
    });
};

const initWaComposerTabs = () => {
    const form = document.getElementById('waInboxComposer');
    if (!form) {
        return;
    }

    const withinWindow = form.dataset.withinWindow === '1';
    const replyActions = document.getElementById('waComposerReplyActions');
    const noteActions = document.getElementById('waComposerNoteActions');
    const tabs = document.querySelectorAll('[data-wa-composer-tab]');
    const textarea = document.getElementById('waComposerTextarea');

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
                ? 'Add an internal note (saved to Customer 360)…'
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

document.addEventListener('DOMContentLoaded', () => {
    const pageRoot = document.getElementById('whatsapp-inbox-page');
    if (!pageRoot) {
        return;
    }

    initCustomer360Drawer({
        pageRoot,
        showToast: showAppToast,
        initTooltips,
    });

    initWaWindowCountdown();
    initWaImageLightbox();
    initWaCustomer360Button();
    initWaCustomer360EnterShortcut();
    initWaInboxSearchToggle();
    initWaComposerTabs();
});