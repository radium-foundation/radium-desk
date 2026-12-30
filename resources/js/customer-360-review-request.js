const text = (value) => (typeof value === 'string' ? value : '');

const element = (tag, attributes = {}, label = '') => {
    const node = document.createElement(tag);

    Object.entries(attributes).forEach(([key, value]) => {
        if (value === null || value === undefined || value === false) {
            return;
        }

        if (key === 'dataset' && value && typeof value === 'object') {
            Object.entries(value).forEach(([dataKey, dataValue]) => {
                node.dataset[dataKey] = String(dataValue);
            });

            return;
        }

        if (key === 'disabled' && value === true) {
            node.disabled = true;

            return;
        }

        node.setAttribute(key, String(value));
    });

    if (label !== '') {
        node.textContent = label;
    }

    return node;
};

const iconActionButton = (channel, product, disabled) => {
    const isWhatsApp = channel === 'whatsapp';
    const button = element('button', {
        type: 'button',
        class: isWhatsApp ? 'btn btn-sm btn-outline-success' : 'btn btn-sm btn-outline-secondary',
        disabled,
        title: isWhatsApp ? 'Send via WhatsApp' : 'Send via Email',
        'aria-label': isWhatsApp ? 'Send via WhatsApp' : 'Send via Email',
        dataset: {
            reviewChannel: channel,
            reviewTarget: product.target || 'product',
            reviewProductId: product.product_id || '',
            reviewGoogleBranch: product.google_branch || '',
        },
    });
    const icon = document.createElement('i');
    icon.className = isWhatsApp ? 'bi bi-whatsapp' : 'bi bi-envelope';
    icon.setAttribute('aria-hidden', 'true');
    button.append(icon);

    return button;
};

export const renderReviewPanel = (panel, payload, { confirmed = false } = {}) => {
    panel.replaceChildren();

    const products = Array.isArray(payload?.products) ? payload.products : [];
    const needsConfirmation = payload?.delivered === false && !confirmed;

    if (needsConfirmation) {
        const warning = element('p', { class: 'small mb-2' }, 'Shipment not marked Delivered yet — send anyway?');
        warning.dataset.reviewGuard = '1';
        panel.append(warning, element('button', {
            type: 'button',
            class: 'btn btn-sm btn-outline-warning mb-2',
            dataset: { reviewConfirm: '1' },
        }, 'Send anyway'));
    }

    if (products.length === 0 && !payload?.google_business) {
        panel.append(element('p', { class: 'small text-muted mb-0' }, 'No product review links are available for this order.'));

        return;
    }

    products.forEach((product) => {
        const row = element('div', { class: 'c360-send-review__row' });
        const title = element('div', { class: 'd-flex flex-wrap align-items-center gap-2' });
        title.append(element('span', { class: 'fw-semibold small' }, 'Radium Box Review'));

        if (products.length > 1) {
            title.append(element('span', { class: 'small text-muted' }, text(product.product_name) || 'Product'));
        }

        if (product.review_submitted === true) {
            const badge = product.rating
                ? `✓ Reviewed · ${product.rating}★`
                : '✓ Reviewed';
            title.append(element('span', { class: 'badge text-bg-success' }, badge));
        }

        if (text(product.sent_label) !== '') {
            title.append(element('span', { class: 'c360-send-review__sent' }, product.sent_label));
        }

        row.append(title);

        if (product.review_submitted !== true && product.has_review_link === true) {
            const actions = element('div', { class: 'd-flex flex-wrap gap-1' });
            const locked = needsConfirmation;
            actions.append(
                iconActionButton('whatsapp', product, locked || payload?.has_whatsapp !== true),
                iconActionButton('email', product, locked || payload?.can_email !== true),
            );
            row.append(actions);
        }

        panel.append(row);
    });

    if (payload?.google_business && typeof payload.google_business === 'object') {
        const google = payload.google_business;
        const row = element('div', { class: 'c360-send-review__row' });
        const title = element('div', { class: 'd-flex flex-wrap align-items-center gap-2' });
        title.append(element('span', { class: 'fw-semibold small' }, 'Google Review'));
        if (text(google.sent_label) !== '') {
            title.append(element('span', { class: 'c360-send-review__sent' }, google.sent_label));
        }
        const branchWrap = element('div', { class: 'd-flex flex-wrap gap-1' });
        const selectedBranch = text(google.selected_branch) || text(google.recommended_branch) || 'mumbai';
        ['mumbai', 'delhi'].forEach((branch) => {
            const button = element('button', {
                type: 'button',
                class: selectedBranch === branch ? 'btn btn-sm btn-secondary' : 'btn btn-sm btn-outline-secondary',
                dataset: { reviewGoogleSwitch: branch },
            }, branch === 'mumbai' ? 'Mumbai' : 'Delhi');
            branchWrap.append(button);
        });
        const actions = element('div', { class: 'd-flex flex-wrap gap-1' });
        const googleProduct = {
            target: 'google',
            google_branch: selectedBranch,
        };
        const locked = needsConfirmation;
        actions.append(
            iconActionButton('whatsapp', googleProduct, locked || payload?.has_whatsapp !== true),
            iconActionButton('email', googleProduct, locked || payload?.can_email !== true),
        );
        row.append(title, branchWrap, actions);
        panel.append(row);
    }
};

