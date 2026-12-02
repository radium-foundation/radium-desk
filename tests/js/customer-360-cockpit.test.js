import { afterEach, describe, expect, it, vi } from 'vitest';
import { initCustomer360Cockpit } from '../../resources/js/customer-360-cockpit';

describe('initCustomer360Cockpit', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        vi.restoreAllMocks();
    });

    const setupCockpit = () => {
        document.body.innerHTML = `
            <div data-customer-360-drawer>
                <div data-c360-command-palette hidden>
                    <input data-c360-command-palette-input />
                    <ul data-c360-command-palette-results></ul>
                    <div data-c360-command-palette-backdrop></div>
                </div>
                <div data-c360-shortcut-help hidden>
                    <div data-c360-shortcut-help-backdrop></div>
                    <button type="button" data-c360-shortcut-help-close></button>
                </div>
                <div data-customer-360-content-host>
                    <div data-customer-360-content>
                        <button type="button" data-c360-empty-open-tab="timeline">Open timeline</button>
                        <button type="button" data-customer-360-tab="timeline">Timeline</button>
                    </div>
                </div>
            </div>
        `;

        const drawer = document.querySelector('[data-customer-360-drawer]');
        const contentHost = document.querySelector('[data-customer-360-content-host]');

        return {
            drawer,
            contentHost,
            options: {
                drawer,
                contentHost,
                activateTab: vi.fn(),
                isOpen: () => true,
            },
        };
    };

    it('removes cockpit listeners when destroy is called before re-init', () => {
        const { contentHost, options } = setupCockpit();
        let timelineTabClicks = 0;

        contentHost.querySelector('[data-customer-360-tab="timeline"]')?.addEventListener('click', () => {
            timelineTabClicks += 1;
        });

        const api = initCustomer360Cockpit(options);
        api?.destroy();
        initCustomer360Cockpit(options);

        contentHost.querySelector('[data-c360-empty-open-tab]')?.dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        expect(timelineTabClicks).toBe(1);
    });

    const setupShortcuts = ({ emailAttrs = '', callAttrs = '', whatsappAttrs = '' } = {}) => {
        document.body.innerHTML = `
            <div data-customer-360-drawer>
                <div data-c360-command-palette hidden>
                    <input data-c360-command-palette-input />
                    <ul data-c360-command-palette-results></ul>
                    <div data-c360-command-palette-backdrop></div>
                </div>
                <div data-c360-shortcut-help hidden>
                    <div data-c360-shortcut-help-backdrop></div>
                    <button type="button" data-c360-shortcut-help-close></button>
                </div>
                <div data-customer-360-content-host>
                    <div data-c360-quick-more-menu hidden>
                        <button type="button" data-c360-shortcut-action="email" ${emailAttrs}>Email</button>
                        <a data-c360-shortcut-action="whatsapp" href="https://wa.me/919123456789" target="_blank" ${whatsappAttrs}>WhatsApp</a>
                        <a data-c360-shortcut-action="call" href="tel:919123456789" ${callAttrs}>Call</a>
                    </div>
                </div>
            </div>
        `;

        const drawer = document.querySelector('[data-customer-360-drawer]');
        const contentHost = document.querySelector('[data-customer-360-content-host]');
        const api = initCustomer360Cockpit({
            drawer,
            contentHost,
            activateTab: vi.fn(),
            isOpen: () => true,
        });

        return {
            api,
            email: contentHost.querySelector('[data-c360-shortcut-action="email"]'),
            call: contentHost.querySelector('[data-c360-shortcut-action="call"]'),
            whatsapp: contentHost.querySelector('[data-c360-shortcut-action="whatsapp"]'),
        };
    };

    const press = (key) => {
        document.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));
    };

    it('routes C W and E shortcuts to the matching actions', () => {
        const { api, email, call, whatsapp } = setupShortcuts();
        const emailClicks = vi.fn();
        const callClicks = vi.fn();
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);

        email.addEventListener('click', emailClicks);
        call.addEventListener('click', callClicks);

        press('e');
        press('c');
        press('w');

        expect(emailClicks).toHaveBeenCalledTimes(1);
        expect(callClicks).toHaveBeenCalledTimes(1);
        expect(open).toHaveBeenCalledWith('https://wa.me/919123456789', '_blank', 'noopener,noreferrer');

        api?.destroy();
    });

    it('does not activate hidden or disabled shortcut targets', () => {
        const { api, email, call, whatsapp } = setupShortcuts({
            emailAttrs: 'disabled',
            callAttrs: 'hidden',
            whatsappAttrs: 'aria-disabled="true"',
        });
        const emailClicks = vi.fn();
        const callClicks = vi.fn();
        const whatsappClicks = vi.fn();
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);

        email.addEventListener('click', emailClicks);
        call.addEventListener('click', callClicks);
        whatsapp.addEventListener('click', whatsappClicks);

        press('e');
        press('c');
        press('w');

        expect(emailClicks).not.toHaveBeenCalled();
        expect(callClicks).not.toHaveBeenCalled();
        expect(whatsappClicks).not.toHaveBeenCalled();
        expect(open).not.toHaveBeenCalled();

        api?.destroy();
    });
});
