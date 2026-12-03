const MENU_ANIM_MS = 140;

/** @type {HTMLElement | null} */
let activeMenu = null;

/** @type {HTMLElement | null} */
let activeToggle = null;

/** @type {AbortController | null} */
let listenersAbort = null;

let closeTimer = null;

/** @type {WeakMap<HTMLElement, { parent: Node, next: ChildNode | null }>} */
const menuHomes = new WeakMap();

/** @type {WeakMap<HTMLElement, HTMLElement>} */
const menuHosts = new WeakMap();

export const isMoreMenuOpen = () => activeMenu !== null && !activeMenu.hidden;

const boundaryFor = (toggle) => toggle.closest('.customer-360-drawer-panel')
    || toggle.closest('[data-customer-360-drawer]')
    || document.body;

const rememberMenuHome = (menu) => {
    if (menuHomes.has(menu) || !(menu.parentElement instanceof HTMLElement)) {
        return;
    }

    menuHomes.set(menu, {
        parent: menu.parentElement,
        next: menu.nextSibling,
    });
};

const restoreMenuHome = (menu) => {
    const home = menuHomes.get(menu);

    menu.style.position = '';
    menu.style.top = '';
    menu.style.left = '';
    menu.style.right = '';
    menu.style.bottom = '';
    menu.style.maxWidth = '';
    menu.style.maxHeight = '';
    menu.style.overflowX = '';
    menu.style.overflowY = '';
    menu.style.width = '';
    menu.style.minWidth = '';
    menu.style.zIndex = '';

    if (!home || menu.parentElement === home.parent) {
        return;
    }

    if (home.next && home.next.parentNode === home.parent) {
        home.parent.insertBefore(menu, home.next);
    } else {
        home.parent.appendChild(menu);
    }
};

/**
 * The drawer body uses overflow-y:auto, which also clips overflow-x.
 * An absolute menu inside that scroller is clipped at the drawer edges.
 * While open, park the menu on the transformed drawer panel and pin it
 * to the visible panel bounds. position:fixed inside that panel is
 * positioned against the panel, not the viewport.
 */
export const placeMenu = (toggle, menu) => {
    const boundary = boundaryFor(toggle);

    rememberMenuHome(menu);

    if (menu.parentElement !== boundary) {
        boundary.appendChild(menu);
    }

    const margin = 8;
    const toggleRect = toggle.getBoundingClientRect();
    const boundRect = boundary.getBoundingClientRect();
    const availableWidth = Math.max(0, boundRect.width - (margin * 2));
    const menuWidth = Math.min(
        menu.scrollWidth || menu.getBoundingClientRect().width || 208,
        availableWidth > 0 ? availableWidth : (menu.scrollWidth || 208),
    );
    const menuHeight = menu.scrollHeight || menu.getBoundingClientRect().height || 0;

    let left = toggleRect.right - menuWidth;
    const minLeft = boundRect.left + margin;
    const maxLeft = boundRect.right - margin - menuWidth;
    left = maxLeft < minLeft ? minLeft : Math.min(Math.max(left, minLeft), maxLeft);

    const spaceBelow = boundRect.bottom - toggleRect.bottom - margin - 8;
    const spaceAbove = toggleRect.top - boundRect.top - margin - 8;
    const openAbove = spaceBelow < 160 && spaceAbove > spaceBelow;
    const maxHeight = Math.max(96, openAbove ? spaceAbove : spaceBelow);
    const visibleHeight = Math.min(menuHeight || maxHeight, maxHeight);

    let top = openAbove
        ? toggleRect.top - 8 - visibleHeight
        : toggleRect.bottom + 8;
    const minTop = boundRect.top + margin;
    const maxTop = boundRect.bottom - margin - visibleHeight;
    top = maxTop < minTop ? minTop : Math.min(Math.max(top, minTop), maxTop);

    const transformed = boundary !== document.body
        && window.getComputedStyle(boundary).transform !== 'none';

    menu.style.position = 'fixed';
    menu.style.right = 'auto';
    menu.style.bottom = 'auto';
    menu.style.width = `${menuWidth}px`;
    menu.style.minWidth = '0';
    menu.style.maxWidth = `${Math.max(menuWidth, 0)}px`;
    menu.style.maxHeight = `${maxHeight}px`;
    menu.style.overflowX = 'hidden';
    menu.style.overflowY = 'auto';
    menu.style.zIndex = '40';
    menu.style.left = `${transformed ? left - boundRect.left : left}px`;
    menu.style.top = `${transformed ? top - boundRect.top : top}px`;
};

const clearCloseTimer = () => {
    if (closeTimer !== null) {
        clearTimeout(closeTimer);
        closeTimer = null;
    }
};

export const closeMenu = () => {
    if (!activeMenu || !activeToggle) {
        return;
    }

    const menu = activeMenu;
    const toggle = activeToggle;

    activeMenu = null;
    activeToggle = null;

    menu.classList.remove('is-open');
    toggle.setAttribute('aria-expanded', 'false');
    restoreMenuHome(menu);

    listenersAbort?.abort();
    listenersAbort = null;

    clearCloseTimer();
    closeTimer = setTimeout(() => {
        menu.hidden = true;
        closeTimer = null;
    }, MENU_ANIM_MS);
};

