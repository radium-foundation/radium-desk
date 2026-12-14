const LIST_PARTIAL_HEADERS = {
    Accept: 'application/json',
    'X-Requested-With': 'XMLHttpRequest',
    'X-Inbox-List-Partial': '1',
};

const parsePaneFromHtml = (html) => {
    const doc = new DOMParser().parseFromString(html, 'text/html');
    return doc.querySelector('section.wa-inbox-chat');
};

const showListSkeleton = (pageRoot) => {
    const host = pageRoot.querySelector('#emailInboxThreadListHost');
    if (!host) {
        return;
    }

    host.classList.add('is-shimmer');
    host.innerHTML = `
        <ul class="wa-inbox-thread-list list-unstyled mb-0 email-inbox-thread-list-skeleton" aria-hidden="true">
            ${Array.from({ length: 8 }, () => `
                <li class="email-inbox-skeleton-row">
                    <span class="email-inbox-skeleton-line email-inbox-skeleton-line--title"></span>
                    <span class="email-inbox-skeleton-line email-inbox-skeleton-line--subtitle"></span>
                    <span class="email-inbox-skeleton-line email-inbox-skeleton-line--preview"></span>
                </li>
            `).join('')}
        </ul>
    `;
};

const TABS_WITHOUT_NEEDS_REPLY = new Set(['auto', 'sent', 'spam']);

const parseInboxFilterState = (href) => {
    const url = new URL(href, window.location.origin);
    const tab = url.searchParams.get('tab') || 'customers';
    const q = url.searchParams.get('q') ?? '';
    const globalSearch = q.trim() !== '';
    const owner = url.searchParams.get('owner') || 'all';
    const tabWithoutNeedsReply = TABS_WITHOUT_NEEDS_REPLY.has(tab);
    let effectiveNeedsReply;

    if (url.searchParams.has('needs_reply')) {
        effectiveNeedsReply = url.searchParams.get('needs_reply') === '1';
    } else {
        effectiveNeedsReply = ! tabWithoutNeedsReply;
    }

    return {
        url,
        tab,
        q,
        globalSearch,
        owner,
        effectiveNeedsReply,
        tabWithoutNeedsReply,
    };
};

const buildInboxIndexHref = (filters, extra = {}) => {
    const hrefBase = new URL(window.location.pathname, window.location.origin);
    const params = {
        tab: extra.tab ?? filters.tab,
        needs_reply: extra.needs_reply,
        owner: extra.owner ?? (filters.owner !== 'all' ? filters.owner : null),
        q: extra.q ?? (filters.q.trim() !== '' ? filters.q : null),
        thread_id: extra.thread_id ?? null,
    };

    Object.entries(params).forEach(([key, value]) => {
        if (value === null || value === undefined || value === '') {
            return;
        }

        hrefBase.searchParams.set(key, String(value));
    });

    const tab = params.tab ?? 'customers';
    if (TABS_WITHOUT_NEEDS_REPLY.has(String(tab))) {
        hrefBase.searchParams.delete('needs_reply');
    } else if (! hrefBase.searchParams.has('needs_reply')) {
        hrefBase.searchParams.set('needs_reply', filters.effectiveNeedsReply ? '1' : '0');
    }

    return hrefBase.toString();
};

const buildNeedsReplyToggleHref = (filters) => {
    if (filters.globalSearch) {
        return buildInboxIndexHref(filters, {
            tab: 'customers',
            needs_reply: '1',
            q: null,
            thread_id: null,
        });
    }

    const tab = TABS_WITHOUT_NEEDS_REPLY.has(filters.tab) ? 'customers' : filters.tab;

    return buildInboxIndexHref(filters, {
        tab,
        needs_reply: filters.effectiveNeedsReply ? '0' : '1',
        thread_id: null,
    });
};

const buildTabHref = (filters, tabKey) => {
    const extra = {
        tab: tabKey,
        thread_id: null,
    };

    if (TABS_WITHOUT_NEEDS_REPLY.has(tabKey)) {
        extra.needs_reply = null;
    } else {
        extra.needs_reply = filters.effectiveNeedsReply ? '1' : '0';
    }

    return buildInboxIndexHref(filters, extra);
};

