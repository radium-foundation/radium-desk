import { getWorkspaceSession } from './workspace/session';
import { rememberLastCustomer } from './agent-dashboard';
import { initUnifiedTimeline } from './unified-timeline';
import { initCustomer360Cockpit } from './customer-360-cockpit';
import { bindC360V2Cards } from './customer-360-v2-cards';
import { initServiceCaseEmailWorkspace, relocateServiceCaseEmailModalFromContent } from './service-case-email-workspace';
import { initServiceCaseWhatsAppPanel, relocateServiceCaseWhatsAppPanel } from './service-case-whatsapp-panel';
import { initMoreMenu, closeMenu as closeMoreMenu, isMoreMenuOpen, openMoreMenuForHost } from './customer-360-more-menu';
import { initConversationWorkspace } from './conversation-workspace';
import { handleHttpAuthStatus } from './core/session-lifecycle';
import { bindSendReviewPopover, closeSendReviewPopovers, hasOpenSendReviewPopover } from './customer-360-review-request';
import { initUpiQrSender } from './upi-qr-sender';

const SESSION_REASON = 'customer-360-drawer';

const c360Fetch = async (url, options) => {
    const response = await fetch(url, options);
    const authResult = await handleHttpAuthStatus(response);

    if (authResult.action === 'redirect' || authResult.action === 'reload') {
        return null;
    }

    return response;
};

let customer360RefreshAbortController = null;

const logCustomer360Failure = (endpoint, status, context, error = null) => {
    if (!import.meta.env?.DEV) {
        return;
    }

    console.error('[Customer 360] Request failed', {
        context,
        endpoint,
        status,
        error,
    });
};

export const cleanupOrphanedBootstrapModalChrome = () => {
    document.querySelectorAll('.modal-backdrop').forEach((backdrop) => backdrop.remove());
    document.body.classList.remove('modal-open');
    document.body.style.removeProperty('overflow');
    document.body.style.removeProperty('padding-right');
};

export const disposeCommercialRestoreModalElement = (modalEl) => {
    if (!(modalEl instanceof HTMLElement)) {
        return;
    }

    const Modal = globalThis.bootstrap?.Modal;
    const instance = Modal?.getInstance(modalEl);

    if (instance) {
        instance.dispose();
    }

    modalEl.classList.remove('show');
    modalEl.removeAttribute('aria-modal');
    modalEl.setAttribute('aria-hidden', 'true');
    modalEl.style.removeProperty('display');
    modalEl.remove();
};

export const teardownCommercialRestoreModals = () => {
    document.querySelectorAll('[data-commercial-restore-modal]').forEach(disposeCommercialRestoreModalElement);
    cleanupOrphanedBootstrapModalChrome();
};

export const relocateCommercialRestoreModalFromContent = (contentRoot) => {
    if (!(contentRoot instanceof HTMLElement)) {
        return null;
    }

    document.querySelectorAll('[data-commercial-restore-modal]').forEach((existing) => {
        if (!contentRoot.contains(existing)) {
            disposeCommercialRestoreModalElement(existing);
        }
    });

    cleanupOrphanedBootstrapModalChrome();

    const modal = contentRoot.querySelector('[data-commercial-restore-modal]');

    if (!(modal instanceof HTMLElement)) {
        return null;
    }

    let host = document.querySelector('[data-c360-commercial-restore-modal-portal]');

    if (!(host instanceof HTMLElement)) {
        host = document.createElement('div');
        host.className = 'c360-commercial-restore-modal-portal';
        host.dataset.c360CommercialRestoreModalPortal = '';
        document.body.appendChild(host);
    } else if (host.parentElement !== document.body) {
        document.body.appendChild(host);
    }

    host.querySelectorAll('[data-commercial-restore-modal]').forEach((stale) => {
        if (stale !== modal) {
            disposeCommercialRestoreModalElement(stale);
        }
    });

    if (modal.parentElement !== host) {
        host.appendChild(modal);
    }

    return modal;
};

const drawerContentUrl = (baseUrl, incidentId, options = {}) => {
    const url = new URL(`${baseUrl}/${incidentId}/customer-360`, window.location.origin);

    if (options.conversationWorkspace) {
        url.searchParams.set('cw', '1');
    }

    if (typeof options.callId === 'string' && options.callId !== '') {
        url.searchParams.set('call_id', options.callId);
    }

    if (typeof options.historicalInvoice === 'string' && options.historicalInvoice !== '') {
        url.searchParams.set('historical_invoice', options.historicalInvoice);
    }

    return `${url.pathname}${url.search}`;
};

const incidentIdFromCustomer360Url = (url) => {
    const match = String(url).match(/\/(\d+)\/customer-360(?:\/|$|\?)/);

    return match ? match[1] : null;
};

const hashContent = async (content) => {
    if (!content || !globalThis.crypto?.subtle) {
        return null;
    }

    const digest = await globalThis.crypto.subtle.digest(
        'SHA-256',
        new TextEncoder().encode(content),
    );

    return Array.from(new Uint8Array(digest))
        .map((byte) => byte.toString(16).padStart(2, '0'))
        .join('');
};

const copyTextToClipboard = async (text) => {
    await navigator.clipboard.writeText(text);
};

const COPY_SUCCESS_MS = 1500;

const showInlineCopySuccess = (button) => {
    const icon = button.querySelector('[data-customer-360-copy-icon]');
    const check = button.querySelector('[data-customer-360-copy-check]');
    const label = button.dataset.copyLabel ?? 'Value';

    if (!icon || !check) {
        return;
    }

    if (button.dataset.copyResetTimer) {
        clearTimeout(Number(button.dataset.copyResetTimer));
    }

    icon.hidden = true;
    check.hidden = false;
    button.classList.add('is-copied');
    button.setAttribute('aria-label', `${label} copied`);

    const timerId = setTimeout(() => {
        icon.hidden = false;
        check.hidden = true;
        button.classList.remove('is-copied');
        button.setAttribute('aria-label', `Copy ${label}`);
        delete button.dataset.copyResetTimer;
    }, COPY_SUCCESS_MS);

    button.dataset.copyResetTimer = String(timerId);
};

const isInteractiveTarget = (target) => {
    if (!(target instanceof Element)) {
        return false;
    }

    return Boolean(
        target.closest([
            'button',
            'input',
            'textarea',
            'select',
            'label',
            '[data-workspace-trigger]',
            '[data-inline-transaction]',
            '[data-inline-serial]',
            '[data-copyable-identifier]',
            '.copyable-identifier',
            '.dashboard-select-cell',
            '[data-dashboard-activity-stream-toggle]',
            '[data-activity-thread-toggle]',
            '[data-hardware-fulfilment-link]',
            '[data-hardware-action-dialog]',
            '[data-hardware-serial-summary]',
            '[data-hardware-serial-toggle]',
            '[data-hardware-serial-panel]',
            '[data-hardware-select]',
            '[data-hardware-select-all]',
            '[data-hardware-product-detail]',
            '[data-hardware-open-selected]',
            '[data-hardware-clear-selected]',
            '[data-oem-warranty-check]',
        ].join(', '))
    );
};

const resolveCustomer360Trigger = (target, pageRoot) => {
    if (!(target instanceof Element)) {
        return null;
    }

    const activityEntry = target.closest('[data-dashboard-activity-entry][data-incident-id]');

    if (activityEntry && pageRoot.contains(activityEntry)) {
        return {
            incidentId: activityEntry.getAttribute('data-incident-id'),
            referenceLabel: activityEntry.getAttribute('data-customer-360-label')
                ?? activityEntry.querySelector('.dashboard-activity-entry-incident-label')?.textContent?.trim()
                ?? '',
        };
    }

    const row = target.closest('tr[data-incident-id]');

    if (row && pageRoot.contains(row)) {
        return {
            incidentId: row.dataset.incidentId,
            referenceLabel: row.getAttribute('data-customer-360-label')?.trim()
                || row.querySelector('.case-reference-link')?.textContent?.trim()
                || '',
        };
    }

    return null;
};

const positionCustomerOrdersPopover = (wrap) => {
    const popover = wrap.querySelector('.c360-orders-popover');
    const panel = wrap.closest('[data-customer-360-panel]');

    if (!(popover instanceof HTMLElement) || !(panel instanceof HTMLElement)) {
        return;
    }

    const wasHidden = getComputedStyle(popover).display === 'none';
    if (wasHidden) {
        popover.style.display = 'flex';
    }

    popover.style.left = '0px';
    const margin = 8;
    const panelRect = panel.getBoundingClientRect();
    const popRect = popover.getBoundingClientRect();
    let shift = 0;

    if (popRect.width > 0) {
        if (popRect.right > panelRect.right - margin) {
            shift -= popRect.right - (panelRect.right - margin);
        }
        if (popRect.left + shift < panelRect.left + margin) {
            shift += (panelRect.left + margin) - (popRect.left + shift);
        }
    }

    popover.style.left = `${shift}px`;

    if (wasHidden) {
        popover.style.display = '';
    }
};

const dismissCustomerOrdersPopover = (wrap) => {
    wrap.classList.remove('is-pinned');
    wrap.classList.add('is-dismissed');
    const toggle = wrap.querySelector('[data-c360-orders-toggle]');
    if (toggle instanceof HTMLElement) {
        toggle.setAttribute('aria-expanded', 'false');
    }
};

const dismissCustomerOrdersPopovers = (root) => {
    root.querySelectorAll('[data-c360-orders-popover-wrap]').forEach((wrap) => {
        if (wrap instanceof HTMLElement) {
            dismissCustomerOrdersPopover(wrap);
        }
    });
};

const customerOrdersPopoverIsOpen = (root) => Array.from(root.querySelectorAll('.c360-orders-popover')).some((popover) => (
    popover instanceof HTMLElement && getComputedStyle(popover).display !== 'none'
));

