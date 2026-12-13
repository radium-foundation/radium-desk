import { handleHttpAuthStatus } from '../core/session-lifecycle';
import { updateUnreadBadge } from '../live-notifications';
import { csrfToken } from '../workspace/http';

const formatUnreadPillText = (unreadCount) => (unreadCount > 0 ? `${unreadCount} unread` : 'All caught up');

const markNotificationReadInDom = (item) => {
    item.classList.remove('notification-list-item--unread', 'notif-inbox-row--unread');
    item.classList.remove('notif-inbox-row--action_needed', 'notif-inbox-row--cases_inbox', 'notif-inbox-row--other');
    item.querySelector('[data-notification-unread-dot]')?.remove();
    item.querySelector('[data-notification-mark-read-form]')?.remove();

    const title = item.querySelector('[data-notif-row-title]');

    if (title instanceof HTMLElement) {
        title.classList.remove('fw-semibold');
        title.classList.add('fw-medium', 'text-secondary');
    }
};

const updateUnreadPill = (root, unreadCount) => {
    const pill = root.querySelector('[data-notifications-unread-pill]');

    if (pill) {
        pill.textContent = formatUnreadPillText(unreadCount);
    }

    if (unreadCount === 0) {
        root.querySelector('[data-notifications-mark-all-form]')?.remove();
    }
};

const syncCategoryBadges = (unreadCount) => {
    document.querySelectorAll('[data-notifications-category-badge]').forEach((badge) => {
        if (unreadCount === 0) {
            badge.remove();

            return;
        }

        const key = badge.getAttribute('data-notifications-category-badge');

        if (key === 'all') {
            badge.textContent = String(unreadCount);
        }
    });
};

const syncNavbarUnreadBadge = (unreadCount) => {
    const bellRoot = document.getElementById('notification-bell-root');

    if (bellRoot) {
        updateUnreadBadge(bellRoot, unreadCount);
    }
};

const decrementCategoryBadgesForRow = (item, unreadCount) => {
    const categoryKeys = ['action_needed', 'cases_inbox', 'other'];
    const rowCategory = categoryKeys.find((key) => item.classList.contains(`notif-inbox-row--${key}`));

    if (rowCategory) {
        const badge = document.querySelector(`[data-notifications-category-badge="${rowCategory}"]`);

        if (badge) {
            const next = Math.max(0, Number.parseInt(badge.textContent ?? '0', 10) - 1);

            if (next === 0) {
                badge.remove();
            } else {
                badge.textContent = String(next);
            }
        }
    }

    const allBadge = document.querySelector('[data-notifications-category-badge="all"]');

    if (allBadge) {
        allBadge.textContent = String(unreadCount);
    } else if (unreadCount === 0) {
        syncCategoryBadges(0);
    }
};

const fadeOutAndRemoveRow = (item) => {
    const group = item.closest('[data-notif-date-group]');

    item.classList.add('notif-inbox-row--fading-out');

    window.setTimeout(() => {
        item.remove();

        if (group instanceof HTMLElement && group.querySelectorAll('[data-notification-id]').length === 0) {
            group.remove();
        }
    }, 200);
};

const postMarkRead = async (url) => {
    const response = await fetch(url, {
        method: 'POST',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            'X-CSRF-TOKEN': csrfToken(),
        },
    });

    const authResult = await handleHttpAuthStatus(response);

    if (authResult.action === 'redirect' || authResult.action === 'reload' || !response.ok) {
        return null;
    }

    return response.json();
};

const isUnreadOnlyView = () => {
    const params = new URLSearchParams(window.location.search);

    return params.get('unread') === '1';
};

export const syncNotificationsInboxFromUnreadCount = (unreadCount) => {
    const pageRoot = document.querySelector('[data-notifications-inbox]');

    if (!pageRoot) {
        return;
    }

    updateUnreadPill(pageRoot, unreadCount);

    if (unreadCount === 0) {
        document.querySelectorAll('.notification-list-item--unread').forEach((item) => {
            if (!(item instanceof HTMLElement)) {
                return;
            }

            if (isUnreadOnlyView()) {
                fadeOutAndRemoveRow(item);
            } else {
                markNotificationReadInDom(item);
            }
        });
        syncCategoryBadges(0);
    } else {
        syncCategoryBadges(unreadCount);
    }
};

const initNotificationsInbox = () => {
    const pageRoot = document.querySelector('[data-notifications-inbox]');

    if (!pageRoot) {
        return;
    }

    document.addEventListener('notifications:unread-count', (event) => {
        const unreadCount = Number(event.detail?.unreadCount ?? 0);
        syncNotificationsInboxFromUnreadCount(unreadCount);
        syncNavbarUnreadBadge(unreadCount);
    });

    document.addEventListener('submit', async (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement)) {
            return;
        }

        const isSingleRead = form.matches('[data-notification-mark-read-form]');
        const isMarkAll = form.matches('[data-notifications-mark-all-form]');

        if (!isSingleRead && !isMarkAll) {
            return;
        }

        event.preventDefault();

        const submitButton = form.querySelector('button[type="submit"]');

        if (submitButton instanceof HTMLButtonElement) {
            submitButton.disabled = true;
        }

        try {
            const data = await postMarkRead(form.action);

            if (!data?.ok) {
                form.submit();

                return;
            }

            const unreadCount = Number(data.unread_count ?? 0);
            syncNavbarUnreadBadge(unreadCount);
            updateUnreadPill(pageRoot, unreadCount);

            if (isSingleRead) {
                const item = form.closest('[data-notification-id]');

                if (item instanceof HTMLElement) {
                    if (unreadCount === 0) {
                        syncCategoryBadges(0);
                    } else {
                        decrementCategoryBadgesForRow(item, unreadCount);
                    }

                    if (isUnreadOnlyView()) {
                        fadeOutAndRemoveRow(item);
                    } else {
                        markNotificationReadInDom(item);
                    }
                }
            }

            if (isMarkAll) {
                document.querySelectorAll('.notification-list-item--unread').forEach((item) => {
                    if (!(item instanceof HTMLElement)) {
                        return;
                    }

                    if (isUnreadOnlyView()) {
                        fadeOutAndRemoveRow(item);
                    } else {
                        markNotificationReadInDom(item);
                    }
                });
                syncCategoryBadges(0);
            }
        } catch (error) {
            form.submit();
        } finally {
            if (submitButton instanceof HTMLButtonElement) {
                submitButton.disabled = false;
            }
        }
    });
};

document.addEventListener('DOMContentLoaded', initNotificationsInbox);