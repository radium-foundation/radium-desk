import { beforeEach, describe, expect, it, vi } from 'vitest';
import { bindSendReviewPopover, renderReviewPanel } from '../../resources/js/customer-360-review-request';

const REVIEW_URL = 'https://radiumbox.com/review/order/abc123';

const productPayload = (overrides = {}) => ({
    order_code: 'RBP3060',
    delivered: true,
    can_email: true,
    has_whatsapp: true,
    products: [
        {
            product_id: '22',
            product_name: 'BluPrints SAMPANN',
            signed_review_url: REVIEW_URL,
            review_submitted: false,
            rating: null,
            message: `Hello, please share your honest feedback on BluPrints SAMPANN.\n${REVIEW_URL}`,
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
                    signed_review_url: REVIEW_URL,
                    review_submitted: true,
                    rating: 4,
                    message: null,
                    sent_label: null,
                },
            ],
        }));

        expect(panel.textContent).toContain('✓ Reviewed · 4★');
        expect(panel.querySelector('[data-review-channel]')).toBeNull();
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

    it('asks for confirmation when the shipment is not delivered and then unlocks the actions', () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const fetchImpl = vi.fn(async () => jsonResponse(productPayload({ delivered: false })));
        bindSendReviewPopover(document.body, { fetchImpl, clipboard: { writeText: vi.fn() }, openUrl: vi.fn() });

        document.querySelector('[data-c360-send-review]').click();

        return vi.waitFor(() => {
            expect(document.body.textContent).toContain('Shipment not marked Delivered yet — send anyway?');
            expect(document.querySelector('[data-review-channel="copy"]').disabled).toBe(true);
        }).then(() => {
            document.querySelector('[data-review-confirm]').click();
            expect(document.querySelector('[data-review-channel="copy"]').disabled).toBe(false);
        });
    });

    it('copies the ready message, opens WhatsApp, and posts the email channel', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const clipboard = { writeText: vi.fn(async () => {}) };
        const openUrl = vi.fn();
        const fetchImpl = vi.fn(async (url, options = {}) => {
            if ((options.method || 'GET') === 'GET') {
                return jsonResponse(productPayload());
            }

            const body = JSON.parse(options.body);

            return jsonResponse({
                success: true,
                channel: body.channel,
                sent_label: 'Sent · 17:21',
                message: productPayload().products[0].message,
                whatsapp_url: body.channel === 'whatsapp' ? 'https://wa.me/919123456700?text=hello' : null,
            });
        });

        bindSendReviewPopover(document.body, { fetchImpl, clipboard, openUrl });
        document.querySelector('[data-c360-send-review]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-channel="copy"]')).not.toBeNull());

        document.querySelector('[data-review-channel="copy"]').click();
        await vi.waitFor(() => {
            expect(clipboard.writeText).toHaveBeenCalledWith(expect.stringContaining(REVIEW_URL));
            expect(document.body.textContent).toContain('Sent · 17:21');
        });

        document.querySelector('[data-review-channel="whatsapp"]').click();
        await vi.waitFor(() => expect(openUrl).toHaveBeenCalledWith('https://wa.me/919123456700?text=hello'));

        document.querySelector('[data-review-channel="email"]').click();
        await vi.waitFor(() => {
            const emailCall = fetchImpl.mock.calls.find((call) => JSON.parse(call[1]?.body || '{}').channel === 'email');
            expect(emailCall).toBeTruthy();
        });
    });

    it('confirms a Cloud WhatsApp send without opening wa.me', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const openUrl = vi.fn();
        const toast = vi.fn();
        const fetchImpl = vi.fn(async (url, options = {}) => {
            if ((options.method || 'GET') === 'GET') {
                return jsonResponse(productPayload());
            }

            return jsonResponse({
                success: true,
                channel: 'whatsapp',
                sent_label: 'Sent · 17:21',
                message: productPayload().products[0].message,
                whatsapp_url: null,
                delivery_mode: 'direct_text',
            });
        });

        bindSendReviewPopover(document.body, { fetchImpl, clipboard: { writeText: vi.fn() }, openUrl, toast });
        document.querySelector('[data-c360-send-review]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-channel="whatsapp"]')).not.toBeNull());

        document.querySelector('[data-review-channel="whatsapp"]').click();
        await vi.waitFor(() => {
            expect(openUrl).not.toHaveBeenCalled();
            expect(toast).toHaveBeenCalledWith('Sent on WhatsApp', 'success');
            expect(document.body.textContent).toContain('Sent · 17:21');
        });
    });

    it('lets the agent switch Mumbai and Delhi Google review URLs', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="csrf-token">
            <div class="c360-send-review">
                <button type="button" data-c360-send-review data-review-links-url="https://desk.test/links" data-review-request-url="https://desk.test/requests">Send Review</button>
                <div data-c360-send-review-panel></div>
            </div>
        `;

        const clipboard = { writeText: vi.fn(async () => {}) };
        const fetchImpl = vi.fn(async (url, options = {}) => {
            if ((options.method || 'GET') === 'GET') {
                return jsonResponse(productPayload({
                    google_business: {
                        url: 'https://ra8.in/mumbai',
                        message: 'Please review us on Google: https://ra8.in/mumbai',
                        recommended_branch: 'mumbai',
                        mumbai_url: 'https://ra8.in/mumbai',
                        delhi_url: 'https://ra8.in/delhi',
                        mumbai_message: 'Please review us on Google: https://ra8.in/mumbai',
                        delhi_message: 'Please review us on Google: https://ra8.in/delhi',
                    },
                }));
            }

            const body = JSON.parse(options.body);

            return jsonResponse({
                success: true,
                channel: body.channel,
                sent_label: 'Sent · 17:21',
                message: body.google_branch === 'delhi'
                    ? 'Please review us on Google: https://ra8.in/delhi'
                    : 'Please review us on Google: https://ra8.in/mumbai',
            });
        });

        bindSendReviewPopover(document.body, { fetchImpl, clipboard, openUrl: vi.fn() });
        document.querySelector('[data-c360-send-review]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-google-switch="delhi"]')).not.toBeNull());

        document.querySelector('[data-review-google-switch="delhi"]').click();
        await vi.waitFor(() => expect(document.querySelector('[data-review-google-switch="delhi"]').className).toContain('btn-secondary'));

        const googleCopy = [...document.querySelectorAll('[data-review-target="google"][data-review-channel="copy"]')][0];
        googleCopy.click();
        await vi.waitFor(() => {
            expect(clipboard.writeText).toHaveBeenCalledWith(expect.stringContaining('https://ra8.in/delhi'));
            const post = fetchImpl.mock.calls.find((call) => JSON.parse(call[1]?.body || '{}').target === 'google');
            expect(JSON.parse(post[1].body).google_branch).toBe('delhi');
        });
    });
});
