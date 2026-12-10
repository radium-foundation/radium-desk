import { afterEach, describe, expect, it, vi } from 'vitest';
import { initServiceCaseWhatsAppPanel } from '../../resources/js/service-case-whatsapp-panel';

describe('service-case-whatsapp-panel portal', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        document.body.dataset.serviceCaseWhatsAppPanelBound = '';
        delete globalThis.bootstrap;
        vi.restoreAllMocks();
    });

    it('relocates the panel to document.body and shows desk inbox or Interakt above a drawer that stops bubbling', () => {
        document.body.innerHTML = `
            <div data-customer-360-panel>
                <button type="button"
                        data-c360-whatsapp-open
                        data-c360-whatsapp-customer="Ravi"
                        data-c360-whatsapp-wa-url="https://wa.me/919876543210"
                        data-c360-whatsapp-interakt-url="https://app.interakt.ai">WhatsApp</button>
                <div class="modal" data-service-case-whatsapp-panel>
                    <span data-c360-whatsapp-meta-customer></span>
                    <span data-c360-whatsapp-meta-owner></span>
                    <span data-c360-whatsapp-meta-last-in></span>
                    <span data-c360-whatsapp-meta-last-out></span>
                    <a data-c360-whatsapp-wa-link hidden>Continue in WhatsApp</a>
                    <a data-c360-whatsapp-inbox-link hidden>Open in WhatsApp Inbox</a>
                    <a data-c360-whatsapp-interakt-link hidden>Open in Interakt</a>
                </div>
            </div>
        `;
        document.querySelector('[data-customer-360-panel]').addEventListener('click', (event) => {
            event.stopPropagation();
        });

        const show = vi.fn();
        globalThis.bootstrap = {
            Modal: {
                getOrCreateInstance: vi.fn(() => ({ show })),
            },
        };

        initServiceCaseWhatsAppPanel();
        document.querySelector('[data-c360-whatsapp-open]').click();

        const panel = document.querySelector('[data-service-case-whatsapp-panel]');
        const interakt = document.querySelector('[data-c360-whatsapp-interakt-link]');
        const wa = document.querySelector('[data-c360-whatsapp-wa-link]');

        expect(panel.parentElement?.parentElement).toBe(document.body);
        expect(panel.parentElement?.dataset.c360WhatsappModalPortal).toBe('');
        expect(interakt.hidden).toBe(false);
        expect(interakt.getAttribute('href')).toBe('https://app.interakt.ai');
        expect(interakt.textContent).toContain('Open in Interakt');
        expect(wa.hidden).toBe(false);
        expect(wa.getAttribute('href')).toBe('https://wa.me/919876543210');
        expect(show).toHaveBeenCalledTimes(1);
    });

    it('navigates directly to inbox when cloud direct flag is set', () => {
        const assign = vi.fn();
        const originalLocation = globalThis.location;
        Object.defineProperty(globalThis, 'location', {
            configurable: true,
            value: { ...originalLocation, assign },
        });

        document.body.innerHTML = `
            <button type="button"
                    data-c360-whatsapp-open
                    data-c360-whatsapp-direct-inbox="1"
                    data-c360-whatsapp-inbox-url="/whatsapp-inbox?wa_id=919876543210">WhatsApp</button>
            <div class="modal" data-service-case-whatsapp-panel></div>
        `;
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: vi.fn() }) } };

        initServiceCaseWhatsAppPanel();
        document.querySelector('[data-c360-whatsapp-open]').click();

        expect(assign).toHaveBeenCalledWith('/whatsapp-inbox?wa_id=919876543210');

        Object.defineProperty(globalThis, 'location', {
            configurable: true,
            value: originalLocation,
        });
    });

    it('shows Open in WhatsApp Inbox when inbox url is provided', () => {
        document.body.innerHTML = `
            <button type="button"
                    data-c360-whatsapp-open
                    data-c360-whatsapp-inbox-url="/whatsapp-inbox?wa_id=919876543210">WhatsApp</button>
            <div class="modal" data-service-case-whatsapp-panel>
                <a data-c360-whatsapp-inbox-link hidden>Open in WhatsApp Inbox</a>
                <a data-c360-whatsapp-interakt-link hidden>Open in Interakt</a>
            </div>
        `;
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: () => {} }) } };

        initServiceCaseWhatsAppPanel();
        document.querySelector('[data-c360-whatsapp-open]').click();

        const inbox = document.querySelector('[data-c360-whatsapp-inbox-link]');
        const interakt = document.querySelector('[data-c360-whatsapp-interakt-link]');

        expect(inbox.hidden).toBe(false);
        expect(inbox.getAttribute('href')).toBe('/whatsapp-inbox?wa_id=919876543210');
        expect(interakt.hidden).toBe(true);
    });

    it('hides last inbound and last outbound when both are empty', () => {
        document.body.innerHTML = `
            <div class="modal" data-service-case-whatsapp-panel>
                <span data-c360-whatsapp-meta-customer></span>
                <span data-c360-whatsapp-meta-owner></span>
                <div data-c360-whatsapp-meta-activity hidden>
                    <span data-c360-whatsapp-meta-last-in>—</span>
                </div>
                <div data-c360-whatsapp-meta-activity hidden>
                    <span data-c360-whatsapp-meta-last-out>—</span>
                </div>
                <a data-c360-whatsapp-wa-link hidden>Continue in WhatsApp</a>
                <a data-c360-whatsapp-interakt-link hidden>Open in Interakt</a>
            </div>
            <button type="button" data-c360-whatsapp-open data-c360-whatsapp-customer="Ravi" data-c360-whatsapp-owner="Gaurav">WhatsApp</button>
        `;
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: () => {} }) } };

        initServiceCaseWhatsAppPanel();
        document.querySelector('[data-c360-whatsapp-open]').click();

        document.querySelectorAll('[data-c360-whatsapp-meta-activity]').forEach((item) => {
            expect(item.hidden).toBe(true);
        });
        expect(document.querySelector('[data-c360-whatsapp-meta-customer]').textContent).toBe('Ravi');
        expect(document.querySelector('[data-c360-whatsapp-meta-owner]').textContent).toBe('Gaurav');
    });

    it('shows last inbound and last outbound when either has a time', () => {
        document.body.innerHTML = `
            <div class="modal" data-service-case-whatsapp-panel>
                <span data-c360-whatsapp-meta-customer></span>
                <span data-c360-whatsapp-meta-owner></span>
                <div data-c360-whatsapp-meta-activity hidden>
                    <span data-c360-whatsapp-meta-last-in>—</span>
                </div>
                <div data-c360-whatsapp-meta-activity hidden>
                    <span data-c360-whatsapp-meta-last-out>—</span>
                </div>
            </div>
            <button type="button"
                    data-c360-whatsapp-open
                    data-c360-whatsapp-last-in="08:09 AM"
                    data-c360-whatsapp-last-out="—">WhatsApp</button>
        `;
        globalThis.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: () => {} }) } };

        initServiceCaseWhatsAppPanel();
        document.querySelector('[data-c360-whatsapp-open]').click();

        document.querySelectorAll('[data-c360-whatsapp-meta-activity]').forEach((item) => {
            expect(item.hidden).toBe(false);
        });
        expect(document.querySelector('[data-c360-whatsapp-meta-last-in]').textContent).toBe('08:09 AM');
    });
});
