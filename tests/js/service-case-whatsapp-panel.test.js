import { afterEach, describe, expect, it, vi } from 'vitest';
import { initServiceCaseWhatsAppPanel } from '../../resources/js/service-case-whatsapp-panel';

describe('service-case-whatsapp-panel portal', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        document.body.dataset.serviceCaseWhatsAppPanelBound = '';
        delete globalThis.bootstrap;
        vi.restoreAllMocks();
    });

    it('relocates the panel to document.body and shows Open in Interakt above a drawer that stops bubbling', () => {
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
});
