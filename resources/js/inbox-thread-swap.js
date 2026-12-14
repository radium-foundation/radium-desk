const isModifiedClick = (event) => event.metaKey || event.ctrlKey || event.shiftKey || event.altKey || event.button !== 0;

const activateScripts = (root) => {
    root.querySelectorAll('script').forEach((oldScript) => {
        const script = document.createElement('script');
        Array.from(oldScript.attributes).forEach((attr) => {
            script.setAttribute(attr.name, attr.value);
        });
        script.text = oldScript.textContent ?? '';
        oldScript.replaceWith(script);
    });
};

const scrollMessagesToLatest = (pane) => {
    const messages = pane.querySelector('.wa-inbox-messages');
    if (!messages) {
        return;
    }

    const scroll = () => {
        messages.scrollTop = messages.scrollHeight;
    };

    scroll();
    window.requestAnimationFrame(scroll);
};

const parsePaneFromHtml = (html) => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    return doc.querySelector('section.wa-inbox-chat');
};

export const initInboxThreadSwap = ({
    pageRoot,
    threadLinkSelector = 'a.wa-inbox-thread',
    onPaneSwapped,
    onThreadNavigate,
    getCachedPaneHtml,
    storePaneHtml,
}) => {
    const shell = pageRoot.querySelector('.wa-inbox-shell');
    if (!shell) {
        return;
    }

    let fetchController = null;

    const setThreadRowActive = (threadUrl) => {
        const targetPath = new URL(threadUrl, window.location.origin).pathname
            + new URL(threadUrl, window.location.origin).search;

        pageRoot.querySelectorAll(threadLinkSelector).forEach((link) => {
            if (!(link instanceof HTMLAnchorElement)) {
                return;
            }

            const linkPath = new URL(link.href, window.location.origin).pathname
                + new URL(link.href, window.location.origin).search;
            link.classList.toggle('is-active', linkPath === targetPath);
        });
    };

    const setPaneLoading = (loading) => {
        const pane = shell.querySelector('section.wa-inbox-chat');
        if (pane) {
            pane.classList.toggle('wa-inbox-chat--loading', loading);
        }
    };

    const swapPane = async (url, { pushHistory = true } = {}) => {
        if (fetchController) {
            fetchController.abort();
        }

        fetchController = new AbortController();
        setThreadRowActive(url);
        if (typeof onThreadNavigate === 'function') {
            onThreadNavigate();
        } else {
            setPaneLoading(true);
        }

        try {
            let html = typeof getCachedPaneHtml === 'function' ? getCachedPaneHtml(url) : null;
            if (html === null) {
                const response = await fetch(url, {
                    credentials: 'same-origin',
                    headers: {
                        Accept: 'text/html',
                        'X-Inbox-Partial': '1',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: fetchController.signal,
                });

                if (!response.ok) {
                    throw new Error('partial fetch failed');
                }

                html = await response.text();
                if (typeof storePaneHtml === 'function') {
                    storePaneHtml(url, html);
                }
            }

            const nextPane = parsePaneFromHtml(html);
            const currentPane = shell.querySelector('section.wa-inbox-chat');

            if (!nextPane || !currentPane) {
                throw new Error('pane missing');
            }

            currentPane.replaceWith(nextPane);
            activateScripts(nextPane);
            scrollMessagesToLatest(nextPane);

            if (pushHistory) {
                window.history.pushState({ inboxThreadUrl: url }, '', url);
            }

            if (typeof onPaneSwapped === 'function') {
                onPaneSwapped(nextPane, url);
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }

            window.location.assign(url);
        } finally {
            const pane = shell.querySelector('section.wa-inbox-chat');
            if (pane) {
                pane.classList.remove('wa-inbox-chat--loading');
            }
        }
    };

    pageRoot.addEventListener('click', (event) => {
        const link = event.target.closest(threadLinkSelector);
        if (!link || !pageRoot.contains(link) || !(link instanceof HTMLAnchorElement)) {
            return;
        }

        if (isModifiedClick(event)) {
            return;
        }

        if (link.target === '_blank') {
            return;
        }

        event.preventDefault();
        void swapPane(link.href);
    });

    window.addEventListener('popstate', (event) => {
        if (event.state?.inboxListUrl) {
            return;
        }

        const url = event.state?.inboxThreadUrl ?? window.location.href;
        void swapPane(url, { pushHistory: false });
    });
};