const syncFilterControlsFromUrl = (pageRoot, targetHref) => {
    const filters = parseInboxFilterState(targetHref);
    const needsReplyActive = filters.effectiveNeedsReply && ! filters.globalSearch;

    pageRoot.querySelectorAll('a.wa-inbox-tab').forEach((link) => {
        if (!(link instanceof HTMLAnchorElement)) {
            return;
        }

        const tabKey = new URL(link.href, window.location.origin).searchParams.get('tab');
        if (! tabKey) {
            return;
        }

        link.classList.toggle('is-active', tabKey === filters.tab);
        link.href = buildTabHref(filters, tabKey);
    });

    const needsReplyLink = pageRoot.querySelector('a.wa-inbox-needs-reply');
    if (needsReplyLink instanceof HTMLAnchorElement) {
        needsReplyLink.classList.toggle('is-active', needsReplyActive);
        needsReplyLink.href = buildNeedsReplyToggleHref(filters);
    }

    const ownerPill = pageRoot.querySelector('.wa-inbox-owner-pill');
    const ownerLinks = pageRoot.querySelectorAll('.wa-inbox-owner-filter a.dropdown-item');
    let ownerLabel = 'All';
    let ownerTitle = 'All Agents';

    ownerLinks.forEach((item) => {
        if (!(item instanceof HTMLAnchorElement)) {
            return;
        }

        const href = new URL(item.href, window.location.origin);
        const ownerParam = href.searchParams.get('owner');
        const isAll = ownerParam === null || ownerParam === '';
        const isUnassigned = ownerParam === 'unassigned';
        const isActive = filters.owner === 'all'
            ? isAll
            : (isUnassigned ? filters.owner === 'unassigned' : ownerParam === filters.owner);

        item.classList.toggle('active', isActive);

        if (isActive) {
            if (isAll) {
                ownerLabel = 'All';
                ownerTitle = 'All Agents';
            } else if (isUnassigned) {
                ownerLabel = 'Unassigned';
                ownerTitle = 'Unassigned';
            } else {
                ownerLabel = item.textContent?.trim() || 'Agent';
                ownerTitle = item.getAttribute('title') || ownerLabel;
            }
        }
    });

    if (ownerPill) {
        ownerPill.setAttribute('title', ownerTitle);
        ownerPill.textContent = `Owner: ${ownerLabel}`;
    }

    return filters;
};

const resetPaneToEmptyState = (shell) => {
    const current = shell.querySelector('section.wa-inbox-chat');
    if (!current) {
        return;
    }

    const empty = document.createElement('section');
    empty.className = 'wa-inbox-chat';
    empty.innerHTML = '<div class="wa-inbox-empty-state p-5 text-muted">Select a thread to read and reply.</div>';
    current.replaceWith(empty);
};

const showPaneSkeleton = (shell) => {
    const current = shell.querySelector('section.wa-inbox-chat');
    if (!current) {
        return;
    }

    const skeleton = document.createElement('section');
    skeleton.className = 'wa-inbox-chat wa-inbox-chat--loading email-inbox-pane-skeleton';
    skeleton.setAttribute('aria-busy', 'true');
    skeleton.innerHTML = `
        <header class="wa-inbox-chat-header">
            <div class="w-100">
                <span class="email-inbox-skeleton-line email-inbox-skeleton-line--pane-title d-block mb-2"></span>
                <span class="email-inbox-skeleton-line email-inbox-skeleton-line--pane-sub d-block"></span>
            </div>
        </header>
        <div class="wa-inbox-messages email-inbox-messages email-inbox-pane-skeleton-messages">
            ${Array.from({ length: 4 }, (_, i) => `
                <div class="email-inbox-skeleton-bubble ${i % 2 === 0 ? 'align-self-start' : 'align-self-end ms-auto'}"></div>
            `).join('')}
        </div>
    `;
    current.replaceWith(skeleton);
};

