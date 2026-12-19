const DRAWER_OPEN_CLASS = 'is-open';
const BODY_OPEN_CLASS = 'refund-review-drawer-open';

const drawerRoot = () => document.querySelector('[data-refund-review-drawer]');

const setHidden = (el, hidden) => {
    if (!el) {
        return;
    }

    el.hidden = hidden;
};

const closeDrawer = () => {
    const root = drawerRoot();
    if (!root) {
        return;
    }

    root.classList.remove(DRAWER_OPEN_CLASS);
    root.setAttribute('aria-hidden', 'true');
    document.body.classList.remove(BODY_OPEN_CLASS);
};

const openDrawerShell = () => {
    const root = drawerRoot();
    if (!root) {
        return null;
    }

    root.classList.add(DRAWER_OPEN_CLASS);
    root.setAttribute('aria-hidden', 'false');
    document.body.classList.add(BODY_OPEN_CLASS);

    return root;
};

const activateReviewTabs = (scope) => {
    const Tab = globalThis.bootstrap?.Tab;
    if (!Tab || !scope) {
        return;
    }

    scope.querySelectorAll('[data-bs-toggle="tab"]').forEach((trigger) => {
        trigger.addEventListener('shown.bs.tab', () => {});
        Tab.getOrCreateInstance(trigger);
    });
};

const loadDrawer = async (drawerUrl, showUrl) => {
    const root = openDrawerShell();
    if (!root) {
        window.location.href = showUrl;
        return;
    }

    const loading = root.querySelector('[data-refund-drawer-loading]');
    const error = root.querySelector('[data-refund-drawer-error]');
    const content = root.querySelector('[data-refund-drawer-content]');
    const fullPage = root.querySelector('[data-refund-drawer-fullpage]');
    const title = root.querySelector('#refundReviewDrawerTitle');

    setHidden(loading, false);
    error?.classList.add('d-none');
    if (error) {
        error.textContent = '';
    }
    if (content) {
        content.innerHTML = '';
    }
    if (fullPage) {
        fullPage.hidden = false;
        fullPage.setAttribute('href', showUrl);
    }

    try {
        const response = await fetch(drawerUrl, {
            headers: {
                Accept: 'text/html',
                'X-Requested-With': 'XMLHttpRequest',
            },
            credentials: 'same-origin',
        });

        if (!response.ok) {
            throw new Error('Unable to load refund details.');
        }

        const html = await response.text();
        if (content) {
            content.innerHTML = html;
            const reference = content.querySelector('[data-refund-drawer-reference]')?.dataset?.refundDrawerReference;
            if (title && reference) {
                title.textContent = reference;
            }
            activateReviewTabs(content);
        }
    } catch (err) {
        if (error) {
            error.textContent = err instanceof Error ? err.message : 'Unable to load refund details.';
            error.classList.remove('d-none');
        }
    } finally {
        setHidden(loading, true);
    }
};

const drawerTargetFromEvent = (event) => {
    const trigger = event.target.closest('[data-refund-drawer-open]');
    if (!trigger) {
        return null;
    }

    const nestedLink = event.target.closest('a[href]');
    if (nestedLink && !nestedLink.hasAttribute('data-refund-drawer-open')) {
        return null;
    }

    const host = trigger.closest('[data-refund-id]') ?? trigger;
    const drawerUrl = trigger.dataset.refundDrawerUrl
        || host.dataset.refundDrawerUrl
        || trigger.getAttribute('href');
    const showUrl = trigger.dataset.refundShowUrl
        || host.dataset.refundShowUrl
        || trigger.getAttribute('href');

    if (!drawerUrl || !showUrl) {
        return null;
    }

    return { drawerUrl, showUrl };
};

export const initRefundReviewDrawer = () => {
    if (!drawerRoot() || document.body.dataset.refundReviewDrawerBound === '1') {
        return;
    }

    document.body.dataset.refundReviewDrawerBound = '1';

    document.addEventListener('click', (event) => {
        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const closeTrigger = event.target.closest('[data-refund-drawer-close], [data-refund-drawer-backdrop]');
        if (closeTrigger) {
            event.preventDefault();
            closeDrawer();
            return;
        }

        const target = drawerTargetFromEvent(event);
        if (!target) {
            return;
        }

        event.preventDefault();
        void loadDrawer(target.drawerUrl, target.showUrl);
    });

    document.addEventListener('keydown', (event) => {
        if (event.key === 'Escape' && drawerRoot()?.classList.contains(DRAWER_OPEN_CLASS)) {
            closeDrawer();
        }
    });
};
