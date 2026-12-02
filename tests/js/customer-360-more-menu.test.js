import { afterEach, describe, expect, it } from 'vitest';
import { closeMenu, initMoreMenu, isMoreMenuOpen, openMenu } from '../../resources/js/customer-360-more-menu';

const mockRect = (element, rect) => {
    element.getBoundingClientRect = () => ({
        x: rect.left,
        y: rect.top,
        left: rect.left,
        top: rect.top,
        right: rect.right,
        bottom: rect.bottom,
        width: rect.width ?? (rect.right - rect.left),
        height: rect.height ?? (rect.bottom - rect.top),
        toJSON() {
            return this;
        },
    });
};

describe('customer-360-more-menu', () => {
    afterEach(() => {
        closeMenu();
        document.body.innerHTML = '';
    });

    const setupDom = () => {
        document.body.innerHTML = `
            <div data-customer-360-body style="overflow-y: auto; height: 200px;">
                <div data-customer-360-content-host>
                    <div data-c360-quick-more-wrap>
                        <button type="button" data-c360-quick-more-toggle aria-expanded="false">
                            <span>More</span>
                        </button>
                        <div data-c360-quick-more-menu role="menu" hidden>
                            <button type="button" role="menuitem">Action A</button>
                            <button type="button" role="menuitem">Action B</button>
                        </div>
                    </div>
                </div>
            </div>
        `;

        return {
            contentHost: document.querySelector('[data-customer-360-content-host]'),
            drawerBody: document.querySelector('[data-customer-360-body]'),
            toggle: document.querySelector('[data-c360-quick-more-toggle]'),
            menu: document.querySelector('[data-c360-quick-more-menu]'),
        };
    };

    it('applies is-open synchronously when openMenu returns', () => {
        const { toggle, menu } = setupDom();

        openMenu(toggle, menu);

        expect(menu.hidden).toBe(false);
        expect(menu.classList.contains('is-open')).toBe(true);
        expect(isMoreMenuOpen()).toBe(true);
    });

    it('closes on drawer body scroll after open', () => {
        const { drawerBody, toggle, menu } = setupDom();

        openMenu(toggle, menu);
        drawerBody.dispatchEvent(new Event('scroll', { bubbles: true }));

        expect(isMoreMenuOpen()).toBe(false);
    });

    it('closes on outside pointerdown after open', () => {
        const { toggle, menu } = setupDom();

        openMenu(toggle, menu);
        document.body.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true }));

        expect(isMoreMenuOpen()).toBe(false);
    });

    it('closes on Escape after open', () => {
        const { toggle, menu } = setupDom();

        openMenu(toggle, menu);
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

        expect(isMoreMenuOpen()).toBe(false);
    });

    it('opens from delegated click handler', () => {
        const { contentHost, toggle, menu } = setupDom();

        initMoreMenu(contentHost);
        toggle.dispatchEvent(new MouseEvent('click', { bubbles: true }));

        expect(menu.classList.contains('is-open')).toBe(true);
        expect(isMoreMenuOpen()).toBe(true);
    });

    const setupDrawer = ({ width, menuWidth = 280, menuHeight = 420, toggleRight = null }) => {
        document.body.innerHTML = `
            <div class="customer-360-drawer-panel">
                <div data-customer-360-body style="overflow-y: auto; height: 200px;">
                    <div data-customer-360-content-host>
                        <div data-c360-quick-more-wrap>
                            <button type="button" data-c360-quick-more-toggle aria-expanded="false">Actions</button>
                            <div data-c360-quick-more-menu role="menu" hidden>
                                <button type="button" role="menuitem">Action A</button>
                            </div>
                        </div>
                        <button type="button" data-customer-360-tab="timeline">Timeline</button>
                    </div>
                </div>
            </div>
        `;

        const panel = document.querySelector('.customer-360-drawer-panel');
        const toggle = document.querySelector('[data-c360-quick-more-toggle]');
        const menu = document.querySelector('[data-c360-quick-more-menu]');
        const contentHost = document.querySelector('[data-customer-360-content-host]');
        const rightEdge = toggleRight ?? (width - 16);

        mockRect(panel, { left: 0, top: 0, right: width, bottom: 640, width, height: 640 });
        mockRect(toggle, { left: rightEdge - 88, top: 24, right: rightEdge, bottom: 56, width: 88, height: 32 });
        Object.defineProperty(menu, 'scrollWidth', { configurable: true, get: () => menuWidth });
        Object.defineProperty(menu, 'scrollHeight', { configurable: true, get: () => menuHeight });

        return { panel, toggle, menu, contentHost };
    };

    const openedBox = (menu) => {
        const left = Number.parseFloat(menu.style.left);
        const top = Number.parseFloat(menu.style.top);
        const width = Number.parseFloat(menu.style.width);
        const maxHeight = Number.parseFloat(menu.style.maxHeight);

        return { left, top, right: left + width, width, maxHeight };
    };

    it('keeps the menu inside a narrow drawer and scrolls internally when tall', () => {
        const { panel, toggle, menu } = setupDrawer({ width: 220, menuWidth: 280, menuHeight: 800 });

        openMenu(toggle, menu);

        const box = openedBox(menu);

        expect(menu.parentElement).toBe(panel);
        expect(box.left).toBeGreaterThanOrEqual(8);
        expect(box.right).toBeLessThanOrEqual(220 - 8);
        expect(menu.style.overflowY).toBe('auto');
        expect(menu.style.overflowX).toBe('hidden');
        expect(box.maxHeight).toBeLessThan(800);
        expect(box.maxHeight).toBeGreaterThan(0);
    });

    it('aligns the menu to the visible drawer boundary when the drawer is wide', () => {
        const { panel, toggle, menu } = setupDrawer({ width: 640, menuWidth: 240, menuHeight: 180, toggleRight: 600 });

        openMenu(toggle, menu);

        const box = openedBox(menu);

        expect(menu.parentElement).toBe(panel);
        expect(box.left).toBeGreaterThanOrEqual(8);
        expect(box.right).toBeLessThanOrEqual(640 - 8);
        expect(box.width).toBe(240);
        expect(box.right).toBeLessThanOrEqual(600);
    });

    it('closes when a drawer tab changes and restores aria-expanded', () => {
        const { contentHost, toggle, menu } = setupDrawer({ width: 420 });

        initMoreMenu(contentHost);
        openMenu(toggle, menu);

        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(menu.getAttribute('role')).toBe('menu');
        expect(isMoreMenuOpen()).toBe(true);

        contentHost.querySelector('[data-customer-360-tab="timeline"]').dispatchEvent(
            new MouseEvent('click', { bubbles: true }),
        );

        expect(isMoreMenuOpen()).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
    });
});