export const openMenu = (toggle, menu) => {
    if (!(toggle instanceof HTMLElement) || !(menu instanceof HTMLElement)) {
        return;
    }

    if (activeMenu === menu && isMoreMenuOpen()) {
        closeMenu();

        return;
    }

    closeMenu();

    activeToggle = toggle;
    activeMenu = menu;

    const host = toggle.closest('[data-customer-360-content-host]');

    if (host instanceof HTMLElement) {
        menuHosts.set(menu, host);
    }

    toggle.setAttribute('aria-expanded', 'true');
    menu.hidden = false;
    menu.classList.add('is-open');
    placeMenu(toggle, menu);

    listenersAbort?.abort();
    listenersAbort = new AbortController();
    const { signal } = listenersAbort;

    const handleOutsidePointer = (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        if (menu.contains(event.target) || toggle.contains(event.target)) {
            return;
        }

        closeMenu();
    };

    const handleEscape = (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        event.stopPropagation();
        closeMenu();
    };

    const handleMenuClick = (event) => {
        const hostForMenu = menuHosts.get(menu);

        if (!(hostForMenu instanceof HTMLElement) || !(event.target instanceof Element)) {
            return;
        }

        const tabItem = event.target.closest('[data-c360-overflow-tab]');

        if (tabItem instanceof HTMLElement && menu.contains(tabItem)) {
            event.preventDefault();
            event.stopPropagation();

            const tabKey = tabItem.dataset.c360OverflowTab ?? 'overview';
            const anchor = tabItem.dataset.c360OverflowAnchor ?? null;
            const tabButton = hostForMenu.querySelector(`[data-customer-360-tab="${tabKey}"]`);

            if (tabButton instanceof HTMLElement) {
                tabButton.click();
            } else {
                const cardKey = tabKey === 'timeline' ? 'activity' : (tabKey === 'wallet-ledger' ? 'payment' : null);
                hostForMenu.querySelector(cardKey ? `[data-c360-stitch-card="${cardKey}"]` : '[data-c360-stitch-scroll]')
                    ?.scrollIntoView({ block: 'start' });
            }

            if (anchor) {
                window.setTimeout(() => {
                    hostForMenu.querySelector(`#${CSS.escape(anchor)}`)
                        ?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                }, 120);
            }

            closeMenu();

            return;
        }

        if (event.target.closest('[role="menuitem"]')) {
            closeMenu();
        }
    };

    document.addEventListener('pointerdown', handleOutsidePointer, { capture: true, signal });
    document.addEventListener('keydown', handleEscape, { signal });
    menu.addEventListener('click', handleMenuClick, { signal });
    window.addEventListener('resize', () => placeMenu(toggle, menu), { signal });

    const drawerBody = document.querySelector('[data-customer-360-body]');

    drawerBody?.addEventListener('scroll', closeMenu, { passive: true, signal });
};

export const openMoreMenuForHost = (contentHost) => {
    if (!(contentHost instanceof HTMLElement)) {
        return false;
    }

    const toggle = contentHost.querySelector('[data-c360-quick-more-toggle]');
    const menu = toggle?.closest('[data-c360-quick-more-wrap]')?.querySelector('[data-c360-quick-more-menu]');

    if (!(toggle instanceof HTMLElement) || !(menu instanceof HTMLElement)) {
        return false;
    }

    openMenu(toggle, menu);

    return true;
};

export const initMoreMenu = (contentHost) => {
    if (!contentHost || contentHost.dataset.c360MoreMenuInit === 'true') {
        return;
    }

    contentHost.dataset.c360MoreMenuInit = 'true';

    contentHost.addEventListener('click', (event) => {
        const sectionTab = event.target.closest('[data-customer-360-tab]');

        if (sectionTab instanceof HTMLElement && contentHost.contains(sectionTab) && isMoreMenuOpen()) {
            closeMenu();
        }

        const toggle = event.target.closest('[data-c360-quick-more-toggle]');

        if (!toggle || !contentHost.contains(toggle)) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const wrap = toggle.closest('[data-c360-quick-more-wrap]');
        const menu = wrap?.querySelector('[data-c360-quick-more-menu]');

        if (!(menu instanceof HTMLElement)) {
            return;
        }

        if (activeMenu === menu && isMoreMenuOpen()) {
            closeMenu();

            return;
        }

        contentHost.querySelectorAll('[data-c360-quick-more-menu]').forEach((node) => {
            if (node instanceof HTMLElement && node !== menu) {
                node.hidden = true;
                node.classList.remove('is-open');
            }
        });

        contentHost.querySelectorAll('[data-c360-quick-more-toggle]').forEach((node) => {
            if (node instanceof HTMLElement && node !== toggle) {
                node.setAttribute('aria-expanded', 'false');
            }
        });

        openMenu(toggle, menu);
    });
};