const bindCustomerOrdersPopover = (contentHost) => {
    if (contentHost.dataset.c360OrdersPopoverBound === 'true') {
        return;
    }

    contentHost.dataset.c360OrdersPopoverBound = 'true';

    contentHost.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        const switcher = event.target.closest('[data-c360-switch-incident]');
        if (switcher instanceof HTMLElement) {
            const incidentId = switcher.getAttribute('data-incident-id');
            if (!incidentId) {
                return;
            }

            event.preventDefault();
            document.dispatchEvent(new CustomEvent('customer360:open', {
                detail: {
                    incidentId,
                    referenceLabel: switcher.getAttribute('data-reference-label') ?? '',
                },
            }));

            return;
        }

        const toggle = event.target.closest('[data-c360-orders-toggle]');
        if (toggle instanceof HTMLElement) {
            const wrap = toggle.closest('[data-c360-orders-popover-wrap]');
            if (!(wrap instanceof HTMLElement)) {
                return;
            }

            event.preventDefault();
            const popover = wrap.querySelector('.c360-orders-popover');
            const canHover = window.matchMedia('(hover: hover) and (pointer: fine)').matches;
            const hoverOpen = canHover
                && wrap.matches(':hover')
                && !wrap.classList.contains('is-dismissed')
                && popover instanceof HTMLElement
                && getComputedStyle(popover).display !== 'none';

            if (wrap.classList.contains('is-pinned') || hoverOpen) {
                dismissCustomerOrdersPopover(wrap);

                return;
            }

            wrap.classList.remove('is-dismissed');
            wrap.classList.add('is-pinned');
            toggle.setAttribute('aria-expanded', 'true');
            positionCustomerOrdersPopover(wrap);

            return;
        }

        if (event.target.closest('[data-c360-snapshot-action]')) {
            dismissCustomerOrdersPopovers(contentHost);

            return;
        }

        if (!event.target.closest('[data-c360-orders-popover-wrap]')) {
            dismissCustomerOrdersPopovers(contentHost);
        }
    });

    contentHost.addEventListener('mouseover', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        const wrap = event.target.closest('[data-c360-orders-popover-wrap]');
        if (!(wrap instanceof HTMLElement)) {
            return;
        }

        if (event.relatedTarget instanceof Node && wrap.contains(event.relatedTarget)) {
            return;
        }

        positionCustomerOrdersPopover(wrap);
    });

    contentHost.addEventListener('mouseout', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        const wrap = event.target.closest('[data-c360-orders-popover-wrap]');
        if (!(wrap instanceof HTMLElement)) {
            return;
        }

        if (event.relatedTarget instanceof Node && wrap.contains(event.relatedTarget)) {
            return;
        }

        wrap.classList.remove('is-dismissed');
    });

    document.addEventListener('click', (event) => {
        if (!(event.target instanceof Element)) {
            return;
        }

        if (event.target.closest('[data-c360-orders-popover-wrap]')) {
            return;
        }

        dismissCustomerOrdersPopovers(contentHost);
    }, true);
};

