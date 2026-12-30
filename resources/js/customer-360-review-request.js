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

const actionButton = (label, channel, product, disabled) => element('button', {
    type: 'button',
    class: 'btn btn-sm btn-outline-secondary',
    disabled,
    dataset: {
        reviewChannel: channel,
        reviewTarget: product.target || 'product',
        reviewProductId: product.product_id || '',
        reviewUrl: product.signed_review_url || product.url || '',
        reviewMessage: product.message || '',
        reviewGoogleBranch: product.google_branch || '',
    },
}, label);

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
        title.append(element('span', { class: 'fw-semibold small' }, text(product.product_name) || 'Product'));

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

        if (product.review_submitted !== true && text(product.signed_review_url) !== '') {
            const actions = element('div', { class: 'd-flex flex-wrap gap-1' });
            const locked = needsConfirmation;
            actions.append(
                actionButton('WhatsApp', 'whatsapp', product, locked || payload?.has_whatsapp !== true),
                actionButton('Email', 'email', product, locked || payload?.can_email !== true),
                actionButton('Copy', 'copy', product, locked),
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
        const branchUrl = selectedBranch === 'delhi' ? (google.delhi_url || google.url) : (google.mumbai_url || google.url);
        const branchMessage = selectedBranch === 'delhi' ? (google.delhi_message || google.message) : (google.mumbai_message || google.message);
        const actions = element('div', { class: 'd-flex flex-wrap gap-1' });
        const googleProduct = {
            target: 'google',
            url: branchUrl,
            message: branchMessage,
            google_branch: selectedBranch,
        };
        const locked = needsConfirmation;
        actions.append(
            actionButton('WhatsApp', 'whatsapp', googleProduct, locked || payload?.has_whatsapp !== true),
            actionButton('Copy', 'copy', googleProduct, locked),
        );
        row.append(title, branchWrap, actions);
        panel.append(row);
    }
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
    clipboard = globalThis.navigator?.clipboard,
    openUrl = (url) => globalThis.open(url, '_blank', 'noopener,noreferrer'),
    toast = null,
} = {}) => {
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
            const message = action.dataset.reviewMessage || '';

            if (channel === 'copy') {
                try {
                    await clipboard?.writeText(message);
                } catch {
                    toast?.('The review message could not be copied.', 'danger');

                    return;
                }
            }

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
                        signed_review_url: action.dataset.reviewUrl || null,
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

                if (channel === 'whatsapp' && text(body.whatsapp_url) !== '') {
                    openUrl(body.whatsapp_url);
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
                const deliveredOnWhatsApp = channel === 'whatsapp' && text(body.whatsapp_url) === '';
                toast?.(
                    channel === 'email'
                        ? 'Review request emailed to the customer.'
                        : (deliveredOnWhatsApp ? 'Sent on WhatsApp' : 'Review request recorded.'),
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