const updateNeedsReplyBadge = (pageRoot, count) => {
    const link = pageRoot.querySelector('.wa-inbox-needs-reply');
    if (!link) {
        return;
    }

    let badge = link.querySelector('.wa-inbox-needs-reply-count');
    const safeCount = Number(count) || 0;
    const needsReplyActive = link.classList.contains('is-active');

    if (!needsReplyActive || safeCount <= 0) {
        badge?.remove();

        return;
    }

    if (!badge) {
        badge = document.createElement('sup');
        badge.className = 'wa-inbox-needs-reply-count';
        link.appendChild(badge);
    }

    badge.textContent = String(safeCount);
    badge.setAttribute('aria-label', `${safeCount} need reply`);
};

const showListHydrationError = (pageRoot, retryHydrateList) => {
    const host = pageRoot.querySelector('#emailInboxThreadListHost');
    if (!host) {
        return;
    }

    host.classList.remove('is-shimmer');
    host.innerHTML = `
        <div class="email-inbox-list-hydrate-error px-3 py-4 text-center" role="alert">
            <p class="mb-2 text-secondary small">Could not load the thread list.</p>
            <button type="button" class="btn btn-sm btn-outline-primary" data-email-inbox-retry>
                Retry
            </button>
        </div>
    `;

    const retryButton = host.querySelector('[data-email-inbox-retry]');
    retryButton?.addEventListener('click', () => {
        showListSkeleton(pageRoot);
        void retryHydrateList().catch(() => {
            pageRoot.dataset.deferHydration = '0';
            showListHydrationError(pageRoot, retryHydrateList);
        });
    });
};

const applyListHtml = (pageRoot, listHtml) => {
    const host = pageRoot.querySelector('#emailInboxThreadListHost');
    if (!host || typeof listHtml !== 'string') {
        return;
    }

    host.classList.remove('is-shimmer');
    host.innerHTML = listHtml.trim();
};

export const fetchEmailInboxListPartial = async (url) => {
    const fetchUrl = new URL(url, window.location.origin);
    fetchUrl.searchParams.set('list_partial', '1');

    const response = await fetch(fetchUrl.toString(), {
        credentials: 'same-origin',
        cache: 'no-store',
        headers: LIST_PARTIAL_HEADERS,
    });

    if (!response.ok) {
        throw new Error('list partial failed');
    }

    const contentType = response.headers.get('content-type') ?? '';
    if (!contentType.includes('application/json')) {
        throw new Error('list partial expected JSON');
    }

    return response.json();
};

