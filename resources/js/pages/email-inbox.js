import { initCustomer360Drawer } from '../customer-360-drawer';
import { initUniversalSearch } from '../universal-search';
import { createEmailInboxPanePrefetch, initEmailInboxHydrate } from '../email-inbox-hydrate';
import { initEmailInboxLive } from '../email-inbox-live';
import { initInboxThreadSwap } from '../inbox-thread-swap';
import { initInboxReplyTranslate } from '../inbox-reply-translate';
import { initTooltips } from '../tooltips';
import { showAppToast } from '../core/toast';

const htmlToPlainText = (html) => {
    const template = document.createElement('template');
    template.innerHTML = html;
    return (template.content.textContent ?? '').replace(/\s+\n/g, '\n').trim();
};

const emailAttachmentDrafts = new Map();

const formatAttachmentSize = (bytes) => {
    if (bytes >= 1024 * 1024) {
        return `${(bytes / (1024 * 1024)).toFixed(1)} MB`;
    }
    if (bytes >= 1024) {
        return `${(bytes / 1024).toFixed(1)} KB`;
    }

    return `${bytes} B`;
};

const appendLinkifiedPlainText = (parent, text) => {
    const source = String(text ?? '');
    const pattern = /<(https?:\/\/[^>\s]+)>|(https?:\/\/[^\s<]+)/gi;
    let last = 0;
    let match = pattern.exec(source);

    const pushText = (value) => {
        if (value === '') {
            return;
        }
        const parts = value.split('\n');
        parts.forEach((part, index) => {
            if (index > 0) {
                parent.appendChild(document.createElement('br'));
            }
            if (part !== '') {
                parent.appendChild(document.createTextNode(part));
            }
        });
    };

    while (match) {
        pushText(source.slice(last, match.index));
        const raw = match[1] || match[2] || '';
        const suffix = raw.match(/[.,;:!?]+$/)?.[0] ?? '';
        const url = suffix === '' ? raw : raw.slice(0, raw.length - suffix.length);
        if (/^https?:\/\/[^\s<>"']+$/i.test(url)) {
            const anchor = document.createElement('a');
            anchor.href = url;
            anchor.target = '_blank';
            anchor.rel = 'noopener noreferrer';
            anchor.textContent = url;
            parent.appendChild(anchor);
            if (suffix !== '') {
                parent.appendChild(document.createTextNode(suffix));
            }
        } else {
            pushText(match[0]);
        }
        last = match.index + match[0].length;
        match = pattern.exec(source);
    }

    pushText(source.slice(last));
};

const bindEmailMessageInteractions = (page) => {
    if (page.dataset.emailMessageInteractionsBound) {
        return;
    }

    page.addEventListener('click', async (event) => {
        const quotedToggle = event.target.closest('[data-email-quoted-toggle]');
        if (quotedToggle && page.contains(quotedToggle)) {
            event.preventDefault();
            const card = quotedToggle.closest('.email-inbox-stream-card');
            const quoted = card?.querySelector('[data-email-quoted]');
            if (!quoted) {
                return;
            }
            const revealing = quoted.hidden;
            quoted.hidden = !revealing;
            quotedToggle.textContent = revealing ? 'Hide quoted text' : '··· Show quoted text';

            return;
        }

        const zmBodyBtn = event.target.closest('[data-email-zeptomail-body]');
        if (zmBodyBtn && page.contains(zmBodyBtn)) {
            event.preventDefault();
            const host = zmBodyBtn.closest('.email-inbox-zeptomail-detail')?.querySelector('[data-email-zeptomail-body-host]');
            const url = zmBodyBtn.getAttribute('data-body-url');
            if (!host || !url || host.dataset.loaded === '1') {
                if (host && host.dataset.loaded === '1') {
                    host.hidden = !host.hidden;
                }

                return;
            }

            zmBodyBtn.disabled = true;
            void (async () => {
                try {
                    const response = await fetch(url, {
                        credentials: 'same-origin',
                        headers: {
                            Accept: 'application/json',
                            'X-Requested-With': 'XMLHttpRequest',
                        },
                    });
                    if (!response.ok) {
                        throw new Error('body load failed');
                    }
                    const payload = await response.json();
                    host.innerHTML = '';
                    if (payload.has_body && typeof payload.body_text === 'string') {
                        const body = document.createElement('div');
                        body.className = 'email-inbox-body email-inbox-body--text';
                        appendLinkifiedPlainText(body, payload.body_text);
                        host.appendChild(body);
                    } else {
                        const note = document.createElement('p');
                        note.className = 'text-muted mb-0';
                        note.textContent = "Full body text wasn't stored for this older delivery log.";
                        host.appendChild(note);
                    }
                    host.hidden = false;
                    host.dataset.loaded = '1';
                } catch {
                    showAppToast('Could not load full body for this email.');
                } finally {
                    zmBodyBtn.disabled = false;
                }
            })();

            return;
        }

        const htmlBtn = event.target.closest('[data-email-view-html]');
        if (!htmlBtn || !page.contains(htmlBtn)) {
            return;
        }

        event.preventDefault();
        const card = htmlBtn.closest('.email-inbox-stream-card');
        const sandbox = card?.querySelector('[data-email-html-sandbox]');
        const url = htmlBtn.getAttribute('data-html-url');
        if (!card || !sandbox || !url || sandbox.dataset.loaded === '1') {
            if (sandbox && sandbox.dataset.loaded === '1') {
                sandbox.hidden = !sandbox.hidden;
            }

            return;
        }

        htmlBtn.disabled = true;
        try {
            const response = await fetch(url, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (!response.ok) {
                throw new Error('load failed');
            }
            const payload = await response.json();
            const html = typeof payload.html === 'string' ? payload.html : '';
            sandbox.innerHTML = '';
            const frame = document.createElement('iframe');
            frame.setAttribute('sandbox', 'allow-popups allow-popups-to-escape-sandbox');
            frame.srcdoc = html;
            sandbox.appendChild(frame);
            sandbox.hidden = false;
            sandbox.dataset.loaded = '1';
            htmlBtn.title = 'Toggle full HTML email';
        } catch {
            showAppToast('Could not load full HTML for this message.');
        } finally {
            htmlBtn.disabled = false;
        }
    });

    page.dataset.emailMessageInteractionsBound = '1';
};

const initEmailSecondaryContactLinkDelegation = (page) => {
    if (page.dataset.emailSecondaryLinkBound === '1') {
        return;
    }

    page.dataset.emailSecondaryLinkBound = '1';
    const csrf = page.dataset.csrf ?? '';

    page.addEventListener('click', async (event) => {
        const linkBtn = event.target.closest('[data-email-secondary-link]');
        const unlinkBtn = event.target.closest('[data-email-secondary-unlink]');
        if ((!linkBtn && !unlinkBtn) || !page.contains(event.target)) {
            return;
        }

        event.preventDefault();

        const button = linkBtn ?? unlinkBtn;
        const senderEmail = button.getAttribute('data-sender-email') ?? '';

        try {
            if (linkBtn) {
                const orderCode = window.prompt('Enter Order ID (e.g. RDS10713)');
                if (!orderCode || orderCode.trim() === '') {
                    return;
                }

                const response = await fetch(linkBtn.getAttribute('data-link-url') ?? '', {
                    method: 'POST',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({
                        sender_email: senderEmail,
                        order_code: orderCode.trim(),
                    }),
                });

                if (response.status === 422) {
                    showAppToast('No order matches that Order ID.');

                    return;
                }

                if (!response.ok) {
                    throw new Error('link failed');
                }
            } else if (unlinkBtn) {
                const linkedOrderId = unlinkBtn.getAttribute('data-linked-order-id') ?? '';
                if (!window.confirm(`Unlink this secondary contact from ${linkedOrderId}?`)) {
                    return;
                }

                const response = await fetch(unlinkBtn.getAttribute('data-unlink-url') ?? '', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: {
                        'Content-Type': 'application/json',
                        Accept: 'application/json',
                        'X-CSRF-TOKEN': csrf,
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    body: JSON.stringify({ sender_email: senderEmail }),
                });

                if (!response.ok) {
                    throw new Error('unlink failed');
                }
            }

            const reload = page.__emailPaneReload;
            if (typeof reload === 'function') {
                await reload();
            } else {
                window.location.reload();
            }
        } catch {
            showAppToast('Could not update secondary link. Please try again.');
        }
    });
};

const bindEmailInboxRightPane = (page, { onMailboxMutated, onPaneReloaded } = {}) => {
    const pane = page.querySelector('section.wa-inbox-chat');
    if (!pane) {
        return;
    }

    const replyUrl = pane.dataset.emailReplyUrl ?? '';
    const templatePreviewUrl = pane.dataset.emailTemplatePreviewUrl ?? '';
    page.dataset.replyUrl = replyUrl;
    page.dataset.templatePreviewUrl = templatePreviewUrl;
    page.dataset.activeThread = pane.dataset.emailActiveThread ?? '';

    const openEmailCustomer360FromIncident = (incidentId, referenceLabel) => {
        document.dispatchEvent(new CustomEvent('customer360:open', {
            detail: {
                incidentId,
                referenceLabel,
            },
        }));
    };

    const openEmailCustomer360FromFetchUrl = async (fetchUrl, referenceLabel) => {
        try {
            const response = await fetch(fetchUrl, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });

            if (!response.ok) {
                throw new Error('fetch failed');
            }

            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const indexEl = doc.querySelector('[data-c360-search-index]');
            let incidentId = null;

            if (indexEl) {
                const index = JSON.parse(indexEl.getAttribute('data-c360-search-index') ?? '{}');
                incidentId = index.incidentId ?? null;
            }

            if (!incidentId) {
                throw new Error('incident missing');
            }

            openEmailCustomer360FromIncident(String(incidentId), referenceLabel);
        } catch {
            showAppToast('Unable to open Customer 360. Please try again.');
        }
    };

    const openEmailCustomer360 = (button) => {
        const referenceLabel = button.getAttribute('data-reference-label') ?? '';
        const incidentId = button.getAttribute('data-incident-id');

        if (incidentId) {
            openEmailCustomer360FromIncident(incidentId, referenceLabel);

            return;
        }

        const fetchUrl = button.getAttribute('data-customer-360-fetch-url');
        if (fetchUrl) {
            void openEmailCustomer360FromFetchUrl(fetchUrl, referenceLabel);
        }
    };

    const customer360Button = pane.querySelector('#emailOpenCustomer360');
    customer360Button?.addEventListener('click', () => {
        openEmailCustomer360(customer360Button);
    });

    const composer = pane.querySelector('#emailInboxComposer');
    if (!composer) {
        return;
    }

    const csrf = page.dataset.csrf;
    let mode = 'reply';
    const bodyEl = pane.querySelector('#emailInboxComposerBody');
    const sendBtn = pane.querySelector('#emailInboxSendBtn');
    const attachInput = pane.querySelector('#emailInboxAttachInput');
    const attachChips = pane.querySelector('#emailInboxAttachChips');
    const signaturePreview = pane.querySelector('#emailInboxSignaturePreview');
    const attachError = pane.querySelector('#emailInboxAttachError');
    const threadKey = pane.getAttribute('data-email-active-thread') ?? '';
    const maxFiles = Math.max(1, Number(composer.dataset.maxAttachments) || 3);
    const maxBytes = Math.max(1, Number(composer.dataset.maxAttachmentBytes) || (10 * 1024 * 1024));
    const limitMb = Math.max(1, Math.round(maxBytes / (1024 * 1024)));
    const countMessage = `You can attach at most ${maxFiles} files.`;
    const sizeMessage = `Attachments must be ${limitMb} MB or less combined.`;
    const files = threadKey !== '' && emailAttachmentDrafts.has(threadKey)
        ? emailAttachmentDrafts.get(threadKey)
        : [];
    if (threadKey !== '') {
        emailAttachmentDrafts.set(threadKey, files);
    }

    const syncSignaturePreviewVisibility = () => {
        if (signaturePreview) {
            signaturePreview.hidden = mode === 'note';
        }
    };

    composer.querySelectorAll('[data-composer-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            mode = btn.getAttribute('data-composer-tab') === 'note' ? 'note' : 'reply';
            composer.querySelectorAll('[data-composer-tab]').forEach((b) => {
                b.classList.remove('active', 'is-active');
            });
            btn.classList.add('active', 'is-active');
            if (sendBtn) {
                sendBtn.textContent = mode === 'note' ? 'Save Note' : 'Send Reply';
            }
            syncSignaturePreviewVisibility();
        });
    });

    syncSignaturePreviewVisibility();

    const reloadEmailPane = async () => {
        const shell = page.querySelector('.wa-inbox-shell');
        const currentPane = pane.closest('section.wa-inbox-chat') ?? pane;
        if (!shell || !currentPane) {
            return;
        }

        try {
            const response = await fetch(window.location.href, {
                credentials: 'same-origin',
                headers: {
                    Accept: 'text/html',
                    'X-Inbox-Partial': '1',
                    'X-Requested-With': 'XMLHttpRequest',
                },
            });
            if (!response.ok) {
                throw new Error('pane reload failed');
            }

            const html = await response.text();
            const doc = new DOMParser().parseFromString(html, 'text/html');
            const nextPane = doc.querySelector('section.wa-inbox-chat');
            if (!nextPane) {
                throw new Error('pane missing');
            }

            currentPane.replaceWith(nextPane);
            onPaneReloaded?.(nextPane);
        } catch {
            window.location.reload();
        }
    };

    page.__emailPaneReload = reloadEmailPane;

    const archiveBtn = pane.querySelector('#emailInboxArchiveBtn');
    archiveBtn?.addEventListener('click', async () => {
        const archiveUrl = pane.querySelector('#emailInboxArchiveUrl')?.value;
        if (!archiveUrl) {
            return;
        }

        try {
            const response = await fetch(archiveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': csrf,
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({}),
            });
            if (!response.ok) {
                throw new Error('archive failed');
            }
            const payload = await response.json();
            if (payload.redirect) {
                window.location.assign(payload.redirect);
                return;
            }
            showAppToast('Archived from Needs Reply.');
            onMailboxMutated?.();
        } catch {
            window.alert('Could not archive this thread.');
        }
    });

    const unarchiveBtn = pane.querySelector('#emailInboxUnarchiveBtn');
    unarchiveBtn?.addEventListener('click', async () => {
        const unarchiveUrl = pane.querySelector('#emailInboxUnarchiveUrl')?.value;
        if (!unarchiveUrl) {
            return;
        }

        try {
            const response = await fetch(unarchiveUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'X-CSRF-TOKEN': csrf,
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                },
                body: JSON.stringify({}),
            });
            if (!response.ok) {
                throw new Error('unarchive failed');
            }

            await response.json();
            showAppToast('Restored to Needs Reply.');
            onMailboxMutated?.();
            await reloadEmailPane();
        } catch {
            window.alert('Could not restore this thread to Needs Reply.');
        }
    });

    const showAttachmentError = (message) => {
        if (!attachError) {
            return;
        }
        attachError.textContent = message;
        attachError.hidden = message === '';
    };

    const renderAttachmentChips = () => {
        if (!attachChips) {
            return;
        }
        attachChips.innerHTML = '';
        files.forEach((file, index) => {
            const chip = document.createElement('span');
            chip.className = 'email-inbox-composer-chip';
            const label = document.createElement('span');
            label.className = 'email-inbox-composer-chip-name';
            label.textContent = `${file.name} (${formatAttachmentSize(file.size)})`;
            const remove = document.createElement('button');
            remove.type = 'button';
            remove.className = 'email-inbox-composer-chip-remove';
            remove.setAttribute('aria-label', `Remove ${file.name}`);
            remove.textContent = '×';
            remove.addEventListener('click', () => {
                files.splice(index, 1);
                showAttachmentError('');
                renderAttachmentChips();
            });
            chip.append(label, remove);
            attachChips.appendChild(chip);
        });
    };

    if (attachInput && attachChips) {
        renderAttachmentChips();
        attachInput.addEventListener('change', () => {
            const incoming = Array.from(attachInput.files ?? []);
            attachInput.value = '';
            let error = '';
            incoming.forEach((file) => {
                if (error !== '') {
                    return;
                }
                if (files.length >= maxFiles) {
                    error = countMessage;
                    return;
                }
                const nextTotal = files.reduce((sum, item) => sum + item.size, 0) + file.size;
                if (nextTotal > maxBytes) {
                    error = sizeMessage;
                    return;
                }
                files.push(file);
            });
            showAttachmentError(error);
            renderAttachmentChips();
        });
    }

    pane.querySelectorAll('.email-inbox-template-pick').forEach((item) => {
        item.addEventListener('click', async () => {
            if (!bodyEl) {
                return;
            }
            const key = item.getAttribute('data-template');
            if (key === 'blank' || key === '') {
                return;
            }
            if (!templatePreviewUrl) {
                return;
            }
            try {
                const response = await fetch(templatePreviewUrl, {
                    method: 'POST',
                    headers: {
                        'X-CSRF-TOKEN': csrf,
                        Accept: 'application/json',
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify({ template_key: key }),
                    credentials: 'same-origin',
                });
                const payload = await response.json().catch(() => ({}));
                if (!response.ok) {
                    const message = typeof payload.message === 'string' && payload.message !== ''
                        ? payload.message
                        : 'Could not load this template.';
                    throw new Error(message);
                }
                const plain = htmlToPlainText(String(payload.body_html ?? ''));
                bodyEl.value = plain;
            } catch (error) {
                const message = error instanceof Error && error.message
                    ? error.message
                    : 'Could not load template.';
                window.alert(message);
            }
        });
    });

    const postJson = async (url, payload, isFormData = false) => {
        const headers = {
            'X-CSRF-TOKEN': csrf,
            Accept: 'application/json',
        };
        if (!isFormData) {
            headers['Content-Type'] = 'application/json';
        }
        const response = await fetch(url, {
            method: 'POST',
            headers,
            body: isFormData ? payload : JSON.stringify(payload),
            credentials: 'same-origin',
        });
        if (!response.ok) {
            let message = 'Request failed';
            try {
                const payload = await response.json();
                const attachmentError = payload?.errors?.attachments?.[0]
                    ?? payload?.errors?.attachment?.[0];
                if (typeof attachmentError === 'string' && attachmentError !== '') {
                    message = attachmentError;
                } else if (typeof payload?.message === 'string' && payload.message !== '' && payload.message !== 'The given data was invalid.') {
                    message = payload.message;
                }
            } catch {
                message = 'Request failed';
            }
            throw new Error(message);
        }
        return response.json();
    };

    sendBtn?.addEventListener('click', async () => {
        const text = bodyEl?.value?.trim() ?? '';
        if (text === '') {
            return;
        }
        try {
            if (mode === 'note') {
                const noteUrl = pane.querySelector('#emailInboxNoteUrl')?.value;
                if (!noteUrl) {
                    return;
                }
                await postJson(noteUrl, { body: text });
            } else {
                if (!replyUrl) {
                    return;
                }
                const combinedBytes = files.reduce((sum, file) => sum + file.size, 0);
                if (files.length > maxFiles) {
                    showAttachmentError(countMessage);
                    window.alert(countMessage);
                    return;
                }
                if (combinedBytes > maxBytes) {
                    showAttachmentError(sizeMessage);
                    window.alert(sizeMessage);
                    return;
                }
                const form = new FormData();
                form.append('subject', `Re: ${pane.querySelector('.wa-inbox-chat-header .fw-bold')?.textContent ?? 'Message'}`);
                form.append('body_html', `<p>${text.replace(/</g, '&lt;')}</p>`);
                form.append('template_key', 'blank');
                files.forEach((file) => form.append('attachments[]', file));
                await postJson(replyUrl, form, true);
            }
            if (bodyEl) {
                bodyEl.value = '';
            }
            files.length = 0;
            if (threadKey !== '') {
                emailAttachmentDrafts.delete(threadKey);
            }
            showAttachmentError('');
            renderAttachmentChips();
            if (attachInput) {
                attachInput.value = '';
            }
            showAppToast(mode === 'note' ? 'Note saved. Use ↻ Refresh to update.' : 'Sent. Use ↻ Refresh to update.');
            onMailboxMutated?.();
        } catch (error) {
            const message = error instanceof Error && error.message && error.message !== 'Request failed'
                ? error.message
                : 'Could not send. Check your connection and try again.';
            if (attachError && /attach/i.test(message)) {
                showAttachmentError(message);
            }
            window.alert(message);
        }
    });

    bodyEl?.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
            event.preventDefault();
            sendBtn?.click();
        }
    });

    pane.querySelectorAll('.email-inbox-owner-pick').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const ownerUrl = pane.querySelector('#emailInboxOwnerUrl')?.value;
            if (!ownerUrl) {
                return;
            }
            const owner = btn.getAttribute('data-owner');
            try {
                await postJson(ownerUrl, {
                    assigned_to_user_id: owner === '' ? null : Number(owner),
                });
                showAppToast('Owner updated. Use ↻ Refresh to update.');
                onMailboxMutated?.();
            } catch {
                window.alert('Could not update owner.');
            }
        });
    });

    pane.querySelectorAll('.email-inbox-bucket-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const bucketUrl = pane.querySelector('#emailInboxBucketUrl')?.value;
            if (!bucketUrl) {
                return;
            }
            const bucket = btn.getAttribute('data-bucket');
            const persist = window.confirm('Always route this sender automatically? OK = save sender rule, Cancel = this thread only.');
            try {
                await postJson(bucketUrl, {
                    bucket,
                    persist_sender_rule: persist,
                    rule_match_type: persist ? 'email' : null,
                });
                showAppToast('Tab updated. Use ↻ Refresh to update.');
                onMailboxMutated?.();
            } catch {
                window.alert('Could not update tab.');
            }
        });
    });

    initInboxReplyTranslate(page);
};

