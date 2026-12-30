import { beforeEach, describe, expect, it, vi } from 'vitest';
import {
    bindSendReviewPopover,
    closeSendReviewPopovers,
    hasOpenSendReviewPopover,
    renderReviewPanel,
} from '../../resources/js/customer-360-review-request';

const productPayload = (overrides = {}) => ({
    order_code: 'RBP3060',
    delivered: true,
    can_email: true,
    has_whatsapp: true,
    products: [
        {
            product_id: '22',
            product_name: 'BluPrints SAMPANN',
            has_review_link: true,
            review_submitted: false,
            rating: null,
            sent_label: null,
        },
    ],
    google_business: null,
    ...overrides,
});

const jsonResponse = (body, status = 200) => ({
    ok: status >= 200 && status < 300,
    status,
    json: async () => body,
});

describe('customer 360 send review popover', () => {
    beforeEach(() => {
        document.body.innerHTML = '';
    });

    it('shows a reviewed badge with the returned star rating and hides send actions', () => {
        const panel = document.createElement('div');
        renderReviewPanel(panel, productPayload({
            products: [
                {
                    product_id: '11',
                    product_name: 'MFS110',
                    has_review_link: true,
                    review_submitted: true,
                    rating: 4,
                    sent_label: null,
                },
            ],
        }));

        expect(panel.textContent).toContain('Radium Box Review');
        expect(panel.textContent).toContain('✓ Reviewed · 4★');
        expect(panel.querySelector('[data-review-channel]')).toBeNull();
        expect(panel.querySelector('[data-review-channel="copy"]')).toBeNull();
    });

    it('shows the sent time pill from the audit log', () => {
        const panel = document.createElement('div');
        renderReviewPanel(panel, productPayload({
            products: [
                {
                    ...productPayload().products[0],
                    sent_label: 'Sent · 17:21',
                },
            ],
        }));

        expect(panel.textContent).toContain('Sent · 17:21');
    });

    it('renders Radium Box Review with WhatsApp and Email icon buttons only', () => {
        const panel = document.createElement('div');
        renderReviewPanel(panel, productPayload());

        expect(panel.textContent).toContain('Radium Box Review');
        expect(panel.textContent).not.toContain('BluPrints SAMPANN');
        expect(panel.querySelector('[data-review-channel="copy"]')).toBeNull();
        expect(panel.querySelector('[data-review-url]')).toBeNull();
        expect(panel.querySelector('[data-review-message]')).toBeNull();

        const whatsapp = panel.querySelector('[data-review-channel="whatsapp"]');
        const email = panel.querySelector('[data-review-channel="email"]');
        expect(whatsapp.className).toContain('btn-outline-success');
        expect(whatsapp.getAttribute('aria-label')).toBe('Send via WhatsApp');
        expect(whatsapp.querySelector('.bi-whatsapp')).not.toBeNull();
        expect(email.className).toContain('btn-outline-secondary');
        expect(email.getAttribute('aria-label')).toBe('Send via Email');
        expect(email.querySelector('.bi-envelope')).not.toBeNull();
        expect(whatsapp.textContent.trim()).toBe('');
        expect(email.textContent.trim()).toBe('');
    });

    it('shows a muted product label only when the order has multiple products', () => {
        const panel = document.createElement('div');
        renderReviewPanel(panel, productPayload({
            products: [
                productPayload().products[0],
                {
                    product_id: '33',
                    product_name: 'MFS110',
                    has_review_link: true,
                    review_submitted: false,
                    rating: null,
                    sent_label: null,
                },
            ],
        }));

        expect(panel.textContent).toContain('Radium Box Review');
        expect(panel.textContent).toContain('BluPrints SAMPANN');
        expect(panel.textContent).toContain('MFS110');
    });

    it('asks for confirmation when the shipment is not delivered and then unlocks the actions', () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const fetchImpl = vi.fn(async () => jsonResponse(productPayload({ delivered: false })));
        bindSendReviewPopover(document.body, { fetchImpl });

        document.querySelector('[data-c360-send-review]').click();

        return vi.waitFor(() => {
            expect(document.body.textContent).toContain('Shipment not marked Delivered yet — send anyway?');
            expect(document.querySelector('[data-review-channel="whatsapp"]').disabled).toBe(true);
        }).then(() => {
            document.querySelector('[data-review-confirm]').click();
            expect(document.querySelector('[data-review-channel="whatsapp"]').disabled).toBe(false);
        });
    });

    it('posts WhatsApp and Email without review URLs and never opens wa.me', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const toast = vi.fn();
        const fetchImpl = vi.fn(async (url, options = {}) => {
            if ((options.method || 'GET') === 'GET') {
                return jsonResponse(productPayload());
            }

            const body = JSON.parse(options.body);
            expect(body.signed_review_url).toBeUndefined();

            return jsonResponse({
                success: true,
                channel: body.channel,
                sent_label: 'Sent · 17:21',
                delivery_mode: body.channel === 'whatsapp' ? 'whatsapp_template' : null,
            });
        });

        bindSendReviewPopover(document.body, { fetchImpl, toast });
        document.querySelector('[data-c360-send-review]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-channel="whatsapp"]')).not.toBeNull());

        document.querySelector('[data-review-channel="whatsapp"]').click();
        await vi.waitFor(() => {
            expect(toast).toHaveBeenCalledWith('Sent on WhatsApp', 'success');
            expect(document.body.textContent).toContain('Sent · 17:21');
        });

        document.querySelector('[data-review-channel="email"]').click();
        await vi.waitFor(() => {
            const emailCall = fetchImpl.mock.calls.find((call) => JSON.parse(call[1]?.body || '{}').channel === 'email');
            expect(emailCall).toBeTruthy();
            expect(JSON.parse(emailCall[1].body).signed_review_url).toBeUndefined();
        });
    });

    it('lets the agent switch Mumbai and Delhi Google review branches and send by icon', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const fetchImpl = vi.fn(async (url, options = {}) => {
            if ((options.method || 'GET') === 'GET') {
                return jsonResponse(productPayload({
                    google_business: {
                        recommended_branch: 'mumbai',
                    },
                }));
            }

            const body = JSON.parse(options.body);

            return jsonResponse({
                success: true,
                channel: body.channel,
                sent_label: 'Sent · 17:21',
            });
        });

        bindSendReviewPopover(document.body, { fetchImpl });
        document.querySelector('[data-c360-send-review]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-google-switch="delhi"]')).not.toBeNull());

        expect(document.querySelector('[data-review-target="google"][data-review-channel="copy"]')).toBeNull();
        expect(document.querySelector('[data-review-target="google"][data-review-channel="whatsapp"] .bi-whatsapp')).not.toBeNull();
        expect(document.querySelector('[data-review-target="google"][data-review-channel="email"] .bi-envelope')).not.toBeNull();

        document.querySelector('[data-review-google-switch="delhi"]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-google-switch="delhi"]').className).toContain('btn-secondary'));

        document.querySelector('[data-review-target="google"][data-review-channel="email"]').click();
        await vi.waitFor(() => {
            const post = fetchImpl.mock.calls.find((call) => JSON.parse(call[1]?.body || '{}').target === 'google');
            expect(JSON.parse(post[1].body).google_branch).toBe('delhi');
            expect(JSON.parse(post[1].body).signed_review_url).toBeUndefined();
        });
    });

    const mountOpenReviewPopover = () => {
        document.body.innerHTML = `
            <div data-customer-360-panel>
                <div data-customer-360-content-host>
                    <div class="dropdown c360-send-review show">
                        <button type="button" data-c360-send-review data-bs-toggle="dropdown" aria-expanded="true" class="show">Review</button>
                        <div class="dropdown-menu show" data-c360-send-review-panel>
                            <button type="button" data-review-google-switch="mumbai">Mumbai</button>
                            <button type="button" data-review-channel="email">Send</button>
                        </div>
                    </div>
                    <button type="button" data-drawer-elsewhere>Elsewhere</button>
                </div>
            </div>
        `;

        return document.querySelector('[data-customer-360-content-host]');
    };

    it('closes the review popover when clicking outside it inside the drawer panel', () => {
        const root = mountOpenReviewPopover();
        bindSendReviewPopover(root);

        expect(hasOpenSendReviewPopover(root)).toBe(true);

        document.querySelector('[data-drawer-elsewhere]').dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(hasOpenSendReviewPopover(root)).toBe(false);
        expect(document.querySelector('[data-c360-send-review]').getAttribute('aria-expanded')).toBe('false');
        expect(document.querySelector('[data-c360-send-review-panel]').classList.contains('show')).toBe(false);
    });

    it('keeps the review popover open when clicking Mumbai Delhi or Send inside it', () => {
        const root = mountOpenReviewPopover();
        bindSendReviewPopover(root);

        document.querySelector('[data-review-google-switch="mumbai"]').dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(hasOpenSendReviewPopover(root)).toBe(true);

        document.querySelector('[data-review-channel="email"]').dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(hasOpenSendReviewPopover(root)).toBe(true);
        expect(document.querySelector('[data-c360-send-review-panel]').classList.contains('show')).toBe(true);
    });

    it('closes open review popovers through the exported helper', () => {
        const root = mountOpenReviewPopover();

        closeSendReviewPopovers(root);

        expect(hasOpenSendReviewPopover(root)).toBe(false);
    });
});
