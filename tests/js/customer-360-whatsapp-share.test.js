import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initCustomer360Drawer } from '../../resources/js/customer-360-drawer';
import { resetWorkspaceSession } from '../../resources/js/workspace/session';

const invoiceFixture = (channel) => `
    <div class="customer-360-drawer-content" data-customer-360-content>
        <button type="button"
                data-c360-invoice-share="http://localhost/invoice/${channel}"
                data-c360-invoice-channel="${channel}"
                data-c360-invoice-phone-masked="********03">
            ${channel}
        </button>
    </div>
    <dialog data-c360-invoice-email-confirm>
        <form method="dialog">
            <button type="submit" data-c360-invoice-email-confirm-cancel>Cancel</button>
            <button type="button" data-c360-invoice-email-confirm-send>Send email</button>
        </form>
    </dialog>
    <dialog data-c360-invoice-whatsapp-confirm>
        <form method="dialog">
            <p data-c360-invoice-whatsapp-confirm-detail></p>
            <button type="submit" data-c360-invoice-whatsapp-confirm-cancel>Cancel</button>
            <button type="button" data-c360-invoice-whatsapp-confirm-send>Send WhatsApp</button>
        </form>
    </dialog>
`;

const hardwareFixture = (mode) => `
    <div class="customer-360-drawer-content" data-customer-360-content>
        ${mode === 'template'
            ? `<button type="button"
                    data-c360-hardware-tracking-share="http://localhost/tracking/whatsapp"
                    data-c360-hardware-tracking-channel="whatsapp"
                    data-c360-hardware-tracking-phone-masked="**********00">WhatsApp</button>`
            : `<button type="button"
                    data-c360-hardware-tracking-whatsapp="https://wa.me/919123456700?text=hello">WhatsApp</button>`}
    </div>
    <dialog data-c360-hardware-tracking-whatsapp-confirm>
        <form method="dialog">
            <p data-c360-hardware-tracking-whatsapp-confirm-detail></p>
            <button type="submit" value="cancel">Cancel</button>
            <button type="button" data-c360-hardware-tracking-whatsapp-confirm-send>Send WhatsApp</button>
        </form>
    </dialog>
`;

const setupDashboard = () => {
    document.head.innerHTML = '<meta name="csrf-token" content="test-csrf">';
    document.body.innerHTML = `
        <div id="dashboard-page" data-customer-360-url="http://localhost/dashboard/service-cases">
            <table><tbody>
                <tr data-incident-id="42"><td><a href="/incidents/42" class="case-reference-link">SC-001</a></td></tr>
            </tbody></table>
        </div>
        <div data-customer-360-drawer aria-hidden="true">
            <div data-customer-360-backdrop></div>
            <aside data-customer-360-panel>
                <button type="button" data-customer-360-close></button>
                <span data-customer-360-subtitle></span>
                <div data-customer-360-loading hidden></div>
                <div data-customer-360-error class="d-none"></div>
                <div class="customer-360-drawer-body" data-customer-360-body>
                    <div data-customer-360-content-host></div>
                </div>
            </aside>
        </div>
    `;

    return document.getElementById('dashboard-page');
};

const jsonResponse = (body, status = 200) => new Response(JSON.stringify(body), {
    status,
    headers: { 'Content-Type': 'application/json' },
});

const openDrawer = async (html, showToast = vi.fn()) => {
    const pageRoot = setupDashboard();
    global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
        if (options.method === 'POST') {
            return jsonResponse({ success: true, message: 'Sent.' });
        }

        return { ok: true, text: async () => html };
    });
    initCustomer360Drawer({ pageRoot, showToast });
    document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    await vi.waitFor(() => {
        expect(document.querySelector('[data-customer-360-content] button')).not.toBeNull();
    });

    return showToast;
};

describe('customer 360 whatsapp confirmation', () => {
    beforeEach(() => {
        vi.stubGlobal('showToast', vi.fn());
    });

    afterEach(() => {
        document.body.innerHTML = '';
        document.head.innerHTML = '';
        resetWorkspaceSession();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('does not post an invoice whatsapp share until confirmed', async () => {
        await openDrawer(invoiceFixture('whatsapp'));
        document.querySelector('[data-c360-invoice-share]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await Promise.resolve();

        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(0);
        expect(document.querySelector('[data-c360-invoice-whatsapp-confirm]')?.open).toBe(true);
    });

    it('posts one invoice whatsapp share after confirmation and blocks a second click', async () => {
        let resolvePost;
        const postGate = new Promise((resolve) => {
            resolvePost = resolve;
        });
        await openDrawer(invoiceFixture('whatsapp'));
        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                await postGate;

                return jsonResponse({ success: true, message: 'Invoice shared on WhatsApp.' });
            }

            return { ok: true, text: async () => invoiceFixture('whatsapp') };
        });

        const button = document.querySelector('[data-c360-invoice-share]');
        const confirmSend = document.querySelector('[data-c360-invoice-whatsapp-confirm-send]');
        button?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await Promise.resolve();

        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(1);
        expect(confirmSend?.disabled).toBe(true);
        expect(button?.disabled).toBe(true);

        resolvePost();
        await vi.waitFor(() => {
            expect(button?.disabled).toBe(false);
        });
    });

    it('shows a failure toast and posts only once when invoice whatsapp fails', async () => {
        const showToast = vi.fn();
        await openDrawer(invoiceFixture('whatsapp'), showToast);
        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                return jsonResponse({ success: false, message: 'The invoice WhatsApp message could not be sent.' }, 422);
            }

            return { ok: true, text: async () => invoiceFixture('whatsapp') };
        });

        document.querySelector('[data-c360-invoice-share]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        document.querySelector('[data-c360-invoice-whatsapp-confirm-send]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await vi.waitFor(() => {
            expect(showToast).toHaveBeenCalledWith('The invoice WhatsApp message could not be sent.', 'danger');
        });

        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(1);
    });

    it('keeps the hardware wa.me fallback when no template share button is present', async () => {
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);
        await openDrawer(hardwareFixture('manual'));
        document.querySelector('[data-c360-hardware-tracking-whatsapp]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(open).toHaveBeenCalledWith(
            'https://wa.me/919123456700?text=hello',
            '_blank',
            'noopener,noreferrer',
        );
        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(0);
    });

    it('requires confirmation before a hardware template whatsapp post', async () => {
        await openDrawer(hardwareFixture('template'));
        const button = document.querySelector('[data-c360-hardware-tracking-channel="whatsapp"]');
        button?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await Promise.resolve();

        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(0);

        document.querySelector('[data-c360-hardware-tracking-whatsapp-confirm-send]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        await vi.waitFor(() => {
            expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(1);
        });
        expect(fetch.mock.calls.find(([, opts]) => opts?.method === 'POST')?.[0]).toBe('http://localhost/tracking/whatsapp');
    });
});
