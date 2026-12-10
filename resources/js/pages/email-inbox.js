document.addEventListener('DOMContentLoaded', () => {
    const page = document.getElementById('email-inbox-page');
    if (!page) {
        return;
    }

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
        item.addEventListener('click', () => {
            if (!bodyEl) {
                return;
            }
            const key = item.getAttribute('data-template');
            if (key === 'blank') {
                return;
            }
            bodyEl.value = `${bodyEl.value}\n[Template: ${item.textContent?.trim() ?? key}]`.trim();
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

    const reload = () => window.location.reload();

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
            reload();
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
                reload();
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
                reload();
            } catch {
                window.alert('Could not update tab.');
            }
        });
    });
});