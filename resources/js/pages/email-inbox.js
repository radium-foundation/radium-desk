import { initCustomer360Drawer } from '../customer-360-drawer';
import { initEmailInboxLive } from '../email-inbox-live';
import { initTooltips } from '../tooltips';
import { showAppToast } from '../core/toast';

const htmlToPlainText = (html) => {
    const template = document.createElement('template');
    template.innerHTML = html;
    return (template.content.textContent ?? '').replace(/\s+\n/g, '\n').trim();
};

document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('email-inbox-page');
    if (!page) {
        return;
    }

    initCustomer360Drawer({
        pageRoot: page,
        showToast: showAppToast,
        initTooltips,
    });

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

    const customer360Button = document.getElementById('emailOpenCustomer360');
    customer360Button?.addEventListener('click', () => {
        openEmailCustomer360(customer360Button);
    });

    initEmailInboxLive(page);

    const refreshInboxPage = () => {
        window.location.reload();
    };

    document.getElementById('emailInboxManualRefresh')?.addEventListener('click', refreshInboxPage);
    document.getElementById('emailInboxLiveBannerRefresh')?.addEventListener('click', refreshInboxPage);

    const initEmailImageLightbox = () => {
        const lightbox = document.getElementById('emailInboxImageLightbox');
        const imgEl = document.getElementById('emailInboxLightboxImg');
        const filenameEl = document.getElementById('emailInboxLightboxFilename');
        const downloadEl = document.getElementById('emailInboxLightboxDownload');
        const messagesEl = document.getElementById('emailInboxMessages');

        if (!lightbox || !imgEl || !messagesEl) {
            return;
        }

        const close = () => {
            lightbox.hidden = true;
            imgEl.removeAttribute('src');
            if (filenameEl) {
                filenameEl.textContent = '';
            }
            document.body.classList.remove('wa-inbox-lightbox-open');
        };

        const open = (src, filename, downloadUrl) => {
            imgEl.src = src;
            imgEl.alt = filename || 'Email attachment preview';

            if (filenameEl) {
                filenameEl.textContent = filename || '';
            }

            if (downloadEl) {
                downloadEl.href = downloadUrl || src;
                downloadEl.download = filename || '';
            }

            lightbox.hidden = false;
            document.body.classList.add('wa-inbox-lightbox-open');
            lightbox.querySelector('[data-email-lightbox-close]')?.focus();
        };

        messagesEl.addEventListener('click', (event) => {
            const trigger = event.target.closest('[data-email-image-lightbox]');
            if (!trigger) {
                return;
            }

            event.preventDefault();
            const src = trigger.getAttribute('data-image-src');
            if (!src) {
                return;
            }

            open(
                src,
                trigger.getAttribute('data-filename') ?? '',
                trigger.getAttribute('data-download-url') ?? src,
            );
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
    };

    initEmailImageLightbox();

    const csrf = page.dataset.csrf;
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

    const composer = document.getElementById('emailInboxComposer');
    if (!composer) {
        return;
    }

    let mode = 'reply';
    const bodyEl = document.getElementById('emailInboxComposerBody');
    const sendBtn = document.getElementById('emailInboxSendBtn');
    const attachInput = document.getElementById('emailInboxAttachInput');
    const attachChips = document.getElementById('emailInboxAttachChips');
    const templatePreviewUrl = page.dataset.templatePreviewUrl ?? '';
    const files = [];

    composer.querySelectorAll('[data-composer-tab]').forEach((btn) => {
        btn.addEventListener('click', () => {
            mode = btn.getAttribute('data-composer-tab') === 'note' ? 'note' : 'reply';
            composer.querySelectorAll('[data-composer-tab]').forEach((b) => b.classList.remove('active'));
            btn.classList.add('active');
            sendBtn.textContent = mode === 'note' ? 'Save Note' : 'Send Reply';
        });
    });

    if (attachInput && attachChips) {
        attachInput.addEventListener('change', () => {
            attachChips.innerHTML = '';
            files.length = 0;
            Array.from(attachInput.files ?? []).forEach((file) => {
                files.push(file);
                const chip = document.createElement('span');
                chip.className = 'badge text-bg-light';
                chip.textContent = file.name;
                attachChips.appendChild(chip);
            });
        });
    }

    document.querySelectorAll('.email-inbox-template-pick').forEach((item) => {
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
                if (!response.ok) {
                    throw new Error('preview failed');
                }
                const payload = await response.json();
                const plain = htmlToPlainText(String(payload.body_html ?? ''));
                bodyEl.value = plain;
            } catch {
                window.alert('Could not load template. Link an order or service case and try again.');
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
            throw new Error('Request failed');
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
                const noteUrl = document.getElementById('emailInboxNoteUrl')?.value;
                if (!noteUrl) {
                    return;
                }
                await postJson(noteUrl, { body: text });
            } else {
                const replyUrl = page.dataset.replyUrl;
                if (!replyUrl) {
                    return;
                }
                const form = new FormData();
                form.append('subject', `Re: ${document.querySelector('.wa-inbox-chat-header .fw-bold')?.textContent ?? 'Message'}`);
                form.append('body_html', `<p>${text.replace(/</g, '&lt;')}</p>`);
                form.append('template_key', 'blank');
                files.forEach((file) => form.append('attachments[]', file));
                await postJson(replyUrl, form, true);
            }
            if (bodyEl) {
                bodyEl.value = '';
            }
            if (attachChips) {
                attachChips.innerHTML = '';
            }
            files.length = 0;
            if (attachInput) {
                attachInput.value = '';
            }
            showAppToast(mode === 'note' ? 'Note saved. Use ↻ Refresh to update.' : 'Sent. Use ↻ Refresh to update.');
        } catch {
            window.alert('Could not send. Check your connection and try again.');
        }
    });

    bodyEl?.addEventListener('keydown', (event) => {
        if ((event.metaKey || event.ctrlKey) && event.key === 'Enter') {
            event.preventDefault();
            sendBtn?.click();
        }
    });

    document.querySelectorAll('.email-inbox-owner-pick').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const ownerUrl = document.getElementById('emailInboxOwnerUrl')?.value;
            if (!ownerUrl) {
                return;
            }
            const owner = btn.getAttribute('data-owner');
            try {
                await postJson(ownerUrl, {
                    assigned_to_user_id: owner === '' ? null : Number(owner),
                });
                showAppToast('Owner updated. Use ↻ Refresh to update.');
            } catch {
                window.alert('Could not update owner.');
            }
        });
    });

    document.querySelectorAll('.email-inbox-bucket-btn').forEach((btn) => {
        btn.addEventListener('click', async () => {
            const bucketUrl = document.getElementById('emailInboxBucketUrl')?.value;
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
            } catch {
                window.alert('Could not update tab.');
            }
        });
    });
});