export const initEmailInboxHydrate = (pageRoot, { onPaneHydrated } = {}) => {
    const shell = pageRoot.querySelector('.wa-inbox-shell');
    if (!shell) {
        return { clearPanePrefetch: () => {} };
    }

    let listRequestSeq = 0;

    const hydrateList = async (url = window.location.href) => {
        const requestSeq = ++listRequestSeq;

        try {
            const payload = await fetchEmailInboxListPartial(url);
            if (requestSeq !== listRequestSeq) {
                return null;
            }

            if (typeof payload.list_html === 'string') {
                applyListHtml(pageRoot, payload.list_html);
            }

            updateNeedsReplyBadge(pageRoot, payload.needs_reply_count);
            pageRoot.dataset.deferHydration = '0';

            return payload;
        } catch (error) {
            if (requestSeq !== listRequestSeq) {
                return null;
            }

            throw error;
        }
    };

    const hydratePaneFromUrl = async (url) => {
        const response = await fetch(url, {
            credentials: 'same-origin',
            headers: {
                Accept: 'text/html',
                'X-Inbox-Partial': '1',
                'X-Requested-With': 'XMLHttpRequest',
            },
        });

        if (!response.ok) {
            throw new Error('pane partial failed');
        }

        const html = await response.text();
        const nextPane = parsePaneFromHtml(html);
        const currentPane = shell.querySelector('section.wa-inbox-chat');
        if (!nextPane || !currentPane) {
            throw new Error('pane missing');
        }

        currentPane.replaceWith(nextPane);
        if (typeof onPaneHydrated === 'function') {
            onPaneHydrated(nextPane, url);
        }
    };

    const runDeferredListHydration = async () => {
        try {
            await hydrateList();
        } catch {
            await new Promise((resolve) => {
                window.setTimeout(resolve, 1500);
            });

            try {
                await hydrateList();
            } catch {
                pageRoot.dataset.deferHydration = '0';
                showListHydrationError(pageRoot, () => hydrateList());

                return;
            }
        }

        if (pageRoot.dataset.activeThread?.trim()) {
            try {
                await hydratePaneFromUrl(window.location.href);
            } catch {
                // pane hydration failure should not reload the full page
            }
        }
    };

    if (pageRoot.dataset.deferHydration === '1') {
        void runDeferredListHydration();
    }

    const navigateWithListPartial = (href, { resetPane = false } = {}) => {
        syncFilterControlsFromUrl(pageRoot, href);

        if (resetPane) {
            resetPaneToEmptyState(shell);
            pageRoot.dataset.activeThread = '';
        }

        showListSkeleton(pageRoot);
        window.history.pushState({ inboxListUrl: href }, '', href);

        void hydrateList(href).catch(() => {
            pageRoot.dataset.deferHydration = '0';
            showListHydrationError(pageRoot, () => hydrateList(href));
        });
    };

    window.addEventListener('popstate', (event) => {
        if (! pageRoot.isConnected || ! event.state?.inboxListUrl) {
            return;
        }

        const targetHref = event.state.inboxListUrl;
        syncFilterControlsFromUrl(pageRoot, targetHref);

        const targetUrl = new URL(targetHref, window.location.origin);
        if (! targetUrl.searchParams.get('thread_id')?.trim()) {
            resetPaneToEmptyState(shell);
            pageRoot.dataset.activeThread = '';
        }

        showListSkeleton(pageRoot);
        void hydrateList(targetHref).catch(() => {
            pageRoot.dataset.deferHydration = '0';
            showListHydrationError(pageRoot, () => hydrateList(targetHref));
        });
    });

    pageRoot.addEventListener('click', (event) => {
        const tabLink = event.target.closest('a.wa-inbox-tab');
        if (tabLink && pageRoot.contains(tabLink) && !event.metaKey && !event.ctrlKey) {
            event.preventDefault();
            navigateWithListPartial(tabLink.href, { resetPane: true });

            return;
        }

        const needsReplyLink = event.target.closest('a.wa-inbox-needs-reply');
        if (needsReplyLink && pageRoot.contains(needsReplyLink) && !event.metaKey && !event.ctrlKey) {
            event.preventDefault();
            navigateWithListPartial(needsReplyLink.href, { resetPane: true });

            return;
        }

        const ownerLink = event.target.closest('.wa-inbox-owner-filter a.dropdown-item');
        if (ownerLink && pageRoot.contains(ownerLink) && !event.metaKey && !event.ctrlKey) {
            event.preventDefault();
            navigateWithListPartial(ownerLink.href, { resetPane: false });
        }
    });

    return {
        showListSkeleton: () => showListSkeleton(pageRoot),
        showPaneSkeleton: () => showPaneSkeleton(shell),
        clearPanePrefetch: () => {},
    };
};

export const createEmailInboxPanePrefetch = () => {
    const cache = new Map();
    const ttlMs = 15000;

    const get = (url) => {
        const entry = cache.get(url);
        if (!entry) {
            return null;
        }

        if (Date.now() > entry.expires) {
            cache.delete(url);

            return null;
        }

        return entry.html;
    };

    const set = (url, html) => {
        cache.set(url, {
            html,
            expires: Date.now() + ttlMs,
        });
    };

    const prefetch = async (url) => {
        if (get(url) !== null) {
            return;
        }

        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Inbox-Partial': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) {
                return;
            }

            const html = await response.text();
            if (parsePaneFromHtml(html)) {
                set(url, html);
            }
        } catch {
            // ignore prefetch errors
        }
    };

    return { get, set, prefetch, clear: () => cache.clear() };
};