document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('email-inbox-page');
    if (!page) {
        return;
    }

    const customer360Drawer = initCustomer360Drawer({
        pageRoot: page,
        showToast: showAppToast,
        initTooltips,
    });

    initUniversalSearch({
        showToast: showAppToast,
        dashboardIntegration: null,
        inboxIntegration: {
            openDrawer: (incidentId, referenceLabel, options) => (
                options?.historicalInvoice
                    ? customer360Drawer?.open(incidentId, referenceLabel, options)
                    : customer360Drawer?.open(incidentId, referenceLabel)
            ),
        },
    });

    initEmailSecondaryContactLinkDelegation(page);

    const panePrefetch = createEmailInboxPanePrefetch();

    const rebindPane = () => {
        bindEmailInboxRightPane(page, {
            onMailboxMutated: () => panePrefetch.clear(),
            onPaneReloaded: () => rebindPane(),
        });
        bindEmailMessageInteractions(page);
    };

    const hydrateApi = initEmailInboxHydrate(page, {
        onPaneHydrated: () => {
            rebindPane();
        },
    });

    initEmailInboxLive(page, { onAfterSync: () => panePrefetch.clear() });

    const refreshInboxPage = () => {
        window.location.reload();
    };

    document.getElementById('emailInboxManualRefresh')?.addEventListener('click', refreshInboxPage);

    const searchToggle = document.getElementById('emailInboxSearchToggle');
    const searchPanel = document.getElementById('emailInboxSearchPanel');
    if (searchToggle && searchPanel) {
        searchToggle.addEventListener('click', () => {
            const collapsed = searchPanel.classList.toggle('is-collapsed');
            searchToggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
            if (!collapsed) {
                searchPanel.querySelector('input[type="search"]')?.focus();
            }
        });
    }

    const emailSearchInput = document.getElementById('emailInboxSearchInput');
    const emailSearchClear = document.getElementById('emailInboxSearchClear');
    if (searchPanel && emailSearchInput && emailSearchClear) {
        const syncEmailSearchClear = () => {
            emailSearchClear.classList.toggle('d-none', emailSearchInput.value.trim() === '');
        };
        syncEmailSearchClear();
        emailSearchInput.addEventListener('input', syncEmailSearchClear);
        const navigateWithoutQuery = () => {
            const url = new URL(searchPanel.action, window.location.origin);
            const formData = new FormData(searchPanel);
            formData.delete('q');
            formData.forEach((value, key) => {
                if (value !== '') {
                    url.searchParams.set(key, String(value));
                }
            });
            url.searchParams.set('needs_reply', '1');
            url.searchParams.delete('q');
            window.location.assign(url.toString());
        };
        emailSearchClear.addEventListener('click', navigateWithoutQuery);
        emailSearchInput.addEventListener('keydown', (event) => {
            if (event.key !== 'Escape') {
                return;
            }
            event.preventDefault();
            emailSearchInput.value = '';
            syncEmailSearchClear();
            navigateWithoutQuery();
        });
    }

    if (!page.dataset.emailImageLightboxBound) {
        const lightbox = document.getElementById('emailInboxImageLightbox');
        const imgEl = document.getElementById('emailInboxLightboxImg');
        const filenameEl = document.getElementById('emailInboxLightboxFilename');
        const downloadEl = document.getElementById('emailInboxLightboxDownload');

        if (lightbox && imgEl) {
            const close = () => {
                lightbox.hidden = true;
                imgEl.removeAttribute('src');
                if (filenameEl) {
                    filenameEl.textContent = '';
                }
                document.body.classList.remove('wa-inbox-lightbox-open');
            };

            page.addEventListener('click', (event) => {
                const trigger = event.target.closest('[data-email-image-lightbox]');
                if (!trigger || !page.contains(trigger)) {
                    return;
                }

                event.preventDefault();
                const src = trigger.getAttribute('data-image-src');
                if (!src) {
                    return;
                }

                const filename = trigger.getAttribute('data-filename') ?? '';
                imgEl.src = src;
                imgEl.alt = filename || 'Email attachment preview';

                if (filenameEl) {
                    filenameEl.textContent = filename;
                }

                if (downloadEl) {
                    downloadEl.href = trigger.getAttribute('data-download-url') ?? src;
                    downloadEl.download = filename;
                }

                lightbox.hidden = false;
                document.body.classList.add('wa-inbox-lightbox-open');
                lightbox.querySelector('[data-email-lightbox-close]')?.focus();
            });

            lightbox.addEventListener('click', (event) => {
                if (event.target.closest('[data-email-lightbox-close]')) {
                    close();
                }
            });

            document.addEventListener('keydown', (event) => {
                if (event.key !== 'Escape' || lightbox.hidden) {
                    return;
                }

                close();
            });

            page.dataset.emailImageLightboxBound = '1';
        }
    }

    bindEmailMessageInteractions(page);
    rebindPane();

    let prefetchTimer = null;
    const schedulePrefetch = (href) => {
        if (prefetchTimer !== null) {
            window.clearTimeout(prefetchTimer);
        }
        prefetchTimer = window.setTimeout(() => {
            prefetchTimer = null;
            void panePrefetch.prefetch(href);
        }, 80);
    };

    page.addEventListener('mouseover', (event) => {
        const link = event.target.closest('a.wa-inbox-thread');
        if (!link || !page.contains(link) || !(link instanceof HTMLAnchorElement)) {
            return;
        }
        schedulePrefetch(link.href);
    });

    page.addEventListener('focusin', (event) => {
        const link = event.target.closest('a.wa-inbox-thread');
        if (!link || !page.contains(link) || !(link instanceof HTMLAnchorElement)) {
            return;
        }
        schedulePrefetch(link.href);
    });

    initInboxThreadSwap({
        pageRoot: page,
        onThreadNavigate: () => hydrateApi.showPaneSkeleton(),
        getCachedPaneHtml: (url) => panePrefetch.get(url),
        storePaneHtml: (url, html) => panePrefetch.set(url, html),
        onPaneSwapped: (pane) => {
            page.dataset.activeThread = pane.dataset.emailActiveThread ?? '';
            rebindPane();
        },
    });
});