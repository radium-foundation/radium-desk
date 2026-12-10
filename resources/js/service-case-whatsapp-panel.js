/**
 * WhatsApp channel panel — consistent header chrome; opens wa.me, Desk inbox, or Interakt.
 */
export const relocateServiceCaseWhatsAppPanel = (contentRoot = null) => {
    const panel = (contentRoot instanceof HTMLElement
        ? contentRoot.querySelector('[data-service-case-whatsapp-panel]')
        : null)
        ?? document.querySelector('[data-service-case-whatsapp-panel]');

    if (! (panel instanceof HTMLElement)) {
        return null;
    }

    let host = document.querySelector('[data-c360-whatsapp-modal-portal]');
    if (! (host instanceof HTMLElement)) {
        host = document.createElement('div');
        host.className = 'c360-whatsapp-modal-portal';
        host.dataset.c360WhatsappModalPortal = '';
        document.body.appendChild(host);
    } else if (host.parentElement !== document.body) {
        document.body.appendChild(host);
    }

    const previous = host.querySelector('[data-service-case-whatsapp-panel]');
    if (previous instanceof HTMLElement && previous !== panel) {
        previous.remove();
    }

    if (panel.parentElement !== host) {
        host.appendChild(panel);
    }

    return panel;
};

export const openServiceCaseWhatsAppPanel = ({
    customer = 'Customer',
    owner = 'Unassigned',
    lastIn = '—',
    lastOut = '—',
    waUrl = '',
    inboxUrl = '',
    interaktUrl = '',
} = {}) => {
    const modal = relocateServiceCaseWhatsAppPanel();

    if (! modal || ! globalThis.bootstrap?.Modal) {
        return;
    }

    const setText = (selector, value) => {
        const el = modal.querySelector(selector);
        if (el) {
            el.textContent = value || '—';
        }
    };

    setText('[data-c360-whatsapp-meta-customer]', customer || 'Customer');
    setText('[data-c360-whatsapp-meta-owner]', owner || 'Unassigned');
    setText('[data-c360-whatsapp-meta-last-in]', lastIn || '—');
    setText('[data-c360-whatsapp-meta-last-out]', lastOut || '—');

    const blankMeta = (value) => {
        const text = String(value ?? '').trim();

        return text === '' || text === '—' || text === '-' || text === '–';
    };
    const showActivity = ! blankMeta(lastIn) || ! blankMeta(lastOut);

    modal.querySelectorAll('[data-c360-whatsapp-meta-activity]').forEach((item) => {
        item.hidden = ! showActivity;
    });

    const waLink = modal.querySelector('[data-c360-whatsapp-wa-link]');
    const inboxLink = modal.querySelector('[data-c360-whatsapp-inbox-link]');
    const interaktLink = modal.querySelector('[data-c360-whatsapp-interakt-link]');

    if (waLink instanceof HTMLAnchorElement) {
        if (waUrl) {
            waLink.href = waUrl;
            waLink.hidden = false;
        } else {
            waLink.removeAttribute('href');
            waLink.hidden = true;
        }
    }

    if (inboxLink instanceof HTMLAnchorElement) {
        if (inboxUrl) {
            inboxLink.href = inboxUrl;
            inboxLink.hidden = false;
        } else {
            inboxLink.removeAttribute('href');
            inboxLink.hidden = true;
        }
    }

    if (interaktLink instanceof HTMLAnchorElement) {
        if (interaktUrl) {
            interaktLink.href = interaktUrl;
            interaktLink.hidden = false;
        } else {
            interaktLink.removeAttribute('href');
            interaktLink.hidden = true;
        }
    }

    globalThis.bootstrap.Modal.getOrCreateInstance(modal).show();
};

export const initServiceCaseWhatsAppPanel = () => {
    if (document.body.dataset.serviceCaseWhatsAppPanelBound === 'true') {
        return;
    }

    document.body.dataset.serviceCaseWhatsAppPanelBound = 'true';
    relocateServiceCaseWhatsAppPanel();

    // Capture runs before the drawer panel stops the click from bubbling.
    document.body.addEventListener('click', (event) => {
        const openButton = event.target.closest('[data-c360-whatsapp-open]');

        if (! (openButton instanceof HTMLElement)) {
            return;
        }

        const inboxUrl = String(openButton.dataset.c360WhatsappInboxUrl ?? '').trim();
        const directInbox = openButton.dataset.c360WhatsappDirectInbox === '1';

        if (directInbox && inboxUrl !== '') {
            event.preventDefault();
            globalThis.location.assign(inboxUrl);

            return;
        }

        event.preventDefault();
        openServiceCaseWhatsAppPanel({
            customer: openButton.dataset.c360WhatsappCustomer,
            owner: openButton.dataset.c360WhatsappOwner,
            lastIn: openButton.dataset.c360WhatsappLastIn,
            lastOut: openButton.dataset.c360WhatsappLastOut,
            waUrl: openButton.dataset.c360WhatsappWaUrl,
            inboxUrl,
            interaktUrl: openButton.dataset.c360WhatsappInteraktUrl,
        });
    }, true);
};
