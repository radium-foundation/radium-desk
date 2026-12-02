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

    const setupShortcuts = ({ emailAttrs = '', whatsappAttrs = '' } = {}) => {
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
            whatsapp: contentHost.querySelector('[data-c360-shortcut-action="whatsapp"]'),
        };
    };

    const press = (eventInit) => {
        const event = new KeyboardEvent('keydown', { bubbles: true, ...eventInit });
        const preventSpy = vi.spyOn(event, 'preventDefault');
        document.dispatchEvent(event);

        return preventSpy;
    };

    it('routes W and E shortcuts to the matching actions', () => {
        const { api, email, whatsapp } = setupShortcuts();
        const emailClicks = vi.fn();
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);

        email.addEventListener('click', emailClicks);

        press({ key: 'e' });
        press({ key: 'w' });

        expect(emailClicks).toHaveBeenCalledTimes(1);
        expect(open).toHaveBeenCalledWith('https://wa.me/919123456789', '_blank', 'noopener,noreferrer');

        api?.destroy();
    });

    it('does not prevent default on Cmd+C or Ctrl+C', () => {
        const { api } = setupShortcuts();

        const metaCopy = press({ key: 'c', metaKey: true });
        const ctrlCopy = press({ key: 'c', ctrlKey: true });
        const altCombo = press({ key: 'e', altKey: true });

        expect(metaCopy).not.toHaveBeenCalled();
        expect(ctrlCopy).not.toHaveBeenCalled();
        expect(altCombo).not.toHaveBeenCalled();

        api?.destroy();
    });

    it('keeps Cmd+K palette toggle behavior', () => {
        const { api } = setupShortcuts();

        const metaK = press({ key: 'k', metaKey: true });

        expect(metaK).toHaveBeenCalled();

        api?.destroy();
    });

    it('does not activate hidden or disabled shortcut targets', () => {
        const { api, email, whatsapp } = setupShortcuts({
            emailAttrs: 'disabled',
            whatsappAttrs: 'aria-disabled="true"',
        });
        const emailClicks = vi.fn();
        const whatsappClicks = vi.fn();
        const open = vi.spyOn(window, 'open').mockImplementation(() => null);

        email.addEventListener('click', emailClicks);
        whatsapp.addEventListener('click', whatsappClicks);

        press({ key: 'e' });
        press({ key: 'w' });

        expect(emailClicks).not.toHaveBeenCalled();
        expect(whatsappClicks).not.toHaveBeenCalled();
        expect(open).not.toHaveBeenCalled();

        api?.destroy();
    });
});