export const initCustomer360Drawer = ({ pageRoot, showToast, initTooltips } = {}) => {
    const root = pageRoot ?? document.getElementById('dashboard-page');

    if (!root) {
        return null;
    }

    const drawer = document.querySelector('[data-customer-360-drawer]');

    if (!drawer) {
        return null;
    }

    initUpiQrSender();

    const backdrop = drawer.querySelector('[data-customer-360-backdrop]');
    const panel = drawer.querySelector('[data-customer-360-panel]');
    const closeButton = drawer.querySelector('[data-customer-360-close]');
    const contentHost = drawer.querySelector('[data-customer-360-content-host]');
    const loadingState = drawer.querySelector('[data-customer-360-loading]');
    const errorState = drawer.querySelector('[data-customer-360-error]');
    const subtitle = drawer.querySelector('[data-customer-360-subtitle]');
    const baseUrl = root.getAttribute('data-customer-360-url');

    if (!baseUrl || !contentHost) {
        return null;
    }

    initServiceCaseEmailWorkspace();
    initServiceCaseWhatsAppPanel();

    const deviceSyncPollMs = Number(drawer.dataset.deviceSyncPollMs ?? 15000);
    const timelinePollMs = Number(drawer.dataset.timelinePollMs ?? 45000);

    let activeIncidentId = null;
    let fetchController = null;
    let subFetchController = null;
    let contentGeneration = 0;
    let pendingOpenOptions = {};
    let activeConversationWorkspace = false;
    let activeCallId = null;
    let activeHistoricalInvoice = null;
    let previouslyFocusedElement = null;
    let devicePollTimer = null;
    let timelinePollTimer = null;
    let timelineRefreshListener = null;
    let cockpitApi = null;
    let conversationWorkspaceApi = null;
    const lazyTabState = {
        timeline: false,
        wallet: false,
    };

    const resetSubFetchController = () => {
        subFetchController?.abort();
        subFetchController = new AbortController();
    };

    const bumpContentGeneration = () => {
        contentGeneration += 1;

        return contentGeneration;
    };

    const isStaleCustomer360Content = (requestUrl, generation) => {
        if (generation !== contentGeneration) {
            return true;
        }

        if (activeIncidentId === null) {
            return true;
        }

        const incidentId = incidentIdFromCustomer360Url(requestUrl);

        if (incidentId === null) {
            return false;
        }

        return String(incidentId) !== String(activeIncidentId);
    };

    const stopTimelinePolling = () => {
        if (timelineRefreshListener) {
            document.removeEventListener('customer360:timeline-refreshed', timelineRefreshListener);
            timelineRefreshListener = null;
        }

        if (timelinePollTimer === null) {
            return;
        }

        clearInterval(timelinePollTimer);
        timelinePollTimer = null;
    };

    const stopDeviceSyncPolling = () => {
        if (devicePollTimer === null) {
            return;
        }

        clearInterval(devicePollTimer);
        devicePollTimer = null;
    };

    const updateC360SearchReference = (newReference) => {
        const cockpit = contentHost.querySelector('[data-customer-360-content]');

        if (!cockpit?.dataset.c360SearchIndex) {
            return;
        }

        try {
            const index = JSON.parse(cockpit.dataset.c360SearchIndex);
            index.reference = newReference;
            cockpit.dataset.c360SearchIndex = JSON.stringify(index);
        } catch {
            // Ignore malformed search index payloads.
        }
    };

    const bindRefNoCorrectionActions = () => {
        const block = contentHost.querySelector('[data-c360-ref-no-block]');

        if (!block) {
            return;
        }

        const editButton = block.querySelector('[data-c360-ref-no-edit]');
        const form = block.querySelector('[data-c360-ref-no-form]');
        const valueEl = block.querySelector('[data-c360-ref-no-value]');
        const input = block.querySelector('[data-c360-ref-no-input]');
        const noteInput = block.querySelector('[data-c360-ref-no-note]');
        const saveButton = block.querySelector('[data-c360-ref-no-save]');
        const cancelButton = block.querySelector('[data-c360-ref-no-cancel]');
        const badge = block.querySelector('[data-c360-ref-no-corrected-badge]');
        const correctUrl = block.dataset.c360RefNoCorrectUrl?.trim() ?? '';

        const collapseForm = () => {
            form?.classList.add('d-none');
            form?.setAttribute('hidden', 'hidden');
            editButton?.removeAttribute('hidden');
        };

        const expandForm = () => {
            if (!form || !input) {
                return;
            }

            input.value = valueEl?.textContent?.trim() ?? '';
            if (noteInput instanceof HTMLInputElement) {
                noteInput.value = '';
            }
            form.classList.remove('d-none');
            form.removeAttribute('hidden');
            editButton?.setAttribute('hidden', 'hidden');
            input.focus();
            input.select();
        };

        editButton?.addEventListener('click', () => {
            if (form?.hasAttribute('hidden')) {
                expandForm();
            } else {
                collapseForm();
            }
        });

        cancelButton?.addEventListener('click', () => {
            collapseForm();
        });

        saveButton?.addEventListener('click', async () => {
            if (correctUrl === '' || !(input instanceof HTMLInputElement) || saveButton.disabled) {
                return;
            }

            const previousValue = valueEl?.textContent?.trim() ?? '';
            const nextValue = input.value.trim();
            const note = noteInput instanceof HTMLInputElement ? noteInput.value.trim() : '';
            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

            saveButton.disabled = true;

            try {
                const response = await c360Fetch(correctUrl, {
                    method: 'PATCH',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                    body: JSON.stringify({
                        transaction_id: nextValue,
                        ...(note !== '' ? { note } : {}),
                    }),
                });

                const payload = await response.json().catch(() => ({}));

                if (!response.ok || payload.ok !== true) {
                    const message = payload.message
                        ?? payload.errors?.transaction_id?.[0]
                        ?? 'Unable to update reference number.';
                    showToast?.(message, 'danger');

                    return;
                }

                const applied = String(payload.transaction_id ?? nextValue);
                if (valueEl) {
                    valueEl.textContent = applied;
                }
                updateC360SearchReference(applied);
                collapseForm();

                if (badge instanceof HTMLElement) {
                    const actor = payload.correction?.actor ?? 'Staff';
                    const correctedAt = payload.correction?.corrected_at ?? '';
                    const tooltip = `Corrected by ${actor}: ${previousValue} → ${applied}${correctedAt !== '' ? ` (${correctedAt})` : ''}`;
                    badge.textContent = 'Corrected';
                    badge.title = tooltip;
                    badge.setAttribute('aria-label', tooltip);
                    badge.classList.remove('d-none');
                }

                showToast?.(payload.message ?? 'Reference number updated.', 'success');
            } catch (error) {
                logCustomer360Failure(correctUrl, null, 'ref-no-correct', error);
                showToast?.('Unable to update reference number. Please try again.', 'danger');
            } finally {
                saveButton.disabled = false;
            }
        });
    };

    const bindDeviceSectionInteractions = () => {
        bindCopyActions();
        bindRadiumBoxSyncActions();
        bindRefNoCorrectionActions();
        initTooltips?.(contentHost);
    };

    const replaceDeviceSection = (deviceHtml) => {
        const section = contentHost.querySelector('[data-customer-360-device-section]');

        if (!section || !deviceHtml) {
            return false;
        }

        section.outerHTML = deviceHtml;
        bindDeviceSectionInteractions();
        configureDeviceSyncPolling();

        return true;
    };

    const refreshDeviceSection = async (refreshUrl, generation = contentGeneration) => {
        if (!refreshUrl || isStaleCustomer360Content(refreshUrl, generation)) {
            return;
        }

        try {
            const response = await c360Fetch(refreshUrl, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: subFetchController?.signal,
            });

            if (isStaleCustomer360Content(refreshUrl, generation)) {
                return;
            }

            if (response === null || !response.ok) {
                logCustomer360Failure(refreshUrl, response.status, 'device-refresh');

                return;
            }

            const payload = await response.json();

            if (isStaleCustomer360Content(refreshUrl, generation)) {
                return;
            }

            if (payload.html) {
                replaceDeviceSection(payload.html);
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(refreshUrl, null, 'device-refresh', error);
        }
    };

    const configureDeviceSyncPolling = () => {
        stopDeviceSyncPolling();

        const section = contentHost.querySelector('[data-customer-360-device-section]');

        if (!section || section.dataset.shouldPollSync !== 'true') {
            return;
        }

        const refreshUrl = section.dataset.deviceRefreshUrl?.trim() ?? '';

        if (refreshUrl === '') {
            return;
        }

        const generation = contentGeneration;

        const pollDevice = () => {
            if (document.hidden) {
                return;
            }

            refreshDeviceSection(refreshUrl, generation);
        };

        devicePollTimer = setInterval(pollDevice, deviceSyncPollMs);
    };

    const refreshTimelineSection = async (refreshUrl, generation = contentGeneration) => {
        if (!refreshUrl || isStaleCustomer360Content(refreshUrl, generation)) {
            return;
        }

        try {
            const response = await c360Fetch(`${refreshUrl}?offset=0`, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: subFetchController?.signal,
            });

            if (isStaleCustomer360Content(refreshUrl, generation)) {
                return;
            }

            if (response === null || !response.ok) {
                logCustomer360Failure(refreshUrl, response.status, 'timeline-refresh');

                return;
            }

            const payload = await response.json();
            const section = contentHost.querySelector('[data-customer-360-timeline-section]');

            if (isStaleCustomer360Content(refreshUrl, generation)) {
                return;
            }

            if (section && payload.html) {
                section.outerHTML = payload.html;
                initUnifiedTimeline(contentHost);
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(refreshUrl, null, 'timeline-refresh', error);
        }
    };

    const configureTimelinePolling = () => {
        stopTimelinePolling();

        const section = contentHost.querySelector('[data-customer-360-timeline-section]');
        const refreshUrl = section?.dataset.timelineRefreshUrl?.trim() ?? '';

        if (refreshUrl === '') {
            return;
        }

        const generation = contentGeneration;

        const pollTimeline = () => {
            if (document.hidden) {
                return;
            }

            refreshTimelineSection(refreshUrl, generation);
        };

        // Email-thread poll already refreshes the timeline when new mail arrives —
        // reset the timer so we don't immediately duplicate that request.
        timelineRefreshListener = () => {
            if (timelinePollTimer === null || generation !== contentGeneration) {
                return;
            }

            clearInterval(timelinePollTimer);
            timelinePollTimer = setInterval(pollTimeline, timelinePollMs);
        };

        document.addEventListener('customer360:timeline-refreshed', timelineRefreshListener);
        timelinePollTimer = setInterval(pollTimeline, timelinePollMs);
    };

    const setLoading = (isLoading) => {
        loadingState.hidden = !isLoading;
    };

    const setError = (message = '') => {
        if (!errorState) {
            return;
        }

        if (message === '') {
            errorState.classList.add('d-none');
            errorState.textContent = '';

            return;
        }

        errorState.classList.remove('d-none');
        errorState.textContent = message;
    };

    const clearContent = () => {
        contentHost.innerHTML = '';
    };

    const bindCopyActions = (scope = contentHost) => {
        scope.querySelectorAll('[data-customer-360-copy]').forEach((button) => {
            if (button.dataset.copyBound === 'true') {
                return;
            }

            button.dataset.copyBound = 'true';
            button.addEventListener('click', async () => {
                const value = button.dataset.copyValue?.trim() ?? '';

                if (value === '') {
                    return;
                }

                await copyTextToClipboard(value);

                const label = button.dataset.copyLabel
                    ?? ({
                        mobile: 'Mobile number',
                        phone: 'Customer Phone',
                        email: 'Customer Email',
                        serial: 'Serial Number',
                        'order-id': 'Order ID',
                    })[button.dataset.customer360Copy]
                    ?? 'Value';

                showInlineCopySuccess(button);
                showToast?.(`${label} copied`);
            });
        });
    };

    const postWorkbenchAudit = async (root, payload) => {
        const auditUrl = root.dataset.aiWorkbenchAuditUrl;

        if (!auditUrl) {
            return;
        }

        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        try {
            await c360Fetch(auditUrl, {
                method: 'POST',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                    ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                },
                body: JSON.stringify(payload),
            });
        } catch {
            // Audit failures should not block operator actions.
        }
    };

    const bindWorkbenchActions = () => {
        const workbenchRoot = contentHost.querySelector('[data-ai-workbench-root]');

        if (!workbenchRoot) {
            return;
        }

        let viewedLogged = false;

        const logViewed = async () => {
            if (viewedLogged) {
                return;
            }

            viewedLogged = true;
            await postWorkbenchAudit(workbenchRoot, {
                action: 'viewed',
                artifact_key: 'workbench',
            });
        };

        workbenchRoot.querySelectorAll('[data-ai-workbench-reply-tab]').forEach((tab) => {
            tab.addEventListener('click', () => {
                const tabKey = tab.dataset.aiWorkbenchReplyTab;

                workbenchRoot.querySelectorAll('[data-ai-workbench-reply-tab]').forEach((button) => {
                    const isActive = button.dataset.aiWorkbenchReplyTab === tabKey;
                    button.classList.toggle('is-active', isActive);
                    button.setAttribute('aria-selected', isActive ? 'true' : 'false');
                });

                workbenchRoot.querySelectorAll('[data-ai-workbench-reply-pane]').forEach((pane) => {
                    pane.classList.toggle('d-none', pane.dataset.aiWorkbenchReplyPane !== tabKey);
                });
            });
        });

        workbenchRoot.querySelectorAll('[data-ai-workbench-copy]').forEach((button) => {
            button.addEventListener('click', async () => {
                const artifactKey = button.dataset.artifactKey ?? 'unknown';
                const editor = workbenchRoot.querySelector(`[data-ai-workbench-editor="${artifactKey}"]`);
                const value = editor instanceof HTMLTextAreaElement
                    ? editor.value.trim()
                    : button.dataset.copyValue?.trim() ?? '';

                if (value === '') {
                    return;
                }

                await copyTextToClipboard(value);
                showToast?.('IRA AI suggestion copied');

                await postWorkbenchAudit(workbenchRoot, {
                    action: 'copied',
                    artifact_key: artifactKey,
                    content_length: value.length,
                    content_hash: await hashContent(value),
                });
            });
        });

        workbenchRoot.querySelectorAll('[data-ai-workbench-insert]').forEach((button) => {
            button.addEventListener('click', async () => {
                const artifactKey = button.dataset.artifactKey ?? 'unknown';
                const target = button.dataset.insertTarget ?? 'editor';
                const workbenchEditor = workbenchRoot.querySelector(`[data-ai-workbench-editor="${artifactKey}"]`);
                const remarkEditor = document.querySelector('#modal_note_body');
                const editor = target === 'remark' && remarkEditor instanceof HTMLTextAreaElement
                    ? remarkEditor
                    : workbenchEditor;
                const value = workbenchEditor instanceof HTMLTextAreaElement
                    ? workbenchEditor.value.trim()
                    : button.dataset.insertValue?.trim() ?? '';

                if (value === '') {
                    return;
                }

                if (editor instanceof HTMLTextAreaElement) {
                    editor.readOnly = false;
                    editor.value = value;
                    editor.focus();
                }

                document.dispatchEvent(new CustomEvent('workbench:insert', {
                    detail: {
                        incidentId: workbenchRoot.dataset.aiWorkbenchIncidentId,
                        target,
                        content: value,
                        artifactKey,
                    },
                }));

                showToast?.('IRA AI suggestion inserted into editor');

                await postWorkbenchAudit(workbenchRoot, {
                    action: 'inserted',
                    artifact_key: artifactKey,
                    target,
                    content_length: value.length,
                    content_hash: await hashContent(value),
                });
            });
        });

        const showWorkbenchError = (message) => {
            let errorNode = workbenchRoot.querySelector('[data-ai-workbench-error]');

            if (!errorNode) {
                errorNode = document.createElement('div');
                errorNode.className = 'alert alert-danger py-2 px-3 mb-2';
                errorNode.setAttribute('data-ai-workbench-error', '');
                errorNode.setAttribute('role', 'alert');
                workbenchRoot.prepend(errorNode);
            }

            errorNode.textContent = message;
            errorNode.hidden = false;
        };

        const clearWorkbenchError = () => {
            const errorNode = workbenchRoot.querySelector('[data-ai-workbench-error]');

            if (!errorNode) {
                return;
            }

            errorNode.textContent = '';
            errorNode.hidden = true;
        };

        const refreshWorkbench = async (artifactKey = 'workbench') => {
            const refreshUrl = workbenchRoot.dataset.aiWorkbenchRefreshUrl;

            if (!refreshUrl) {
                return;
            }

            const scopedRefreshUrl = refreshUrl.includes('?')
                ? `${refreshUrl}&scope=workbench`
                : `${refreshUrl}?scope=workbench`;

            try {
                const response = await c360Fetch(scopedRefreshUrl, {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                });

                if (response === null || !response.ok) {
                    logCustomer360Failure(refreshUrl, response.status, 'workbench-refresh');
                    showWorkbenchError('Unable to refresh IRA AI suggestions. Please try again.');
                    showToast?.('IRA AI unavailable — unable to refresh suggestions');

                    return;
                }

                const payload = await response.json();
                const container = contentHost.querySelector('#customer-360-ai-workbench');

                if (container && payload.html) {
                    container.outerHTML = payload.html;
                    bindWorkbenchActions();
                }

                clearWorkbenchError();
                showToast?.('IRA AI refreshed');

                const refreshedWorkbenchRoot = contentHost.querySelector('[data-ai-workbench-root]');

                if (refreshedWorkbenchRoot) {
                    await postWorkbenchAudit(refreshedWorkbenchRoot, {
                        action: 'viewed',
                        artifact_key: artifactKey,
                    });
                }
            } catch (error) {
                logCustomer360Failure(refreshUrl, null, 'workbench-refresh', error);
                showWorkbenchError('Unable to refresh IRA AI suggestions. Please try again.');
                showToast?.('IRA AI unavailable — unable to refresh suggestions');
            }
        };

        workbenchRoot.querySelectorAll('[data-ai-workbench-refresh]').forEach((button) => {
            button.addEventListener('click', async () => {
                await refreshWorkbench(button.dataset.artifactKey ?? 'workbench');
            });
        });

        logViewed();
    };

    const ACTIVE_TAB_ATTR = 'data-customer-360-active-tab';

    const resetLazyTabState = () => {
        lazyTabState.timeline = false;
        lazyTabState.wallet = false;
    };

    const loadTimelineTab = async () => {
        if (lazyTabState.timeline) {
            return;
        }

        const placeholder = contentHost.querySelector('[data-customer-360-timeline-tab]');
        const loadUrl = placeholder?.dataset.timelineTabUrl?.trim() ?? '';

        if (!placeholder || loadUrl === '') {
            return;
        }

        lazyTabState.timeline = true;
        const generation = contentGeneration;

        try {
            const response = await c360Fetch(loadUrl, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: subFetchController?.signal,
            });

            if (isStaleCustomer360Content(loadUrl, generation)) {
                return;
            }

            if (response === null || !response.ok) {
                logCustomer360Failure(loadUrl, response.status, 'timeline-tab-load');
                placeholder.innerHTML = '<p class="text-muted small mb-0">Unable to load timeline.</p>';

                return;
            }

            const payload = await response.json();

            if (isStaleCustomer360Content(loadUrl, generation)) {
                return;
            }

            if (payload.html) {
                placeholder.outerHTML = payload.html;
                initUnifiedTimeline(contentHost);
                configureTimelinePolling();
                const total = contentHost.querySelector('[data-timeline-total]')?.getAttribute('data-timeline-total');
                const counted = total ?? String(contentHost.querySelectorAll('[data-timeline-event]').length);
                const count = contentHost.querySelector('[data-c360-stitch-event-count]');
                if (count) {
                    count.textContent = `${counted} events`;
                }
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(loadUrl, null, 'timeline-tab-load', error);
            placeholder.innerHTML = '<p class="text-muted small mb-0">Unable to load timeline.</p>';
        }
    };

    const bindWalletLedgerInteractions = (root) => {
        if (!root || root.dataset.walletLedgerBound === 'true') {
            return;
        }

        root.dataset.walletLedgerBound = 'true';
        bindCopyActions(root);

        const showWalletError = () => {
            const error = root.querySelector('[data-wallet-ledger-error]');
            if (!error) {
                return;
            }

            error.textContent = 'Radium Money is temporarily unavailable. The balance is not shown.';
            error.classList.remove('d-none');
        };

        const filterForm = root.querySelector('[data-wallet-ledger-filter-form]');

        filterForm?.addEventListener('submit', async (event) => {
            event.preventDefault();

            const form = event.currentTarget;
            const action = form.getAttribute('action') ?? '';
            const params = new URLSearchParams(new FormData(form));

            try {
                const response = await c360Fetch(`${action}?${params.toString()}`, {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    signal: subFetchController?.signal,
                });

                if (response === null || !response.ok) {
                    showWalletError();

                    return;
                }

                const payload = await response.json();
                if (payload.html) {
                    const parent = root.parentElement;
                    root.outerHTML = payload.html;
                    const nextRoot = parent?.querySelector('[data-wallet-ledger-root]');
                    if (nextRoot) {
                        bindWalletLedgerInteractions(nextRoot);
                    }
                }
            } catch (error) {
                if (error.name !== 'AbortError') {
                    logCustomer360Failure(action, null, 'wallet-ledger-filter', error);
                    showWalletError();
                }
            }
        });

        const bindLoadMore = (button) => {
            if (!button || button.dataset.walletLoadMoreBound === 'true') {
                return;
            }

            button.dataset.walletLoadMoreBound = 'true';
            button.addEventListener('click', async () => {
                const loadUrl = button.dataset.loadUrl ?? '';
                const cursor = button.dataset.nextCursor ?? '';
                const activeFilterForm = root.querySelector('[data-wallet-ledger-filter-form]');
                const params = new URLSearchParams(new FormData(activeFilterForm ?? undefined));
                params.set('cursor', cursor);

                try {
                    const response = await c360Fetch(`${loadUrl}?${params.toString()}`, {
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                        signal: subFetchController?.signal,
                    });

                    if (response === null || !response.ok) {
                        showWalletError();

                        return;
                    }

                    const payload = await response.json();
                    if (!payload.html) {
                        return;
                    }

                    const temp = document.createElement('div');
                    temp.innerHTML = payload.html;
                    const nextRoot = temp.querySelector('[data-wallet-ledger-root]');
                    const currentList = root.querySelector('[data-wallet-ledger-list]');
                    const nextList = nextRoot?.querySelector('[data-wallet-ledger-list]');
                    const nextLoadMore = nextRoot?.querySelector('[data-wallet-ledger-load-more]');

                    if (currentList && nextList) {
                        nextList.querySelectorAll('[data-wallet-ledger-entry]').forEach((entry) => {
                            currentList.appendChild(entry);
                        });
                        bindCopyActions(currentList);
                    }

                    button.remove();

                    if (nextLoadMore) {
                        root.appendChild(nextLoadMore);
                        bindLoadMore(nextLoadMore);
                    }
                } catch (error) {
                    if (error.name !== 'AbortError') {
                        logCustomer360Failure(loadUrl, null, 'wallet-ledger-load-more', error);
                        showWalletError();
                    }
                }
            });
        };

        bindLoadMore(root.querySelector('[data-wallet-ledger-load-more]'));
    };

    const loadWalletTab = async () => {
        if (lazyTabState.wallet) {
            return;
        }

        const placeholder = contentHost.querySelector('[data-customer-360-wallet-tab]');
        const loadUrl = placeholder?.dataset.walletTabUrl?.trim() ?? '';

        if (!placeholder || loadUrl === '') {
            return;
        }

        lazyTabState.wallet = true;
        const generation = contentGeneration;

        try {
            const response = await c360Fetch(loadUrl, {
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: subFetchController?.signal,
            });

            if (isStaleCustomer360Content(loadUrl, generation)) {
                return;
            }

            if (response === null || !response.ok) {
                logCustomer360Failure(loadUrl, response.status, 'wallet-tab-load');
                placeholder.innerHTML = '<p class="text-muted small mb-0">Unable to load wallet ledger.</p>';

                return;
            }

            const payload = await response.json();

            if (isStaleCustomer360Content(loadUrl, generation)) {
                return;
            }

            if (payload.html) {
                placeholder.outerHTML = payload.html;
                const walletRoot = contentHost.querySelector('[data-wallet-ledger-root]');
                if (walletRoot) {
                    bindWalletLedgerInteractions(walletRoot);
                }
                const balance = contentHost.querySelector('.c360-wallet-balance')?.textContent?.trim();
                const summary = contentHost.querySelector('[data-c360-stitch-wallet-summary]');
                if (summary && balance) {
                    const existingIcon = summary.querySelector('.c360-radium-money-icon');
                    const icon = existingIcon ? existingIcon.cloneNode(true) : null;
                    const amount = document.createElement('span');
                    amount.className = 'c360-stitch-wallet-amount';
                    amount.textContent = balance;
                    summary.replaceChildren(...(icon ? [icon, amount] : [amount]));
                    summary.setAttribute('title', 'Radium Money');
                    summary.setAttribute('aria-label', `Radium Money ${balance}`);
                }
            }
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(loadUrl, null, 'wallet-tab-load', error);
            placeholder.innerHTML = '<p class="text-muted small mb-0">Unable to load wallet ledger.</p>';
        }
    };

    const hydrateLazySectionsForTab = (tabKey) => {
        if (tabKey === 'timeline') {
            loadTimelineTab();
        }

        if (tabKey === 'wallet-ledger') {
            loadWalletTab();
        }
    };

    const getPersistedTab = () => contentHost.getAttribute(ACTIVE_TAB_ATTR);

    const setPersistedTab = (tabKey) => {
        contentHost.setAttribute(ACTIVE_TAB_ATTR, tabKey);
    };

    const clearPersistedTab = () => {
        contentHost.removeAttribute(ACTIVE_TAB_ATTR);
    };

    const getTabRoot = () => contentHost.querySelector('[data-customer-360-content]') ?? contentHost;

    const activateTab = (tabKey) => {
        const tabRoot = getTabRoot();
        const tabs = tabRoot.querySelectorAll('[data-customer-360-tab]');
        const panes = tabRoot.querySelectorAll('[data-customer-360-tab-pane]');

        if (tabs.length === 0 || panes.length === 0) {
            return;
        }

        tabs.forEach((tab) => {
            const tabKeyForNode = tab.getAttribute('data-customer-360-tab');
            const isActive = tabKeyForNode === tabKey;
            tab.classList.toggle('active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
        });

        panes.forEach((pane) => {
            const paneKey = pane.getAttribute('data-customer-360-tab-pane');
            const isActive = paneKey === tabKey;
            pane.classList.toggle('d-none', !isActive);
        });

        setPersistedTab(tabKey);

        const drawerBody = drawer.querySelector('[data-customer-360-body]');

        if (drawerBody) {
            drawerBody.scrollTop = 0;
        }

        closeMoreMenu();

        hydrateLazySectionsForTab(tabKey);
    };

    const syncTabState = () => {
        const tabs = getTabRoot().querySelectorAll('[data-customer-360-tab]');

        if (tabs.length === 0) {
            return;
        }

        const persistedTab = getPersistedTab();
        const serverActiveTab = Array.from(tabs).find((tab) => tab.classList.contains('active'))
            ?.getAttribute('data-customer-360-tab');
        const initialTab = persistedTab ?? serverActiveTab ?? 'overview';

        activateTab(initialTab);
    };

    const bindTabNavigation = () => {
        if (contentHost.dataset.customer360TabsBound === 'true') {
            return;
        }

        contentHost.dataset.customer360TabsBound = 'true';

        contentHost.addEventListener('click', (event) => {
            const tab = event.target.closest('[data-customer-360-tab]');

            if (!tab || !getTabRoot().contains(tab)) {
                return;
            }

            event.preventDefault();
            const tabKey = tab.getAttribute('data-customer-360-tab');

            if (!tabKey || tab.disabled || tab.getAttribute('aria-disabled') === 'true') {
                return;
            }

            activateTab(tabKey);
        });
    };

    const bindCockpitInteractions = () => {
        initMoreMenu(contentHost);
    };

    const bindExecutiveSummaryTranslation = () => {
        const summaryRoot = contentHost.querySelector('[data-ira-executive-summary]');

        if (!summaryRoot) {
            return;
        }

        const toggleButton = summaryRoot.querySelector('[data-ira-summary-lang-toggle]');
        const contentRoot = summaryRoot.querySelector('[data-ira-summary-content]');

        if (!toggleButton || !contentRoot) {
            return;
        }

        let hindiPayload = null;
        let showingHindi = false;
        let loadingTranslation = false;

        const parseEnglishPayload = () => {
            const raw = contentRoot.dataset.iraSummaryEn ?? '{}';

            try {
                return JSON.parse(raw);
            } catch {
                return null;
            }
        };

        const renderPayload = (payload) => {
            // Hindi toggle translates Executive Narrative only — never Brief / Next Action /
            // Communication / Contributors / opinion blocks.
            const executiveBlock = contentRoot.querySelector('[data-ira-summary-block="executive"]');

            if (!executiveBlock) {
                return;
            }

            const lines = (payload.executive_summary ?? []).filter((line) => {
                return !(typeof line === 'string' && line.startsWith('Customer journey:'));
            });

            if (executiveBlock.dataset.iraSummaryMode === 'narrative' || executiveBlock.tagName === 'P') {
                executiveBlock.textContent = lines.join(' ');
            } else {
                executiveBlock.innerHTML = '';
                lines.forEach((line) => {
                    const item = document.createElement('li');
                    item.textContent = line;
                    executiveBlock.appendChild(item);
                });
            }
        };

        const setLanguageState = (isHindi) => {
            showingHindi = isHindi;
            toggleButton.setAttribute('aria-pressed', isHindi ? 'true' : 'false');
            toggleButton.classList.toggle('is-active', isHindi);
        };

        toggleButton.addEventListener('click', async () => {
            if (showingHindi) {
                const englishPayload = parseEnglishPayload();

                if (englishPayload) {
                    renderPayload(englishPayload);
                }

                setLanguageState(false);

                return;
            }

            if (hindiPayload) {
                renderPayload(hindiPayload);
                setLanguageState(true);

                return;
            }

            const englishPayload = parseEnglishPayload();
            const translateUrl = summaryRoot.dataset.iraTranslateUrl;

            if (!englishPayload || !translateUrl || loadingTranslation) {
                return;
            }

            loadingTranslation = true;
            toggleButton.disabled = true;

            const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

            try {
                const response = await c360Fetch(translateUrl, {
                    method: 'POST',
                    headers: {
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                        ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                    },
                    body: JSON.stringify(englishPayload),
                });

                if (response === null || !response.ok) {
                    showToast?.('Unable to load Hindi translation. Please try again.');

                    return;
                }

                hindiPayload = await response.json();
                renderPayload(hindiPayload);
                setLanguageState(true);
            } catch {
                showToast?.('Unable to load Hindi translation. Please try again.');
            } finally {
                loadingTranslation = false;
                toggleButton.disabled = false;
            }
        });
    };

    const bindRadiumBoxSyncActions = () => {
        contentHost.querySelectorAll('[data-customer-360-radiumbox-sync]').forEach((button) => {
            button.addEventListener('click', async () => {
                const syncUrl = button.dataset.syncUrl?.trim() ?? '';

                if (syncUrl === '' || button.disabled) {
                    return;
                }

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                const previousHtml = contentHost.innerHTML;

                button.disabled = true;
                button.classList.add('is-syncing');

                try {
                    const response = await c360Fetch(syncUrl, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                    });

                    const payload = await response.json().catch(() => ({}));

                    if (!response.ok || !payload.success) {
                        const message = payload.message ?? 'Unable to synchronize serial number. Please try again.';
                        showToast?.(message, 'danger');

                        return;
                    }

                    if (payload.device_html) {
                        replaceDeviceSection(payload.device_html);
                        const timelineSection = contentHost.querySelector('[data-customer-360-timeline-section]');

                        if (timelineSection?.dataset.timelineRefreshUrl) {
                            await refreshTimelineSection(timelineSection.dataset.timelineRefreshUrl);
                        }
                    } else if (payload.html) {
                        contentHost.innerHTML = payload.html;
                        finalizeDrawerContent();
                    } else if (activeIncidentId !== null) {
                        await refreshDeviceSection(
                            contentHost.querySelector('[data-customer-360-device-section]')?.dataset.deviceRefreshUrl,
                        );
                    }

                    showToast?.(payload.message ?? '✓ Device information synchronized successfully.');
                } catch (error) {
                    logCustomer360Failure(syncUrl, null, 'radiumbox-sync', error);
                    contentHost.innerHTML = previousHtml;
                    finalizeDrawerContent();
                    showToast?.('Unable to synchronize serial number. Please try again.', 'danger');
                } finally {
                    const activeButton = contentHost.querySelector('[data-customer-360-radiumbox-sync]');

                    if (activeButton instanceof HTMLButtonElement) {
                        activeButton.disabled = false;
                        activeButton.classList.remove('is-syncing');
                    }
                }
            });
        });
    };

    const bindCommercialServiceRestorationActions = () => {
        const restoreForms = [];

        document.querySelectorAll('[data-commercial-restore-modal]').forEach((modal) => {
            modal.querySelectorAll('[data-commercial-restore-form]').forEach((form) => {
                restoreForms.push(form);
            });
        });

        restoreForms.forEach((form) => {
            if (!(form instanceof HTMLFormElement) || form.dataset.bound === '1') {
                return;
            }

            form.dataset.bound = '1';
            form.addEventListener('submit', async (event) => {
                event.preventDefault();

                const submitButton = form.querySelector('[data-commercial-restore-submit]');
                const errorHost = form.querySelector('[data-commercial-restore-error]');
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                const incidentId = form.dataset.incidentId?.trim() ?? '';

                if (errorHost instanceof HTMLElement) {
                    errorHost.hidden = true;
                    errorHost.textContent = '';
                }

                if (submitButton instanceof HTMLButtonElement) {
                    submitButton.disabled = true;
                }

                try {
                    const response = await c360Fetch(form.action, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                        body: new FormData(form),
                    });

                    const payload = await response.json().catch(() => ({}));

                    if (!response.ok || !payload.success) {
                        const message = payload.message
                            ?? payload.errors?.finance_verified?.[0]
                            ?? payload.errors?.wallet_reversed_externally?.[0]
                            ?? payload.errors?.wallet_reversal_reference?.[0]
                            ?? 'Unable to restore commercial service.';

                        if (errorHost instanceof HTMLElement) {
                            errorHost.hidden = false;
                            errorHost.textContent = message;
                        }

                        showToast?.(message, 'danger');

                        return;
                    }

                    const modalElement = form.closest('[data-commercial-restore-modal]');
                    if (modalElement instanceof HTMLElement) {
                        disposeCommercialRestoreModalElement(modalElement);
                        cleanupOrphanedBootstrapModalChrome();
                    }

                    showToast?.(payload.message ?? 'Commercial service restored.');
                    document.dispatchEvent(new CustomEvent('customer360:refresh', {
                        detail: { incidentId: payload.incident_id ?? incidentId },
                    }));
                } catch (error) {
                    logCustomer360Failure(form.action, null, 'commercial-restore', error);
                    showToast?.('Unable to restore commercial service.', 'danger');
                } finally {
                    if (submitButton instanceof HTMLButtonElement) {
                        submitButton.disabled = false;
                    }
                }
            });
        });

        contentHost.querySelectorAll('[data-commercial-revoke-button]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const revokeUrl = button.dataset.commercialRevokeUrl?.trim() ?? '';
                const incidentId = button.dataset.incidentId?.trim() ?? '';
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

                if (revokeUrl === '' || button.disabled) {
                    return;
                }

                if (!window.confirm('Revoke commercial service restoration and re-block Assign Reference?')) {
                    return;
                }

                button.disabled = true;

                try {
                    const response = await c360Fetch(revokeUrl, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                        body: JSON.stringify({}),
                    });

                    const payload = await response.json().catch(() => ({}));

                    if (!response.ok || !payload.success) {
                        showToast?.(payload.message ?? 'Unable to revoke restoration.', 'danger');

                        return;
                    }

                    showToast?.(payload.message ?? 'Commercial restoration revoked.');
                    document.dispatchEvent(new CustomEvent('customer360:refresh', {
                        detail: { incidentId: payload.incident_id ?? incidentId },
                    }));
                } catch (error) {
                    logCustomer360Failure(revokeUrl, null, 'commercial-revoke', error);
                    showToast?.('Unable to revoke restoration.', 'danger');
                } finally {
                    button.disabled = false;
                }
            });
        });
    };

    const postStatutoryInvoiceShare = async (shareUrl) => {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        const response = await c360Fetch(shareUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
            },
        });
        const payload = await response.json().catch(() => ({}));

        if (!response.ok || !payload.success) {
            showToast?.(payload.message ?? 'Unable to send the invoice.', 'danger');

            return false;
        }

        showToast?.(payload.message ?? 'Invoice sent.');

        return true;
    };

    const bindStatutoryInvoiceShareActions = () => {
        const confirmDialog = contentHost.querySelector('[data-c360-invoice-email-confirm]');
        const confirmSend = confirmDialog?.querySelector('[data-c360-invoice-email-confirm-send]');
        let pendingEmailShareUrl = null;
        let pendingEmailShareButton = null;
        let emailShareInFlight = false;
        const confirmWhatsappDialog = contentHost.querySelector('[data-c360-invoice-whatsapp-confirm]');
        const confirmWhatsappDetail = confirmWhatsappDialog?.querySelector('[data-c360-invoice-whatsapp-confirm-detail]');
        const confirmWhatsappSend = confirmWhatsappDialog?.querySelector('[data-c360-invoice-whatsapp-confirm-send]');
        let pendingWhatsappShareUrl = null;
        let pendingWhatsappShareButton = null;
        let whatsappShareInFlight = false;

        const releaseEmailShareControls = (originButton, confirmButton) => {
            emailShareInFlight = false;

            if (confirmButton instanceof HTMLButtonElement) {
                confirmButton.disabled = false;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = false;
            }
        };

        const beginConfirmedEmailShare = async (shareUrl, originButton) => {
            if (emailShareInFlight || shareUrl === '') {
                return;
            }

            emailShareInFlight = true;

            const confirmButton = confirmSend instanceof HTMLButtonElement ? confirmSend : null;

            if (confirmButton) {
                confirmButton.disabled = true;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = true;
            }

            if (confirmDialog instanceof HTMLDialogElement) {
                confirmDialog.close();
            }

            try {
                await postStatutoryInvoiceShare(shareUrl);
            } finally {
                releaseEmailShareControls(originButton, confirmButton);
            }
        };

        const releaseWhatsappShareControls = (originButton, confirmButton) => {
            whatsappShareInFlight = false;

            if (confirmButton instanceof HTMLButtonElement) {
                confirmButton.disabled = false;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = false;
            }
        };

        const beginConfirmedWhatsappShare = async (shareUrl, originButton) => {
            if (whatsappShareInFlight || emailShareInFlight || shareUrl === '') {
                return;
            }

            whatsappShareInFlight = true;

            const confirmButton = confirmWhatsappSend instanceof HTMLButtonElement ? confirmWhatsappSend : null;

            if (confirmButton) {
                confirmButton.disabled = true;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = true;
            }

            if (confirmWhatsappDialog instanceof HTMLDialogElement) {
                confirmWhatsappDialog.close();
            }

            try {
                await postStatutoryInvoiceShare(shareUrl);
            } finally {
                releaseWhatsappShareControls(originButton, confirmButton);
            }
        };

        confirmWhatsappDialog?.addEventListener('close', () => {
            if (whatsappShareInFlight) {
                return;
            }

            pendingWhatsappShareUrl = null;
            pendingWhatsappShareButton = null;
        });

        confirmWhatsappSend?.addEventListener('click', () => {
            if (whatsappShareInFlight || emailShareInFlight) {
                return;
            }

            const shareUrl = pendingWhatsappShareUrl?.trim() ?? '';
            const originButton = pendingWhatsappShareButton;

            if (shareUrl === '') {
                return;
            }

            pendingWhatsappShareUrl = null;
            pendingWhatsappShareButton = null;

            void beginConfirmedWhatsappShare(shareUrl, originButton);
        });

        confirmDialog?.addEventListener('close', () => {
            if (emailShareInFlight) {
                return;
            }

            pendingEmailShareUrl = null;
            pendingEmailShareButton = null;
        });

        confirmSend?.addEventListener('click', () => {
            if (emailShareInFlight) {
                return;
            }

            const shareUrl = pendingEmailShareUrl?.trim() ?? '';
            const originButton = pendingEmailShareButton;

            if (shareUrl === '') {
                return;
            }

            pendingEmailShareUrl = null;
            pendingEmailShareButton = null;

            void beginConfirmedEmailShare(shareUrl, originButton);
        });

        contentHost.querySelectorAll('[data-c360-invoice-share]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const shareUrl = button.dataset.c360InvoiceShare?.trim() ?? '';
                const channel = button.dataset.c360InvoiceChannel?.trim() ?? '';

                if (shareUrl === '' || button.disabled || emailShareInFlight || whatsappShareInFlight) {
                    return;
                }

                if (channel === 'email') {
                    pendingEmailShareUrl = shareUrl;
                    pendingEmailShareButton = button;

                    if (confirmDialog instanceof HTMLDialogElement) {
                        confirmDialog.showModal();
                    } else if (!window.confirm('Send this statutory invoice to the customer by email?')) {
                        pendingEmailShareUrl = null;
                        pendingEmailShareButton = null;

                        return;
                    } else {
                        pendingEmailShareUrl = null;
                        pendingEmailShareButton = null;
                        await beginConfirmedEmailShare(shareUrl, button);
                    }

                    return;
                }

                if (channel !== 'whatsapp') {
                    return;
                }

                pendingWhatsappShareUrl = shareUrl;
                pendingWhatsappShareButton = button;
                const maskedPhone = button.dataset.c360InvoicePhoneMasked?.trim() ?? '';

                if (confirmWhatsappDetail instanceof HTMLElement) {
                    confirmWhatsappDetail.textContent = maskedPhone !== '' && maskedPhone !== 'redacted'
                        ? `This will send the statutory invoice PDF on WhatsApp to ${maskedPhone}.`
                        : 'This will send the statutory invoice PDF to the customer WhatsApp number on file.';
                }

                if (confirmWhatsappDialog instanceof HTMLDialogElement) {
                    confirmWhatsappDialog.showModal();
                } else if (!window.confirm('Send this statutory invoice to the customer on WhatsApp?')) {
                    pendingWhatsappShareUrl = null;
                    pendingWhatsappShareButton = null;
                } else {
                    pendingWhatsappShareUrl = null;
                    pendingWhatsappShareButton = null;
                    await beginConfirmedWhatsappShare(shareUrl, button);
                }
            });
        });
    };

    const postHardwareTrackingShare = async (shareUrl, failureMessage = 'Unable to email the tracking update.') => {
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        const response = await c360Fetch(shareUrl, {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
            },
        });
        const payload = await response.json().catch(() => ({}));

        if (!response.ok || !payload.success) {
            showToast?.(payload.message ?? failureMessage, 'danger');

            return false;
        }

        showToast?.(payload.message ?? 'Tracking update sent.');

        return true;
    };

    const bindHardwareTrackingEmailShareActions = () => {
        const confirmDialog = contentHost.querySelector('[data-c360-hardware-tracking-email-confirm]');
        const confirmDetail = confirmDialog?.querySelector('[data-c360-hardware-tracking-email-confirm-detail]');
        const confirmSend = confirmDialog?.querySelector('[data-c360-hardware-tracking-email-confirm-send]');
        let pendingEmailShareUrl = null;
        let pendingEmailShareButton = null;
        let emailShareInFlight = false;

        const releaseEmailShareControls = (originButton, confirmButton) => {
            emailShareInFlight = false;

            if (confirmButton instanceof HTMLButtonElement) {
                confirmButton.disabled = false;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = false;
            }
        };

        const beginConfirmedEmailShare = async (shareUrl, originButton) => {
            if (emailShareInFlight || shareUrl === '') {
                return;
            }

            emailShareInFlight = true;

            const confirmButton = confirmSend instanceof HTMLButtonElement ? confirmSend : null;

            if (confirmButton) {
                confirmButton.disabled = true;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = true;
            }

            if (confirmDialog instanceof HTMLDialogElement) {
                confirmDialog.close();
            }

            try {
                await postHardwareTrackingShare(shareUrl);
            } finally {
                releaseEmailShareControls(originButton, confirmButton);
            }
        };

        confirmDialog?.addEventListener('close', () => {
            if (emailShareInFlight) {
                return;
            }

            pendingEmailShareUrl = null;
            pendingEmailShareButton = null;
        });

        confirmSend?.addEventListener('click', () => {
            if (emailShareInFlight) {
                return;
            }

            const shareUrl = pendingEmailShareUrl?.trim() ?? '';
            const originButton = pendingEmailShareButton;

            if (shareUrl === '') {
                return;
            }

            pendingEmailShareUrl = null;
            pendingEmailShareButton = null;

            void beginConfirmedEmailShare(shareUrl, originButton);
        });

        contentHost.querySelectorAll('[data-c360-hardware-tracking-share]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            if ((button.dataset.c360HardwareTrackingChannel?.trim() ?? '') !== 'email') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const shareUrl = button.dataset.c360HardwareTrackingShare?.trim() ?? '';
                const channel = button.dataset.c360HardwareTrackingChannel?.trim() ?? '';
                const maskedRecipient = button.dataset.c360HardwareTrackingEmailMasked?.trim() ?? '';

                if (shareUrl === '' || button.disabled || emailShareInFlight || channel !== 'email') {
                    return;
                }

                pendingEmailShareUrl = shareUrl;
                pendingEmailShareButton = button;

                if (confirmDetail instanceof HTMLElement) {
                    confirmDetail.textContent = maskedRecipient !== ''
                        ? `This will send the live package tracking update to ${maskedRecipient}.`
                        : 'This will send the live package tracking update to the customer email on file.';
                }

                if (confirmDialog instanceof HTMLDialogElement) {
                    confirmDialog.showModal();
                } else if (!window.confirm('Send this tracking update to the customer by email?')) {
                    pendingEmailShareUrl = null;
                    pendingEmailShareButton = null;

                    return;
                } else {
                    pendingEmailShareUrl = null;
                    pendingEmailShareButton = null;
                    await beginConfirmedEmailShare(shareUrl, button);
                }
            });
        });
    };

    const bindHardwareTrackingTemplateWhatsAppActions = () => {
        const confirmDialog = contentHost.querySelector('[data-c360-hardware-tracking-whatsapp-confirm]');
        const confirmDetail = confirmDialog?.querySelector('[data-c360-hardware-tracking-whatsapp-confirm-detail]');
        const confirmSend = confirmDialog?.querySelector('[data-c360-hardware-tracking-whatsapp-confirm-send]');
        let pendingShareUrl = null;
        let pendingShareButton = null;
        let shareInFlight = false;

        const releaseShareControls = (originButton, confirmButton) => {
            shareInFlight = false;

            if (confirmButton instanceof HTMLButtonElement) {
                confirmButton.disabled = false;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = false;
            }
        };

        const beginConfirmedShare = async (shareUrl, originButton) => {
            if (shareInFlight || shareUrl === '') {
                return;
            }

            shareInFlight = true;

            const confirmButton = confirmSend instanceof HTMLButtonElement ? confirmSend : null;

            if (confirmButton) {
                confirmButton.disabled = true;
            }

            if (originButton instanceof HTMLButtonElement) {
                originButton.disabled = true;
            }

            if (confirmDialog instanceof HTMLDialogElement) {
                confirmDialog.close();
            }

            try {
                await postHardwareTrackingShare(shareUrl, 'Unable to send the tracking update on WhatsApp.');
            } finally {
                releaseShareControls(originButton, confirmButton);
            }
        };

        confirmDialog?.addEventListener('close', () => {
            if (shareInFlight) {
                return;
            }

            pendingShareUrl = null;
            pendingShareButton = null;
        });

        confirmSend?.addEventListener('click', () => {
            if (shareInFlight) {
                return;
            }

            const shareUrl = pendingShareUrl?.trim() ?? '';
            const originButton = pendingShareButton;

            if (shareUrl === '') {
                return;
            }

            pendingShareUrl = null;
            pendingShareButton = null;

            void beginConfirmedShare(shareUrl, originButton);
        });

        contentHost.querySelectorAll('[data-c360-hardware-tracking-share]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            const channel = button.dataset.c360HardwareTrackingChannel?.trim() ?? '';

            if (channel !== 'whatsapp') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const shareUrl = button.dataset.c360HardwareTrackingShare?.trim() ?? '';
                const maskedPhone = button.dataset.c360HardwareTrackingPhoneMasked?.trim() ?? '';

                if (shareUrl === '' || button.disabled || shareInFlight) {
                    return;
                }

                pendingShareUrl = shareUrl;
                pendingShareButton = button;

                if (confirmDetail instanceof HTMLElement) {
                    confirmDetail.textContent = maskedPhone !== '' && maskedPhone !== 'redacted'
                        ? `This will send the live package tracking update on WhatsApp to ${maskedPhone}.`
                        : 'This will send the live package tracking update to the customer WhatsApp number on file.';
                }

                if (confirmDialog instanceof HTMLDialogElement) {
                    confirmDialog.showModal();
                } else if (!window.confirm('Send this tracking update to the customer on WhatsApp?')) {
                    pendingShareUrl = null;
                    pendingShareButton = null;
                } else {
                    pendingShareUrl = null;
                    pendingShareButton = null;
                    await beginConfirmedShare(shareUrl, button);
                }
            });
        });
    };

    const bindHardwareTrackingWhatsAppActions = () => {
        contentHost.querySelectorAll('[data-c360-hardware-tracking-whatsapp]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', () => {
                const whatsappUrl = button.dataset.c360HardwareTrackingWhatsapp?.trim() ?? '';

                if (whatsappUrl === '' || button.disabled) {
                    return;
                }

                window.open(whatsappUrl, '_blank', 'noopener,noreferrer');
            });
        });
    };

    const bindHardwareTrackingCopyActions = () => {
        contentHost.querySelectorAll('[data-c360-copy-text]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const text = button.dataset.c360CopyText?.trim() ?? '';
                if (text === '') {
                    return;
                }

                try {
                    await copyTextToClipboard(text);
                    showInlineCopySuccess(button);
                    showToast?.('Copied.');
                } catch {
                    showToast?.('Unable to copy.', 'danger');
                }
            });
        });

        contentHost.querySelectorAll('[data-c360-copy-tracking-update]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const summary = button.dataset.c360TrackingCopy?.trim() ?? '';
                const courier = button.dataset.c360TrackingCourier?.trim() ?? '';
                const awb = button.dataset.c360TrackingAwb?.trim() ?? '';
                const status = button.dataset.c360TrackingStatus?.trim() ?? '';
                const text = summary !== ''
                    ? summary
                    : [
                        courier !== '' ? `Courier: ${courier}` : null,
                        awb !== '' ? `AWB: ${awb}` : null,
                        status !== '' ? `Status: ${status}` : null,
                    ].filter(Boolean).join('\n');

                if (text === '') {
                    showToast?.('No tracking details to copy.', 'warning');

                    return;
                }

                try {
                    await copyTextToClipboard(text);
                    showInlineCopySuccess(button);
                    showToast?.('Tracking update copied.');
                } catch {
                    showToast?.('Unable to copy tracking update.', 'danger');
                }
            });
        });
    };

    const bindHardwareTrackingRefreshActions = () => {
        contentHost.querySelectorAll('[data-c360-hardware-tracking-refresh]').forEach((button) => {
            if (!(button instanceof HTMLButtonElement) || button.dataset.bound === '1') {
                return;
            }

            button.dataset.bound = '1';
            button.addEventListener('click', async () => {
                const refreshUrl = button.dataset.c360HardwareTrackingRefresh?.trim() ?? '';
                if (refreshUrl === '' || button.disabled) {
                    return;
                }

                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');
                button.disabled = true;

                try {
                    const response = await fetch(refreshUrl, {
                        method: 'POST',
                        headers: {
                            Accept: 'application/json',
                            'Content-Type': 'application/json',
                            ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
                        },
                        credentials: 'same-origin',
                    });
                    const payload = await response.json().catch(() => ({}));
                    const message = typeof payload.message === 'string' ? payload.message : 'Tracking refresh failed.';

                    if (response.ok) {
                        showToast?.(message, 'success');
                    } else if (response.status === 429) {
                        showToast?.(message, 'warning');
                    } else {
                        showToast?.(message, 'danger');
                    }
                } catch (error) {
                    showToast?.('Unable to queue tracking refresh.', 'danger');
                    logCustomer360Failure(refreshUrl, null, 'hardware-tracking-refresh', error);
                } finally {
                    button.disabled = false;
                }
            });
        });
    };

    const finalizeDrawerContent = () => {
        try {
            relocateServiceCaseEmailModalFromContent(contentHost);
            relocateServiceCaseWhatsAppPanel(contentHost);
            relocateCommercialRestoreModalFromContent(contentHost);
            bindCockpitInteractions();
            bindDeviceSectionInteractions();
            bindCommercialServiceRestorationActions();
            bindStatutoryInvoiceShareActions();
            bindHardwareTrackingEmailShareActions();
            bindHardwareTrackingTemplateWhatsAppActions();
            bindHardwareTrackingWhatsAppActions();
            bindHardwareTrackingCopyActions();
            bindHardwareTrackingRefreshActions();
            bindSendReviewPopover(contentHost, { toast: showToast });
            syncTabState();
            configureDeviceSyncPolling();
            hydrateLazySectionsForTab(getPersistedTab() ?? 'overview');
            loadTimelineTab();
            loadWalletTab();
            bindCockpitChrome();

            const anchor = pendingOpenOptions.anchor;
            const openMoreMenu = pendingOpenOptions.openMoreMenu;

            if (anchor) {
                const drawerBody = drawer.querySelector('[data-customer-360-body]');
                const target = contentHost.querySelector(`#${CSS.escape(anchor)}`);

                if (target && drawerBody) {
                    requestAnimationFrame(() => {
                        target.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    });
                }
            }

            pendingOpenOptions = {};
            if (openMoreMenu) {
                requestAnimationFrame(() => {
                    openMoreMenuForHost(contentHost);
                });
            }
        } catch (error) {
            logCustomer360Failure(null, null, 'drawer-init', error);
        }
    };

    const bindCockpitChrome = () => {
        cockpitApi?.destroy?.();
        conversationWorkspaceApi?.destroy?.();
        cockpitApi = initCustomer360Cockpit({
            drawer,
            contentHost,
            activateTab,
            showToast,
            isOpen: () => drawer.classList.contains('is-open'),
        });
        conversationWorkspaceApi = initConversationWorkspace(contentHost, { showToast });
    };

    const loadInitialContent = async (incidentId) => {
        fetchController?.abort();
        fetchController = new AbortController();
        resetSubFetchController();
        bumpContentGeneration();
        stopDeviceSyncPolling();
        stopTimelinePolling();

        setError('');
        closeMoreMenu();
        teardownCommercialRestoreModals();
        clearContent();
        setLoading(true);

        const url = drawerContentUrl(baseUrl, incidentId, {
            conversationWorkspace: activeConversationWorkspace,
            callId: activeCallId,
            historicalInvoice: activeHistoricalInvoice,
        });

        try {
            const response = await c360Fetch(url, {
                method: 'GET',
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: fetchController.signal,
            });

            if (response === null || !response.ok) {
                logCustomer360Failure(url, response?.status ?? null, 'initial-load');
                setError('Unable to load customer details. Please try again.');

                return;
            }

            const html = await response.text();
            contentHost.innerHTML = html;
            finalizeDrawerContent();
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(url, null, 'initial-load', error);
            setError('Unable to load customer details. Please try again.');
        } finally {
            setLoading(false);
        }
    };

    const refreshDrawerContent = async (incidentId) => {
        fetchController?.abort();
        fetchController = new AbortController();
        resetSubFetchController();
        bumpContentGeneration();
        stopDeviceSyncPolling();
        stopTimelinePolling();
        resetLazyTabState();

        const url = drawerContentUrl(baseUrl, incidentId, {
            conversationWorkspace: activeConversationWorkspace,
            callId: activeCallId,
            historicalInvoice: activeHistoricalInvoice,
        });
        const previousHtml = contentHost.innerHTML;

        try {
            teardownCommercialRestoreModals();

            const response = await c360Fetch(url, {
                method: 'GET',
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
                signal: fetchController.signal,
            });

            if (response === null || !response.ok) {
                logCustomer360Failure(url, response?.status ?? null, 'drawer-refresh');
                showToast?.('Unable to refresh customer details. Please try again.');

                return;
            }

            const html = await response.text();
            contentHost.innerHTML = html;
            finalizeDrawerContent();
        } catch (error) {
            if (error.name === 'AbortError') {
                return;
            }

            logCustomer360Failure(url, null, 'drawer-refresh', error);
            contentHost.innerHTML = previousHtml;
            showToast?.('Unable to refresh customer details. Please try again.');
        }
    };

    const close = () => {
        fetchController?.abort();
        fetchController = null;
        subFetchController?.abort();
        subFetchController = null;
        bumpContentGeneration();
        stopDeviceSyncPolling();
        stopTimelinePolling();

        if (!drawer.classList.contains('is-open') && activeIncidentId === null) {
            return;
        }

        activeIncidentId = null;
        activeConversationWorkspace = false;
        activeCallId = null;
        activeHistoricalInvoice = null;

        drawer.classList.remove('is-open');
        drawer.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('customer-360-drawer-open');

        const kpiHost = document.getElementById('dashboard-kpi-strip');
        if (kpiHost) {
            kpiHost.hidden = false;
            kpiHost.classList.remove('d-none');
        }

        getWorkspaceSession().release(SESSION_REASON);

        closeMoreMenu();

        teardownCommercialRestoreModals();

        cockpitApi?.destroy?.();
        cockpitApi = null;
        conversationWorkspaceApi?.destroy?.();
        conversationWorkspaceApi = null;

        clearContent();
        clearPersistedTab();
        resetLazyTabState();
        setError('');
        setLoading(false);

        if (subtitle) {
            subtitle.textContent = '';
        }

        if (previouslyFocusedElement instanceof HTMLElement) {
            previouslyFocusedElement.focus();
        }

        previouslyFocusedElement = null;
    };

    const open = async (incidentId, referenceLabel = '', options = {}) => {
        options = options ?? {};
        const nextHistoricalInvoice = typeof options.historicalInvoice === 'string' && options.historicalInvoice !== ''
            ? options.historicalInvoice
            : null;

        if (activeIncidentId === incidentId && drawer.classList.contains('is-open')) {
            if (nextHistoricalInvoice !== activeHistoricalInvoice) {
                activeHistoricalInvoice = nextHistoricalInvoice;
                await loadInitialContent(incidentId);
            }

            if (options.openMoreMenu) {
                openMoreMenuForHost(contentHost);
            }

            return;
        }

        const previousIncidentId = activeIncidentId;

        previouslyFocusedElement = document.activeElement instanceof HTMLElement
            ? document.activeElement
            : null;

        activeIncidentId = incidentId;
        rememberLastCustomer(incidentId, referenceLabel);
        pendingOpenOptions = {
            tab: options.tab ?? null,
            anchor: options.anchor ?? null,
            openMoreMenu: options.openMoreMenu ?? false,
        };
        activeConversationWorkspace = options.conversationWorkspace === true;
        activeCallId = typeof options.callId === 'string' && options.callId !== ''
            ? options.callId
            : null;
        activeHistoricalInvoice = nextHistoricalInvoice;

        if (String(previousIncidentId) !== String(incidentId)) {
            clearPersistedTab();
            resetLazyTabState();
        }

        if (pendingOpenOptions.tab) {
            setPersistedTab(pendingOpenOptions.tab);
        }
        drawer.classList.add('is-open');
        drawer.setAttribute('aria-hidden', 'false');
        document.body.classList.add('customer-360-drawer-open');

        if (subtitle) {
            subtitle.textContent = referenceLabel;
        }

        getWorkspaceSession().acquire(SESSION_REASON, {
            incidentId: Number(incidentId),
        });

        closeButton?.focus();
        await loadInitialContent(incidentId);
    };

    const handleCustomer360Pointer = (event) => {
        if (isInteractiveTarget(event.target)) {
            return;
        }

        const trigger = resolveCustomer360Trigger(event.target, root);

        if (!trigger?.incidentId) {
            return;
        }

        event.preventDefault();
        open(trigger.incidentId, trigger.referenceLabel);
    };

    const handleCustomer360Keydown = (event) => {
        if (event.key !== 'Enter' && event.key !== ' ') {
            return;
        }

        const entry = event.target.closest('[data-dashboard-activity-entry][data-incident-id]');

        if (!entry || !root.contains(entry) || event.target !== entry) {
            return;
        }

        event.preventDefault();
        open(
            entry.getAttribute('data-incident-id'),
            entry.getAttribute('data-customer-360-label') ?? '',
        );
    };

    bindTabNavigation();

    root.addEventListener('click', handleCustomer360Pointer);
    root.addEventListener('keydown', handleCustomer360Keydown);

    closeButton?.addEventListener('click', close);
    if (contentHost) {
        bindC360V2Cards(contentHost, { onClose: close });
        bindCustomerOrdersPopover(contentHost);
    }
    backdrop?.addEventListener('click', close);

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' || !drawer.classList.contains('is-open')) {
            return;
        }

        const palette = drawer.querySelector('[data-c360-command-palette]');
        const shortcutHelp = drawer.querySelector('[data-c360-shortcut-help]');

        if (palette && !palette.hidden) {
            return;
        }

        if (shortcutHelp && !shortcutHelp.hidden) {
            return;
        }

        if (contentHost && customerOrdersPopoverIsOpen(contentHost)) {
            event.preventDefault();
            dismissCustomerOrdersPopovers(contentHost);

            return;
        }

        if (contentHost && hasOpenSendReviewPopover(contentHost)) {
            event.preventDefault();
            closeSendReviewPopovers(contentHost);

            return;
        }

        if (isMoreMenuOpen()) {
            event.preventDefault();
            closeMoreMenu();

            return;
        }

        event.preventDefault();
        close();
    });

    panel?.addEventListener('click', (event) => {
        if (event.target.closest('[data-workspace-trigger], [data-upi-qr-open]')) {
            return;
        }

        if (contentHost) {
            const clickedDropdown = event.target instanceof Element
                ? event.target.closest('.c360-send-review, .c360-shipment-overflow, .dropdown')
                : null;

            contentHost.querySelectorAll('.c360-send-review, .c360-shipment-overflow, .dropdown').forEach((host) => {
                if (!(host instanceof HTMLElement) || host === clickedDropdown || host.contains(event.target)) {
                    return;
                }

                const trigger = host.querySelector('[data-bs-toggle="dropdown"], [data-c360-send-review]');
                const menu = host.querySelector('.dropdown-menu');
                const isOpen = host.classList.contains('show')
                    || trigger?.classList.contains('show')
                    || trigger?.getAttribute('aria-expanded') === 'true'
                    || menu?.classList.contains('show');

                if (!isOpen) {
                    return;
                }

                if (trigger instanceof HTMLElement) {
                    globalThis.bootstrap?.Dropdown?.getInstance(trigger)?.hide();
                    trigger.classList.remove('show');
                    trigger.setAttribute('aria-expanded', 'false');
                }

                host.classList.remove('show');
                menu?.classList.remove('show');
            });
        }

        event.stopPropagation();
    });

    customer360RefreshAbortController?.abort();
    customer360RefreshAbortController = new AbortController();

    document.addEventListener('customer360:refresh', (event) => {
        const incidentId = event.detail?.incidentId;

        if (!incidentId || !drawer.classList.contains('is-open')) {
            return;
        }

        if (String(activeIncidentId) === String(incidentId)) {
            refreshDrawerContent(incidentId);
        }
    }, { signal: customer360RefreshAbortController.signal });

    document.addEventListener('customer360:open', (event) => {
        const incidentId = event.detail?.incidentId;
        const referenceLabel = event.detail?.referenceLabel ?? '';

        if (!incidentId) {
            return;
        }

        open(incidentId, referenceLabel, {
            tab: event.detail?.tab ?? null,
            anchor: event.detail?.anchor ?? null,
            openMoreMenu: event.detail?.openMoreMenu ?? false,
            conversationWorkspace: event.detail?.conversationWorkspace === true,
            callId: typeof event.detail?.callId === 'string' ? event.detail.callId : null,
            historicalInvoice: typeof event.detail?.historicalInvoice === 'string'
                ? event.detail.historicalInvoice
                : null,
        });
    }, { signal: customer360RefreshAbortController.signal });

    document.addEventListener('visibilitychange', () => {
        if (!drawer.classList.contains('is-open')) {
            return;
        }

        if (document.hidden) {
            stopTimelinePolling();
            stopDeviceSyncPolling();

            return;
        }

        configureTimelinePolling();
        configureDeviceSyncPolling();
    }, { signal: customer360RefreshAbortController.signal });

    const autoOpenIncidentId = root.dataset.openCustomer360IncidentId?.trim() ?? '';
    const autoOpenMoreMenu = root.dataset.openCustomer360MoreMenu === '1';

    if (autoOpenIncidentId !== '') {
        window.setTimeout(() => {
            open(
                autoOpenIncidentId,
                root.dataset.openCustomer360Reference ?? '',
                { openMoreMenu: autoOpenMoreMenu },
            );
        }, 0);
    }

    return {
        open,
        close,
        isOpen: () => drawer.classList.contains('is-open'),
    };
};
