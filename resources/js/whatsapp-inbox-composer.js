import { showAppToast } from './core/toast';
import { initUpiQrSender, normalizePhoneDigits, openUpiQrSenderModal } from './upi-qr-sender';
import { rehydrateInboxInboundTranslations } from './inbox-reply-translate';

let composerControlsAbort = null;

const escapeHtml = (value) => String(value ?? '').replace(/[&<>"']/g, (ch) => ({
    '&': '&amp;',
    '<': '&lt;',
    '>': '&gt;',
    '"': '&quot;',
    "'": '&#39;',
}[ch]));

const readComposerBoot = (pageRoot) => {
    const bootEl = pageRoot.querySelector('#waComposerBoot');
    const fallback = {
        quickReplies: [],
        templates: [],
        templateContext: {},
        templateUrl: '',
        mediaUrl: '',
        withinWindow: false,
    };

    if (!bootEl) {
        return fallback;
    }

    try {
        const parsed = JSON.parse(bootEl.textContent || '{}');

        return { ...fallback, ...(parsed && typeof parsed === 'object' ? parsed : {}) };
    } catch {
        return fallback;
    }
};

const readJsonErrorMessage = async (response, fallback) => {
    try {
        const data = await response.json();
        if (data && typeof data.message === 'string' && data.message !== '') {
            return data.message;
        }
        if (data && data.errors && typeof data.errors === 'object') {
            const firstKey = Object.keys(data.errors)[0];
            const first = firstKey ? data.errors[firstKey] : null;
            if (Array.isArray(first) && first[0]) {
                return String(first[0]);
            }
        }
    } catch {
        // ignore non-JSON error bodies
    }

    return fallback;
};

const refreshMessagesFromServer = async (pageRoot, signal) => {
    const response = await fetch(window.location.href, {
        credentials: 'same-origin',
        headers: {
            Accept: 'text/html',
            'X-Inbox-Partial': '1',
            'X-Requested-With': 'XMLHttpRequest',
        },
        signal,
    });

    if (!response.ok) {
        throw new Error('messages refresh failed');
    }

    const html = await response.text();
    const doc = new DOMParser().parseFromString(html, 'text/html');
    const nextMessages = doc.querySelector('#waInboxMessages');
    const currentMessages = pageRoot.querySelector('#waInboxMessages');
    if (!nextMessages || !currentMessages) {
        return;
    }

    currentMessages.replaceWith(nextMessages);
    nextMessages.scrollTop = nextMessages.scrollHeight;
    rehydrateInboxInboundTranslations(pageRoot);
};

/**
 * Bind WhatsApp composer controls for the current thread pane.
 * Safe to call on first load, after every AJAX thread swap, and after pane reload.
 * `data-wa-composer-bound` skips a second bind of the same form; a new pane aborts the previous listeners.
 *
 * @param {HTMLElement} pageRoot
 * @param {{ onNoteSaved?: () => Promise<void>|void }} [hooks]
 */
