export function setC360CardExpanded(card, expanded) {
    const toggle = card.querySelector('[data-c360-v2-card-toggle]');
    const panel = card.querySelector('[data-c360-v2-card-panel]');

    if (!toggle || !panel) {
        return;
    }

    const title = card.querySelector('.c360-v2-card-title')?.textContent?.trim() ?? 'section';
    toggle.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    toggle.setAttribute('aria-label', `${expanded ? 'Collapse' : 'Expand'} ${title}`);
    panel.hidden = !expanded;
}

export function toggleC360Card(card) {
    const toggle = card.querySelector('[data-c360-v2-card-toggle]');
    const expanded = toggle?.getAttribute('aria-expanded') !== 'true';
    setC360CardExpanded(card, expanded);
}

export function bindC360V2Cards(root, { onClose } = {}) {
    root.addEventListener('click', (event) => {
        const closeButton = event.target.closest('[data-c360-v2-close]');
        if (closeButton) {
            onClose?.();

            return;
        }

        const toggle = event.target.closest('[data-c360-v2-card-toggle]');
        if (toggle) {
            const card = toggle.closest('[data-c360-v2-card]');
            if (card) {
                toggleC360Card(card);
            }

            return;
        }

        const openTimeline = event.target.closest('[data-c360-v2-open-timeline]');
        if (openTimeline) {
            const timelineTab = root.querySelector('[data-customer-360-tab="timeline"]');
            if (timelineTab instanceof HTMLElement) {
                timelineTab.click();
            } else {
                root.querySelector('[data-c360-stitch-card="activity"]')?.scrollIntoView({ block: 'start' });
            }

            return;
        }

        const feedMore = event.target.closest('[data-c360-feed-more]');
        if (feedMore) {
            const preview = feedMore.parentElement?.querySelector('[data-c360-feed-inbound]');
            const collapsed = preview?.classList.toggle('is-clamped') ?? false;
            feedMore.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            feedMore.textContent = collapsed ? 'more' : 'less';

            return;
        }

        const otherOrdersToggle = event.target.closest('[data-c360-other-orders-toggle]');
        if (otherOrdersToggle) {
            const strip = otherOrdersToggle.closest('[data-c360-other-orders-strip]');
            const collapsed = strip?.querySelectorAll('[data-c360-other-orders-collapsed]') ?? [];
            const expanded = otherOrdersToggle.getAttribute('aria-expanded') === 'true';
            collapsed.forEach((row) => {
                row.classList.toggle('d-none', expanded);
            });
            otherOrdersToggle.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            const total = Number(otherOrdersToggle.dataset.totalCount ?? collapsed.length);
            otherOrdersToggle.textContent = expanded ? `Show all (${total})` : 'Show less';

            return;
        }

        const feedToggle = event.target.closest('[data-c360-v2-feed-toggle]');
        if (!feedToggle) {
            return;
        }

        const feed = feedToggle.closest('[data-c360-v2-feed]');
        const extras = feed?.querySelectorAll('[data-c360-v2-feed-extra]') ?? [];
        const reveal = feedToggle.getAttribute('aria-expanded') !== 'true';
        extras.forEach((row) => {
            row.hidden = !reveal;
        });
        feedToggle.setAttribute('aria-expanded', reveal ? 'true' : 'false');
        feedToggle.textContent = reveal ? 'Show less' : 'View all →';
    });
}