const dropdownSelector = '.c360-send-review, .c360-shipment-overflow';

const dropdownTrigger = (host) => host?.querySelector('[data-bs-toggle="dropdown"], [data-c360-send-review]');

const dropdownMenu = (host) => host?.querySelector('.dropdown-menu, [data-c360-send-review-panel]');

const dropdownIsOpen = (host) => {
    if (!(host instanceof Element)) {
        return false;
    }

    const trigger = dropdownTrigger(host);
    const menu = dropdownMenu(host);

    return host.classList.contains('show')
        || trigger?.classList.contains('show')
        || trigger?.getAttribute('aria-expanded') === 'true'
        || menu?.classList.contains('show');
};

const hideDropdownHost = (host) => {
    if (!(host instanceof Element)) {
        return;
    }

    const trigger = dropdownTrigger(host);
    const menu = dropdownMenu(host);

    if (trigger instanceof HTMLElement) {
        globalThis.bootstrap?.Dropdown?.getInstance(trigger)?.hide();
        trigger.classList.remove('show');
        trigger.setAttribute('aria-expanded', 'false');
    }

    host.classList.remove('show');
    menu?.classList.remove('show');
};

export const hasOpenSendReviewPopover = (root) => {
    if (!(root instanceof Element) && root !== document) {
        return false;
    }

    const scope = root instanceof Element ? root : document;

    return Array.from(scope.querySelectorAll(dropdownSelector)).some((host) => dropdownIsOpen(host))
        || Boolean(scope.querySelector('.dropdown-menu.show'));
};

export const closeSendReviewPopovers = (root) => {
    if (!(root instanceof Element) && root !== document) {
        return;
    }

    const scope = root instanceof Element ? root : document;

    scope.querySelectorAll(dropdownSelector).forEach((host) => hideDropdownHost(host));
    scope.querySelectorAll('.dropdown-menu.show').forEach((menu) => {
        const host = menu.closest('.dropdown') ?? menu.parentElement;
        hideDropdownHost(host);
        menu.classList.remove('show');
    });
};

const closeDropdownsOutsideClick = (root, event) => {
    if (!(event.target instanceof Element)) {
        return;
    }

    root.querySelectorAll(dropdownSelector).forEach((host) => {
        if (!dropdownIsOpen(host) || host.contains(event.target)) {
            return;
        }

        hideDropdownHost(host);
    });
};

const bindC360DropdownDismiss = (root) => {
    if (!(root instanceof Element) || root.dataset.c360DropdownDismissBound === '1') {
        return;
    }

    root.dataset.c360DropdownDismissBound = '1';
    root.addEventListener('click', (event) => {
        closeDropdownsOutsideClick(root, event);
    });
};

const csrfToken = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const readJson = async (response) => {
    try {
        return await response.json();
    } catch {
        return {};
    }
};