export const initWaComposerControls = (pageRoot, hooks = {}) => {
    const composer = pageRoot.querySelector('#waInboxComposer');
    if (composer instanceof HTMLElement && composer.dataset.waComposerBound === '1') {
        return;
    }

    composerControlsAbort?.abort();
    composerControlsAbort = null;

    if (!(composer instanceof HTMLFormElement)) {
        return;
    }

    composerControlsAbort = new AbortController();
    const { signal } = composerControlsAbort;
    composer.dataset.waComposerBound = '1';
    let composerSendInFlight = false;

    const boot = readComposerBoot(pageRoot);
    const withinWindow = Boolean(boot.withinWindow);
    initUpiQrSender();
    const upiQrBtn = pageRoot.querySelector('#waUpiQrBtn');
    upiQrBtn?.addEventListener('click', () => {
        const ctx = boot.templateContext || {};
        const pageWaId = pageRoot.querySelector('.wa-inbox-chat')?.getAttribute('data-wa-active-id') ?? '';
        const phoneRaw = boot.customerPhone
            || boot.waId
            || ctx.customer_phone
            || ctx.phone
            || pageWaId;
        openUpiQrSenderModal({
            name: ctx.customer_name || boot.contactName || ctx.contact_name || '',
            phone: normalizePhoneDigits(phoneRaw),
            orderId: ctx.order_id || '',
        });
    }, { signal });
    const textarea = pageRoot.querySelector('#waComposerTextarea');
    const mediaInput = pageRoot.querySelector('#waMediaInput');
    const composerErrorEl = pageRoot.querySelector('#waComposerError');
    const slashMenu = pageRoot.querySelector('#waSlashMenu');
    const quickPopover = pageRoot.querySelector('#waQuickRepliesPopover');
    const quickList = pageRoot.querySelector('#waQuickRepliesList');
    const quickSearch = pageRoot.querySelector('#waQuickRepliesSearch');
    const templatesPanel = pageRoot.querySelector('#waTemplatesPanel');
    const templatesList = pageRoot.querySelector('#waTemplatesList');
    const templatesSearch = pageRoot.querySelector('#waTemplatesSearch');
    const templateDetail = pageRoot.querySelector('#waTemplateDetail');
    const templateDetailMeta = pageRoot.querySelector('#waTemplateDetailMeta');
    const templateVariableFields = pageRoot.querySelector('#waTemplateVariableFields');
    const templatePreview = pageRoot.querySelector('#waTemplatePreview');
    const templateSendBtn = pageRoot.querySelector('#waTemplateSendBtn');
    const csrf = composer.querySelector('input[name="_token"]')?.value
        || document.querySelector('meta[name="csrf-token"]')?.getAttribute('content')
        || '';
    const mediaUrl = typeof boot.mediaUrl === 'string' ? boot.mediaUrl : '';

    let slashActiveIndex = 0;
    let slashItems = [];
    let selectedTemplate = null;

    const listen = (target, type, handler) => {
        target?.addEventListener(type, handler, { signal });
    };

    const showComposerError = (message) => {
        if (!composerErrorEl || !message) {
            return;
        }

        composerErrorEl.textContent = message;
        composerErrorEl.hidden = false;
    };

    const clearComposerError = () => {
        if (!composerErrorEl) {
            return;
        }

        composerErrorEl.textContent = '';
        composerErrorEl.hidden = true;
    };

    const normalizeTemplateContextValue = (value) => {
        if (value === null || value === undefined) {
            return '';
        }

        const str = String(value).trim();
        if (str === '' || str.toLowerCase() === 'null' || str.toLowerCase() === 'undefined') {
            return '';
        }

        return str;
    };

    const templateVarPlaceholder = (key) => {
        const labels = {
            device_model: 'Enter device model',
            customer_name: 'Enter customer name',
            order_id: 'Enter order ID',
        };

        if (labels[key]) {
            return labels[key];
        }

        return `Enter ${String(key || 'value').replace(/_/g, ' ')}`;
    };

    const normalizeQuickReplies = () => (boot.quickReplies || []).filter((item) => item && typeof item === 'object' && item.body);

    const closeSlashMenu = () => {
        if (slashMenu) {
            slashMenu.hidden = true;
        }
        slashItems = [];
        slashActiveIndex = 0;
    };

    const closeQuickPopover = () => {
        if (quickPopover) {
            quickPopover.hidden = true;
        }
    };

    const closeTemplatesPanel = () => {
        if (templatesPanel) {
            templatesPanel.hidden = true;
        }
        selectedTemplate = null;
        if (templateDetail) {
            templateDetail.hidden = true;
        }
    };

    const insertQuickReply = (body) => {
        if (!(textarea instanceof HTMLTextAreaElement) || !body) {
            return;
        }

        textarea.value = body;
        textarea.focus();
        closeSlashMenu();
        closeQuickPopover();
    };

    const filterQuickReplies = (query) => {
        const q = String(query || '').toLowerCase();

        return normalizeQuickReplies().filter((item) => {
            if (!q) {
                return true;
            }

            return (item.shortcut || '').toLowerCase().includes(q)
                || (item.label || '').toLowerCase().includes(q)
                || (item.body || '').toLowerCase().includes(q);
        });
    };

    const renderQuickPopoverList = (query) => {
        if (!quickList) {
            return;
        }

        const items = filterQuickReplies(query);
        quickList.innerHTML = items.map((item, index) => (
            `<li><button type="button" class="wa-popover-item" data-qr-index="${index}">`
            + `${escapeHtml(item.label || item.shortcut || 'Reply')}`
            + `<small>${escapeHtml(item.body)}</small></button></li>`
        )).join('');
        quickList._items = items;
    };

    const slashFilterFromText = (value) => {
        if (!value.startsWith('/')) {
            return null;
        }

        const rest = value.slice(1);
        if (rest.includes('\n') || rest.includes(' ')) {
            return null;
        }

        return rest.toLowerCase();
    };

    const highlightSlashIndex = () => {
        if (!slashMenu) {
            return;
        }

        slashMenu.querySelectorAll('.wa-slash-item').forEach((node, idx) => {
            node.classList.toggle('is-active', idx === slashActiveIndex);
        });
        slashMenu.querySelector('.wa-slash-item.is-active')?.scrollIntoView({ block: 'nearest' });
    };

    const renderSlashMenu = (filter) => {
        if (!withinWindow || !slashMenu || !(textarea instanceof HTMLTextAreaElement)) {
            return;
        }

        const items = normalizeQuickReplies().filter((item) => {
            if (!filter) {
                return true;
            }

            const shortcut = (item.shortcut || '').toLowerCase();
            const label = (item.label || '').toLowerCase();
            const body = (item.body || '').toLowerCase();

            return shortcut.startsWith(filter) || label.includes(filter) || shortcut.includes(filter)
                || body.includes(filter);
        });
        slashItems = items;
        slashActiveIndex = 0;
        if (items.length === 0) {
            closeSlashMenu();

            return;
        }

        slashMenu.innerHTML = items.map((item, index) => {
            const active = index === 0 ? ' is-active' : '';

            return `<button type="button" class="wa-slash-item${active}" data-index="${index}">`
                + `<div class="wa-slash-item__row"><span class="wa-slash-item__shortcut">/${escapeHtml(item.shortcut || 'reply')}</span>`
                + `<span>${escapeHtml(item.label || '')}</span></div>`
                + `<div class="wa-slash-item__preview">${escapeHtml(item.body)}</div></button>`;
        }).join('');
        slashMenu.hidden = false;
    };

    const openTemplatesPanel = () => {
        if (!templatesPanel) {
            return;
        }

        templatesPanel.hidden = false;
        renderTemplateList();
        if (templatesSearch instanceof HTMLInputElement) {
            templatesSearch.value = '';
            templatesSearch.focus();
        }
    };

    const templateCategories = ['Support', 'Orders', 'Follow-up', 'Test'];

    const filterTemplates = (query) => {
        const q = String(query || '').toLowerCase();

        return (boot.templates || []).filter((tpl) => {
            if (!tpl || !tpl.name) {
                return false;
            }
            if (!q) {
                return true;
            }

            return (tpl.name || '').toLowerCase().includes(q)
                || (tpl.label || '').toLowerCase().includes(q)
                || (tpl.category || '').toLowerCase().includes(q)
                || (tpl.preview || '').toLowerCase().includes(q);
        });
    };

    function renderTemplateList() {
        if (!templatesList) {
            return;
        }

        const items = filterTemplates(templatesSearch instanceof HTMLInputElement ? templatesSearch.value : '');
        let html = '';
        templateCategories.forEach((category) => {
            const group = items.filter((tpl) => (tpl.category || '') === category);
            if (group.length === 0) {
                return;
            }

            html += `<div class="wa-templates-group-title">${escapeHtml(category)}</div>`;
            group.forEach((tpl) => {
                html += `<button type="button" class="wa-template-pick" data-name="${escapeHtml(tpl.name)}">`
                    + `${escapeHtml(tpl.label || tpl.name)}`
                    + `<div class="small text-muted">${escapeHtml((tpl.preview || '').slice(0, 96))}</div></button>`;
            });
        });
        templatesList.innerHTML = html || '<p class="text-muted small mb-0">No templates match your search.</p>';
        if (templateDetail) {
            templateDetail.hidden = true;
        }
    }

    const collectTemplateParameters = () => Array.from(templateVariableFields?.querySelectorAll('.wa-tpl-var') || []).map((input) => normalizeTemplateContextValue(input.value));

    const renderTemplatePreview = () => {
        if (!selectedTemplate || !templatePreview) {
            return;
        }

        let text = selectedTemplate.preview || '';
        collectTemplateParameters().forEach((value, index) => {
            const token = `{{${index + 1}}}`;
            const replacement = value !== '' ? value : token;
            text = text.split(token).join(replacement);
        });
        templatePreview.textContent = text;
    };

    const openTemplatesFromUi = () => {
        if (withinWindow) {
            return;
        }

        closeQuickPopover();
        closeSlashMenu();
        openTemplatesPanel();
    };

    listen(textarea, 'input', () => {
        if (!(textarea instanceof HTMLTextAreaElement)) {
            return;
        }

        if (!withinWindow) {
            closeSlashMenu();

            return;
        }

        const filter = slashFilterFromText(textarea.value);
        if (filter === null) {
            closeSlashMenu();

            return;
        }

        renderSlashMenu(filter);
    });

    listen(textarea, 'keydown', (event) => {
        if (!(textarea instanceof HTMLTextAreaElement)) {
            return;
        }

        if (slashMenu && !slashMenu.hidden && slashItems.length > 0) {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                slashActiveIndex = (slashActiveIndex + 1) % slashItems.length;
                highlightSlashIndex();
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                slashActiveIndex = (slashActiveIndex - 1 + slashItems.length) % slashItems.length;
                highlightSlashIndex();
            } else if (event.key === 'Enter') {
                event.preventDefault();
                const pick = slashItems[slashActiveIndex];
                if (pick) {
                    insertQuickReply(pick.body);
                }
            } else if (event.key === 'Escape') {
                event.preventDefault();
                closeSlashMenu();
            }

            return;
        }

        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            if (!composerSendInFlight) {
                composer.requestSubmit();
            }
        }
    });

    listen(slashMenu, 'click', (event) => {
        const btn = event.target.closest('.wa-slash-item');
        if (!btn) {
            return;
        }

        const pick = slashItems[parseInt(btn.getAttribute('data-index') || '0', 10)];
        if (pick) {
            insertQuickReply(pick.body);
        }
    });

    listen(pageRoot.querySelector('#waQuickRepliesBtn'), 'click', () => {
        if (!withinWindow || !quickPopover) {
            return;
        }

        const open = quickPopover.hidden;
        closeTemplatesPanel();
        closeSlashMenu();
        if (open) {
            renderQuickPopoverList('');
            quickPopover.hidden = false;
            quickSearch?.focus();
        } else {
            closeQuickPopover();
        }
    });

    listen(quickSearch, 'input', () => {
        if (quickSearch instanceof HTMLInputElement) {
            renderQuickPopoverList(quickSearch.value);
        }
    });

    listen(quickList, 'click', (event) => {
        const btn = event.target.closest('[data-qr-index]');
        if (!btn || !quickList?._items) {
            return;
        }

        const pick = quickList._items[parseInt(btn.getAttribute('data-qr-index') || '0', 10)];
        if (pick) {
            insertQuickReply(pick.body);
        }
    });

    listen(pageRoot.querySelector('#waTemplatesBtn'), 'click', openTemplatesFromUi);
    listen(pageRoot.querySelector('#waTemplatesExpiredBtn'), 'click', openTemplatesFromUi);
    listen(pageRoot.querySelector('#waTemplatesClose'), 'click', closeTemplatesPanel);
    listen(templatesPanel, 'click', (event) => {
        if (event.target === templatesPanel) {
            closeTemplatesPanel();
        }
    });
    listen(templatesSearch, 'input', renderTemplateList);
    listen(templatesList, 'click', (event) => {
        const btn = event.target.closest('.wa-template-pick');
        if (!btn || !templateDetail || !templateVariableFields || !templateDetailMeta) {
            return;
        }

        const name = btn.getAttribute('data-name');
        selectedTemplate = (boot.templates || []).find((tpl) => tpl.name === name) || null;
        if (!selectedTemplate) {
            return;
        }

        templateDetail.hidden = false;
        templateDetailMeta.textContent = `${selectedTemplate.category || ''} · ${selectedTemplate.name || ''}`;
        const ctx = boot.templateContext || {};
        const vars = Array.isArray(selectedTemplate.variables) ? selectedTemplate.variables : [];
        templateVariableFields.innerHTML = vars.map((key, index) => {
            const val = normalizeTemplateContextValue(ctx[key]);
            const placeholder = templateVarPlaceholder(key);

            return `<label for="waTplVar${index}">${escapeHtml(String(key).replace(/_/g, ' '))}</label>`
                + `<input type="text" class="form-control wa-tpl-var" id="waTplVar${index}" data-var-key="${escapeHtml(key)}" value="${escapeHtml(val)}" placeholder="${escapeHtml(placeholder)}" maxlength="512">`;
        }).join('');
        renderTemplatePreview();
    });
    listen(templateVariableFields, 'input', renderTemplatePreview);

    listen(templateSendBtn, 'click', async () => {
        if (!selectedTemplate || !boot.templateUrl || !csrf || !(templateSendBtn instanceof HTMLButtonElement)) {
            return;
        }

        templateSendBtn.disabled = true;
        try {
            const response = await fetch(boot.templateUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({
                    template_name: selectedTemplate.name,
                    parameters: collectTemplateParameters(),
                }),
                signal,
            });

            if (response.ok) {
                clearComposerError();
                closeTemplatesPanel();
                await refreshMessagesFromServer(pageRoot, signal);
            } else if (response.status === 422) {
                showComposerError(await readJsonErrorMessage(response, 'Could not send template.'));
            } else {
                showComposerError('Could not send template. Please try again.');
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }
            showComposerError('Could not send template. Please check your connection and try again.');
        } finally {
            templateSendBtn.disabled = false;
        }
    });

    listen(document, 'click', (event) => {
        const target = event.target;
        if (slashMenu && !slashMenu.hidden && !slashMenu.contains(target) && target !== textarea) {
            closeSlashMenu();
        }
        if (quickPopover && !quickPopover.hidden
            && !quickPopover.contains(target)
            && target !== pageRoot.querySelector('#waQuickRepliesBtn')) {
            closeQuickPopover();
        }
    });

    listen(document, 'keydown', (event) => {
        if (event.key !== 'Escape') {
            return;
        }

        closeSlashMenu();
        closeQuickPopover();
        closeTemplatesPanel();
    });

    listen(mediaInput, 'change', async () => {
        if (!(mediaInput instanceof HTMLInputElement)) {
            return;
        }

        const file = mediaInput.files?.[0];
        if (!file || !csrf || mediaUrl === '') {
            return;
        }

        const formData = new FormData();
        formData.append('_token', csrf);
        formData.append('file', file);
        try {
            const response = await fetch(mediaUrl, {
                method: 'POST',
                body: formData,
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                signal,
            });

            if (response.ok) {
                clearComposerError();
                await refreshMessagesFromServer(pageRoot, signal);
            } else if (response.status === 422) {
                showComposerError(await readJsonErrorMessage(response, 'Could not send media.'));
            } else {
                showComposerError('Could not send media. Please try again.');
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }
            showComposerError('Could not send media. Please check your connection and try again.');
        } finally {
            mediaInput.value = '';
        }
    });

    listen(composer, 'submit', async (event) => {
        if (!(textarea instanceof HTMLTextAreaElement) || !csrf) {
            return;
        }

        event.preventDefault();
        if (composerSendInFlight) {
            return;
        }

        const body = textarea.value.trim();
        if (!body) {
            return;
        }

        composerSendInFlight = true;
        const composerMode = composer.dataset.composerMode || 'reply';
        const postUrl = composerMode === 'note'
            ? (composer.dataset.noteUrl || composer.action)
            : composer.action;
        const submitButtons = composer.querySelectorAll('button[type="submit"]');
        submitButtons.forEach((btn) => {
            btn.disabled = true;
        });
        clearComposerError();

        try {
            const response = await fetch(postUrl, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf,
                },
                body: JSON.stringify({ body }),
                signal,
            });

            if (response.ok) {
                textarea.value = '';
                closeSlashMenu();
                clearComposerError();
                if (composerMode === 'note') {
                    showAppToast('Note saved.');
                    if (typeof hooks.onNoteSaved === 'function') {
                        await hooks.onNoteSaved();
                    }
                } else {
                    await refreshMessagesFromServer(pageRoot, signal);
                }
            } else if (response.status === 422) {
                const message = await readJsonErrorMessage(
                    response,
                    composerMode === 'note' ? 'Could not save note.' : 'Could not send message.',
                );
                showComposerError(message);
                if (composerMode === 'note') {
                    showAppToast(message, 'danger');
                }
            } else {
                const message = composerMode === 'note'
                    ? 'Could not save note. Please try again.'
                    : 'Could not send message. Please try again.';
                showComposerError(message);
                if (composerMode === 'note') {
                    showAppToast(message, 'danger');
                }
            }
        } catch (error) {
            if (error?.name === 'AbortError') {
                return;
            }
            const message = composerMode === 'note'
                ? 'Could not save note. Please check your connection and try again.'
                : 'Could not send message. Please check your connection and try again.';
            showComposerError(message);
            if (composerMode === 'note') {
                showAppToast(message, 'danger');
            }
        } finally {
            composerSendInFlight = false;
            submitButtons.forEach((btn) => {
                btn.disabled = false;
            });
        }
    });
};
