import { handleHttpAuthStatus } from '../core/session-lifecycle';
import { updateUnreadBadge } from '../live-notifications';
import { csrfToken } from '../workspace/http';

const markNotificationReadInDom = (item) => {
    item.classList.remove('notification-list-item--unread');
    item.querySelector('[data-notification-unread-dot]')?.remove();
    item.querySelector('[data-notification-mark-read-form]')?.remove();
};

const syncNavbarUnreadBadge = (unreadCount) => {
    const bellRoot = document.getElementById('notification-bell-root');

    if (bellRoot) {
        updateUnreadBadge(bellRoot, unreadCount);
    }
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

const initNotificationsInbox = () => {
    const pageRoot = document.querySelector('[data-notifications-inbox]');

    if (!pageRoot) {
        return;
    }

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

            if (isSingleRead) {
                const item = form.closest('[data-notification-id]');

                if (item instanceof HTMLElement) {
                    markNotificationReadInDom(item);
                }
            }

            if (isMarkAll) {
                document.querySelectorAll('.notification-list-item--unread').forEach((item) => {
                    if (item instanceof HTMLElement) {
                        markNotificationReadInDom(item);
                    }
                });
                pageRoot.querySelector('[data-notifications-mark-all-form]')?.remove();

                const unreadFilterLink = document.querySelector('.btn-group a[href*="unread=1"]');

                if (unreadFilterLink instanceof HTMLAnchorElement) {
                    unreadFilterLink.textContent = `Unread (${unreadCount})`;
                }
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