const SIDEBAR_STORAGE_KEY = 'radium.sidebarExpanded';

export const isSidebarExpanded = () =>
    document.documentElement.classList.contains('sidebar-expanded');

export const applySidebarState = (expanded) => {
    document.documentElement.classList.toggle('sidebar-expanded', expanded);
};

const collapseSidebar = () => {
    if (isSidebarExpanded()) {
        applySidebarState(false);
    }
};

const scrollActiveNavItemIntoView = () => {
    const nav = document.querySelector('.app-sidebar nav');
    const activeLink = nav?.querySelector('.nav-link.active');

    activeLink?.scrollIntoView({ block: 'nearest' });
};

const isSidebarNavigationLink = (target) => {
    const link = target.closest?.('.app-sidebar a[href]');

    if (!link) {
        return false;
    }

    const href = link.getAttribute('href')?.trim() ?? '';

    if (href === '' || href === '#') {
        return false;
    }

    if (link.matches('[data-submenu-toggle], [data-bs-toggle="collapse"]')) {
        return false;
    }

    return true;
};

const isOutsideSidebarInteraction = (target) =>
    !target.closest?.('.app-sidebar') && !target.closest?.('[data-sidebar-toggle]');

export const initSidebar = () => {
    try {
        localStorage.removeItem(SIDEBAR_STORAGE_KEY);
    } catch {
        // Ignore storage access errors.
    }

    applySidebarState(false);
    scrollActiveNavItemIntoView();

    document.querySelectorAll('[data-sidebar-toggle]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.stopPropagation();
            const expanded = !isSidebarExpanded();
            applySidebarState(expanded);
        });
    });

    document.addEventListener(
        'pointerdown',
        (event) => {
            if (!isSidebarExpanded()) {
                return;
            }

            if (isOutsideSidebarInteraction(event.target)) {
                collapseSidebar();
            }
        },
        true,
    );

    document.querySelector('.app-sidebar')?.addEventListener('click', (event) => {
        if (!isSidebarExpanded()) {
            return;
        }

        if (isSidebarNavigationLink(event.target)) {
            collapseSidebar();
        }
    });

    document.addEventListener('change', (event) => {
        if (!isSidebarExpanded()) {
            return;
        }

        if (isOutsideSidebarInteraction(event.target)) {
            collapseSidebar();
        }
    });

    document.addEventListener('keydown', (event) => {
        if (!isSidebarExpanded()) {
            return;
        }

        if (event.key === 'Escape') {
            collapseSidebar();
        }
    });

    window.addEventListener('blur', () => {
        collapseSidebar();
    });

    window.addEventListener('hashchange', () => {
        collapseSidebar();
    });

    window.addEventListener('popstate', () => {
        collapseSidebar();
    });
};