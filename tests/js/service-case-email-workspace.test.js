import { afterEach, describe, expect, it, vi } from 'vitest';
import * as emailHelpers from '../../resources/js/service-case-email-workspace-helpers.js';
import {
    initServiceCaseEmailWorkspace,
    openServiceCaseEmailWorkspace,
} from '../../resources/js/service-case-email-workspace';

describe('service-case-email-workspace open flow', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        document.body.dataset.serviceCaseEmailWorkspaceBound = '';
        delete globalThis.bootstrap;
        vi.restoreAllMocks();
    });

    const setupModal = () => {
        document.body.innerHTML = `
            <div data-c360-email-modal-portal>
                <div class="modal fade" data-service-case-email-modal>
                    <div data-sc-email-loading hidden></div>
                    <div data-sc-email-error hidden></div>
                    <div data-sc-email-thread hidden></div>
                    <div data-sc-email-thread-list></div>
                    <div data-sc-email-empty hidden></div>
                    <div data-sc-email-composer hidden></div>
                    <button data-sc-email-send hidden></button>
                    <input data-sc-email-subject />
                    <textarea data-sc-email-body></textarea>
                    <span data-sc-email-meta-customer></span>
                    <span data-sc-email-meta-owner></span>
                    <span data-sc-email-last-in></span>
                    <span data-sc-email-last-out></span>
                    <button data-sc-email-load-older hidden></button>
                    <span data-sc-email-reply-hint hidden></span>
                    <button data-sc-email-reply-toggle hidden></button>
                    <button data-sc-email-reply-cancel hidden></button>
                    <span data-sc-email-send-error hidden></span>
                </div>
            </div>
        `;

        const show = vi.fn();
        globalThis.bootstrap = {
            Modal: {
                getOrCreateInstance: vi.fn(() => ({ show })),
            },
        };

        globalThis.fetch = vi.fn(() =>
            Promise.resolve({
                ok: true,
                json: () => Promise.resolve({ messages: [], has_more_older: false }),
            }),
        );

        return { show };
    };

    it('invokes Bootstrap Modal.show when Email thread is clicked', async () => {
        const { show } = setupModal();

        document.body.insertAdjacentHTML(
            'beforeend',
            '<button type="button" data-c360-email-open data-c360-email-thread-url="/thread" data-c360-email-read-url="/read">Email</button>',
        );

        initServiceCaseEmailWorkspace();
        document.querySelector('[data-c360-email-open]').click();

        await Promise.resolve();

        expect(globalThis.bootstrap.Modal.getOrCreateInstance).toHaveBeenCalledTimes(1);
        expect(show).toHaveBeenCalledTimes(1);
    });

    it('shows visible fallback when thread URL is missing', async () => {
        setupModal();
        const notify = vi.spyOn(emailHelpers, 'notifyChannelFailure').mockImplementation(() => {});

        await openServiceCaseEmailWorkspace({ threadUrl: '' });

        expect(notify).toHaveBeenCalledWith('Email conversation is unavailable for this case.');
    });

    it('shows visible fallback when Bootstrap Modal is unavailable', async () => {
        setupModal();
        delete globalThis.bootstrap;
        const notify = vi.spyOn(emailHelpers, 'notifyChannelFailure').mockImplementation(() => {});

        await openServiceCaseEmailWorkspace({ threadUrl: '/dashboard/thread' });

        expect(notify).toHaveBeenCalledWith(
            'Unable to open email workspace. Please refresh the page and try again.',
        );
    });

    it('opens from Recent conversations inside a drawer that stops bubbling', async () => {
        const { show } = setupModal();
        document.body.insertAdjacentHTML('afterbegin', `
            <div data-customer-360-panel>
                <div data-customer-360-content>
                    <button type="button"
                            data-c360-email-open
                            data-c360-email-thread-url="/dashboard/service-cases/9/email-thread"
                            data-c360-email-read-url="/read"
                            data-c360-email-customer="Ravi"
                            data-c360-email-order-id="RD100">Email</button>
                </div>
            </div>
        `);
        document.querySelector('[data-customer-360-panel]').addEventListener('click', (event) => {
            event.stopPropagation();
        });

        initServiceCaseEmailWorkspace();
        document.querySelector('[data-c360-email-open]').click();
        await Promise.resolve();

        expect(show).toHaveBeenCalled();
        expect(document.querySelector('[data-c360-email-modal-portal]').parentElement).toBe(document.body);
    });

    it('fills subject and body from a template and sends that template_key', async () => {
        setupModal();
        const modal = document.querySelector('[data-service-case-email-modal]');
        const select = document.createElement('select');
        select.dataset.scEmailTemplate = '';
        select.innerHTML = `
            <option value="blank">Blank / Custom</option>
            <option value="order_confirmation">Order Confirmation / Status Update</option>
        `;
        const catalog = document.createElement('script');
        catalog.type = 'application/json';
        catalog.dataset.scEmailTemplateCatalog = '';
        catalog.textContent = JSON.stringify([
            { key: 'blank', label: 'Blank / Custom', subject: '', body: '' },
            {
                key: 'order_confirmation',
                label: 'Order Confirmation / Status Update',
                subject: 'Update on order {order_id}',
                body: 'Hello {customer_name}, order {order_id}.',
            },
        ]);
        modal.append(select, catalog);

        initServiceCaseEmailWorkspace();
        document.body.insertAdjacentHTML('beforeend', `
            <button type="button"
                    data-c360-email-open
                    data-c360-email-thread-url="/thread"
                    data-c360-email-customer="Ravi"
                    data-c360-email-order-id="RD100">Email</button>
        `);
        document.querySelector('[data-c360-email-open]').click();
        modal.dataset.replyToId = '44';

        select.value = 'order_confirmation';
        select.dispatchEvent(new Event('change', { bubbles: true }));

        const subject = modal.querySelector('[data-sc-email-subject]');
        const body = modal.querySelector('[data-sc-email-body]');
        body.value = `${body.value}\nEdited by agent.`;

        expect(subject.value).toBe('Update on order RD100');
        expect(body.value).toContain('Hello Ravi, order RD100.');
        expect(body.value).toContain('Edited by agent.');

        document.querySelector('[data-sc-email-send]').click();

        await vi.waitFor(() => {
            const reply = globalThis.fetch.mock.calls.find(([url]) => String(url).includes('/reply'));
            expect(reply).toBeTruthy();
        });

        const [, request] = globalThis.fetch.mock.calls.find(([url]) => String(url).includes('/reply'));
        expect(JSON.parse(request.body).template_key).toBe('order_confirmation');
    });

    it('shows the template composer for a standalone email when no inbound exists', async () => {
        setupModal();
        const modal = document.querySelector('[data-service-case-email-modal]');
        const title = document.createElement('h3');
        title.dataset.scEmailComposerTitle = '';
        title.textContent = 'Reply';
        const select = document.createElement('select');
        select.dataset.scEmailTemplate = '';
        select.innerHTML = `
            <option value="blank">Blank / Custom</option>
            <option value="order_confirmation">Order Confirmation / Status Update</option>
            <option value="hardware_tracking">Hardware Tracking / Dispatch Update</option>
            <option value="rd_service_activation">RD Service Activation / Serial Required</option>
            <option value="refund_wallet">Refund / Wallet Update</option>
        `;
        const catalog = document.createElement('script');
        catalog.type = 'application/json';
        catalog.dataset.scEmailTemplateCatalog = '';
        catalog.textContent = JSON.stringify([
            { key: 'blank', label: 'Blank / Custom', subject: '', body: '' },
            {
                key: 'order_confirmation',
                label: 'Order Confirmation / Status Update',
                subject: 'Update on order {order_id}',
                body: 'Hello {customer_name}.',
            },
        ]);
        modal.append(title, select, catalog);
        document.body.insertAdjacentHTML('beforeend', `
            <div data-c360-v2-feed>
                <p data-c360-feed-empty>No conversations yet.</p>
            </div>
            <button type="button"
                    data-c360-email-open
                    data-c360-email-thread-url="/thread"
                    data-c360-email-customer="Ravi"
                    data-c360-email-order-id="RDS8165">Email</button>
        `);

        globalThis.fetch = vi.fn((url, options = {}) => {
            if (options.method === 'POST') {
                return Promise.resolve({
                    ok: true,
                    json: () => Promise.resolve({
                        outgoing_email_message: {
                            id: 9,
                            to_email: 'buyer@example.com',
                            status: 'sent',
                            sent_at: '2026-12-09T08:09:00+05:30',
                        },
                    }),
                });
            }

            return Promise.resolve({
                ok: true,
                json: () => Promise.resolve({
                    messages: [],
                    can_reply: false,
                    reply_to_incoming_email_message_id: null,
                    can_compose: true,
                    compose_url: '/dashboard/service-cases/9/email-thread/compose',
                    to_email: 'buyer@example.com',
                    default_subject: '',
                }),
            });
        });

        initServiceCaseEmailWorkspace();
        document.querySelector('[data-c360-email-open]').click();

        await vi.waitFor(() => {
            expect(modal.querySelector('[data-sc-email-composer]').hidden).toBe(false);
        });

        expect(select.options).toHaveLength(5);
        expect(title.textContent).toBe('New email');
        select.value = 'order_confirmation';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        document.querySelector('[data-sc-email-send]').click();

        await vi.waitFor(() => {
            expect(document.querySelector('[data-c360-feed-empty]')).toBeNull();
            expect(document.querySelector('[data-c360-v2-feed]').textContent).toContain('Update on order RDS8165');
        });

        const [, request] = globalThis.fetch.mock.calls.find(([url]) => String(url).includes('/email-thread/compose'));
        expect(JSON.parse(request.body).template_key).toBe('order_confirmation');
    });

    it('binds document click listener only once', () => {
        setupModal();
        const addSpy = vi.spyOn(document.body, 'addEventListener');

        initServiceCaseEmailWorkspace();
        initServiceCaseEmailWorkspace();

        const clickBindings = addSpy.mock.calls.filter(([event]) => event === 'click');

        expect(clickBindings.length).toBe(1);
    });
});