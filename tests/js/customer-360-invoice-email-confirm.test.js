import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initCustomer360Drawer } from '../../resources/js/customer-360-drawer';
import { resetWorkspaceSession } from '../../resources/js/workspace/session';

const SHARE_URL = 'http://localhost/dashboard/service-cases/42/customer-360/invoices/email';

const invoiceEmailFixture = () => `
    <div class="customer-360-drawer-content" data-customer-360-content>
        <button type="button"
                data-c360-invoice-share="${SHARE_URL}"
                data-c360-invoice-channel="email">
            Email
        </button>
    </div>
    <dialog data-c360-invoice-email-confirm>
        <form method="dialog" class="c360-invoice-email-confirm__form">
            <button type="submit"
                    class="btn btn-sm btn-outline-secondary"
                    value="cancel"
                    data-c360-invoice-email-confirm-cancel>
                Cancel
            </button>
            <button type="button"
                    class="btn btn-sm btn-primary"
                    data-c360-invoice-email-confirm-send>
                Send email
            </button>
        </form>
    </dialog>
`;

const setupDashboard = () => {
    document.head.innerHTML = '<meta name="csrf-token" content="test-csrf">';

    document.body.innerHTML = `
        <div id="dashboard-page" data-customer-360-url="http://localhost/dashboard/service-cases">
            <table>
                <tbody>
                    <tr data-incident-id="42">
                        <td><a href="/incidents/42" class="case-reference-link">SC-001</a></td>
                    </tr>
                </tbody>
            </table>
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

const loadDrawerWithInvoiceFixture = async () => {
    const pageRoot = setupDashboard();

    global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
        if (options.method === 'POST') {
            return jsonResponse({ success: true, message: 'Invoice sent.' });
        }

        return {
            ok: true,
            text: async () => invoiceEmailFixture(),
        };
    });

    initCustomer360Drawer({ pageRoot });

    document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(
        new MouseEvent('click', { bubbles: true }),
    );

    await vi.waitFor(() => {
        expect(document.querySelector('[data-c360-invoice-share]')).not.toBeNull();
    });

    return {
        emailButton: () => document.querySelector('[data-c360-invoice-share]'),
        confirmSend: () => document.querySelector('[data-c360-invoice-email-confirm-send]'),
        cancelButton: () => document.querySelector('[data-c360-invoice-email-confirm-cancel]'),
        confirmDialog: () => document.querySelector('[data-c360-invoice-email-confirm]'),
        postCalls: () => fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST'),
    };
};

describe('customer-360 statutory invoice email confirmation', () => {
    beforeEach(() => {
        vi.stubGlobal('showToast', vi.fn());
    });

    afterEach(() => {
        document.body.innerHTML = '';
        document.head.innerHTML = '';
        document.body.classList.remove('customer-360-drawer-open');
        resetWorkspaceSession();
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('cancel sends exactly zero POST requests', async () => {
        const { emailButton, cancelButton, postCalls } = await loadDrawerWithInvoiceFixture();

        emailButton()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        cancelButton()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await Promise.resolve();

        expect(postCalls()).toHaveLength(0);
    });

    it('confirm sends exactly one POST request', async () => {
        const { emailButton, confirmSend, postCalls } = await loadDrawerWithInvoiceFixture();

        emailButton()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend()?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await vi.waitFor(() => {
            expect(postCalls()).toHaveLength(1);
        });

        expect(postCalls()[0]?.[0]).toBe(SHARE_URL);
    });

    it('rapid confirm clicks cannot issue a second POST while pending', async () => {
        let resolvePost;
        const postGate = new Promise((resolve) => {
            resolvePost = resolve;
        });

        const pageRoot = setupDashboard();

        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                await postGate;

                return jsonResponse({ success: true });
            }

            return {
                ok: true,
                text: async () => invoiceEmailFixture(),
            };
        });

        initCustomer360Drawer({ pageRoot });
        document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-c360-invoice-email-confirm-send]')).not.toBeNull();
        });

        const emailButton = document.querySelector('[data-c360-invoice-share]');
        const confirmSend = document.querySelector('[data-c360-invoice-email-confirm-send]');

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await Promise.resolve();

        expect(confirmSend?.disabled).toBe(true);
        expect(emailButton?.disabled).toBe(true);
        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(1);

        resolvePost();

        await vi.waitFor(() => {
            expect(emailButton?.disabled).toBe(false);
            expect(confirmSend?.disabled).toBe(false);
        });
    });

    it('disables confirm and originating share buttons while the POST is pending', async () => {
        let resolvePost;
        const postGate = new Promise((resolve) => {
            resolvePost = resolve;
        });

        const pageRoot = setupDashboard();

        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                await postGate;

                return jsonResponse({ success: true });
            }

            return {
                ok: true,
                text: async () => invoiceEmailFixture(),
            };
        });

        initCustomer360Drawer({ pageRoot });
        document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-c360-invoice-email-confirm-send]')).not.toBeNull();
        });

        const emailButton = document.querySelector('[data-c360-invoice-share]');
        const confirmSend = document.querySelector('[data-c360-invoice-email-confirm-send]');

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await Promise.resolve();

        expect(confirmSend?.disabled).toBe(true);
        expect(emailButton?.disabled).toBe(true);

        resolvePost();

        await vi.waitFor(() => {
            expect(confirmSend?.disabled).toBe(false);
            expect(emailButton?.disabled).toBe(false);
        });
    });

    it('failed request restores both buttons and allows a deliberate retry', async () => {
        let postAttempts = 0;

        const pageRoot = setupDashboard();

        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                postAttempts += 1;

                if (postAttempts === 1) {
                    return jsonResponse({ success: false, message: 'Unable to send.' }, 500);
                }

                return jsonResponse({ success: true });
            }

            return {
                ok: true,
                text: async () => invoiceEmailFixture(),
            };
        });

        initCustomer360Drawer({ pageRoot });
        document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-c360-invoice-email-confirm-send]')).not.toBeNull();
        });

        const emailButton = document.querySelector('[data-c360-invoice-share]');
        const confirmSend = document.querySelector('[data-c360-invoice-email-confirm-send]');

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await vi.waitFor(() => {
            expect(postAttempts).toBe(1);
            expect(confirmSend?.disabled).toBe(false);
            expect(emailButton?.disabled).toBe(false);
        });

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await vi.waitFor(() => {
            expect(postAttempts).toBe(2);
        });
    });

    it('blocks duplicate email share while a confirmed send is still in flight', async () => {
        let resolvePost;
        const postGate = new Promise((resolve) => {
            resolvePost = resolve;
        });

        const pageRoot = setupDashboard();

        global.fetch = vi.fn().mockImplementation(async (url, options = {}) => {
            if (options.method === 'POST') {
                await postGate;

                return jsonResponse({ success: true });
            }

            return {
                ok: true,
                text: async () => invoiceEmailFixture(),
            };
        });

        initCustomer360Drawer({ pageRoot });
        document.querySelector('tr[data-incident-id="42"]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        await vi.waitFor(() => {
            expect(document.querySelector('[data-c360-invoice-email-confirm-send]')).not.toBeNull();
        });

        const emailButton = document.querySelector('[data-c360-invoice-share]');
        const confirmSend = document.querySelector('[data-c360-invoice-email-confirm-send]');

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        confirmSend?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        emailButton?.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        await Promise.resolve();

        expect(fetch.mock.calls.filter(([, opts]) => opts?.method === 'POST')).toHaveLength(1);
        expect(emailButton?.disabled).toBe(true);

        resolvePost();

        await vi.waitFor(() => {
            expect(emailButton?.disabled).toBe(false);
        });
    });
});