export const bindSendReviewPopover = (root, {
    fetchImpl = globalThis.fetch.bind(globalThis),
    toast = null,
} = {}) => {
    bindC360DropdownDismiss(root);

    root.querySelectorAll('[data-c360-send-review]').forEach((button) => {
        const host = button.closest('.c360-send-review');
        const panel = host?.querySelector('[data-c360-send-review-panel]');
        const linksUrl = button.getAttribute('data-review-links-url') ?? '';
        const requestUrl = button.getAttribute('data-review-request-url') ?? '';

        if (!panel || linksUrl === '' || requestUrl === '' || button.dataset.reviewBound === '1') {
            return;
        }

        button.dataset.reviewBound = '1';
        let payload = null;
        let confirmed = false;
        let inFlight = false;

        const paint = () => {
            if (!payload) {
                return;
            }

            renderReviewPanel(panel, payload, { confirmed });
        };

        const load = async () => {
            if (button.dataset.reviewLoaded === '1' || inFlight) {
                return;
            }

            inFlight = true;
            panel.replaceChildren(element('p', { class: 'small text-muted mb-0' }, 'Loading review links…'));

            try {
                const response = await fetchImpl(linksUrl, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                const body = await readJson(response);

                if (!response.ok) {
                    panel.replaceChildren(element('p', { class: 'small text-muted mb-0' }, text(body.message) || 'Review links are temporarily unavailable.'));

                    return;
                }

                payload = body;
                button.dataset.reviewLoaded = '1';
                paint();
            } catch {
                panel.replaceChildren(element('p', { class: 'small text-muted mb-0' }, 'Review links are temporarily unavailable.'));
            } finally {
                inFlight = false;
            }
        };

        button.addEventListener('click', () => {
            load();
        });

        panel.addEventListener('click', async (event) => {
            const confirm = event.target.closest('[data-review-confirm]');
            if (confirm) {
                confirmed = true;
                paint();

                return;
            }

            const branchButton = event.target.closest('[data-review-google-switch]');
            if (branchButton && payload?.google_business) {
                payload.google_business.selected_branch = branchButton.dataset.reviewGoogleSwitch || 'mumbai';
                paint();

                return;
            }

            const action = event.target.closest('[data-review-channel]');
            if (!action || action.disabled || inFlight || !payload) {
                return;
            }

            const channel = action.dataset.reviewChannel || '';

            inFlight = true;
            action.disabled = true;

            try {
                const response = await fetchImpl(requestUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        ...(csrfToken() ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
                    },
                    credentials: 'same-origin',
                    body: JSON.stringify({
                        channel,
                        target: action.dataset.reviewTarget || 'product',
                        product_id: action.dataset.reviewProductId || null,
                        google_branch: action.dataset.reviewGoogleBranch || null,
                        confirm_undelivered: payload.delivered === false,
                    }),
                });
                const body = await readJson(response);

                if (response.status === 409 && body.needs_confirmation) {
                    confirmed = false;
                    paint();
                    toast?.(body.message || 'Shipment not marked Delivered yet — send anyway?', 'warning');

                    return;
                }

                if (!response.ok) {
                    toast?.(text(body.message) || 'The review request could not be sent.', 'danger');
                    action.disabled = false;

                    return;
                }

                const sentLabel = text(body.sent_label);
                if (sentLabel !== '') {
                    const productId = action.dataset.reviewProductId || '';
                    if ((action.dataset.reviewTarget || 'product') === 'google' && payload.google_business) {
                        payload.google_business.sent_label = sentLabel;
                    }

                    payload.products = (payload.products || []).map((product) => (
                        String(product.product_id) === productId
                            ? { ...product, sent_label: sentLabel }
                            : product
                    ));
                }

                paint();
                toast?.(
                    channel === 'email'
                        ? 'Review request emailed to the customer.'
                        : 'Sent on WhatsApp',
                    'success',
                );
            } catch {
                toast?.('The review request could not be sent.', 'danger');
                action.disabled = false;
            } finally {
                inFlight = false;
            }
        });
    });
};
