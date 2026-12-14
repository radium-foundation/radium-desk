const resolveCsrfToken = () =>
    document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') ?? '';

const readJsonError = async (response, fallback) => {
    try {
        const data = await response.json();
        if (data && typeof data.message === 'string' && data.message !== '') {
            return data.message;
        }
    } catch {
        // ignore
    }

    return fallback;
};

const bindTranslateRoot = (root) => {
    if (!root || root.dataset.inboxTranslateBound === '1') {
        return;
    }

    const composer = root.closest('.wa-inbox-composer-shell, .email-inbox-composer, .wa-inbox-composer');
    const textarea = composer?.querySelector('textarea');
    if (!textarea) {
        return;
    }

    root.dataset.inboxTranslateBound = '1';

    const primaryBtn = root.querySelector('[data-inbox-translate-primary]');
    const spinner = root.querySelector('[data-inbox-translate-spinner]');
    const undoBtn = root.querySelector('[data-inbox-translate-undo]');
    const url = root.getAttribute('data-translate-url') || '';
    const primaryCode = root.getAttribute('data-primary-code') || '';
    let originalDraft = null;

    const setLoading = (loading) => {
        primaryBtn?.toggleAttribute('disabled', loading);
        root.querySelectorAll('[data-inbox-translate-lang]').forEach((node) => {
            node.toggleAttribute('disabled', loading);
        });
        spinner?.classList.toggle('d-none', !loading);
    };

    const showUndo = (visible) => {
        undoBtn?.classList.toggle('d-none', !visible);
    };

    const translateTo = async (targetLanguage) => {
        const text = textarea.value.trim();
        if (!text || !url || !targetLanguage) {
            return;
        }

        setLoading(true);
        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': resolveCsrfToken(),
                },
                body: JSON.stringify({
                    text,
                    target_language: targetLanguage,
                }),
            });

            if (!response.ok) {
                const message = await readJsonError(response, 'Could not translate this draft.');
                window.alert(message);

                return;
            }

            const data = await response.json();
            if (typeof data.translated_text !== 'string' || data.translated_text === '') {
                window.alert('Could not translate this draft.');

                return;
            }

            if (originalDraft === null) {
                originalDraft = textarea.value;
            }

            textarea.value = data.translated_text;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
            showUndo(true);
        } catch {
            window.alert('Could not translate this draft. Please check your connection.');
        } finally {
            setLoading(false);
        }
    };

    if (primaryCode !== '') {
        primaryBtn?.addEventListener('click', (event) => {
            event.preventDefault();
            event.stopPropagation();
            translateTo(primaryCode);
        });
    }

    root.querySelectorAll('[data-inbox-translate-lang]').forEach((button) => {
        button.addEventListener('click', (event) => {
            event.preventDefault();
            const lang = button.getAttribute('data-inbox-translate-lang');
            if (lang) {
                translateTo(lang);
            }
        });
    });

    undoBtn?.addEventListener('click', (event) => {
        event.preventDefault();
        if (originalDraft !== null) {
            textarea.value = originalDraft;
            textarea.dispatchEvent(new Event('input', { bubbles: true }));
            originalDraft = null;
        }
        showUndo(false);
    });

    textarea.addEventListener('input', () => {
        if (originalDraft !== null && textarea.value === originalDraft) {
            originalDraft = null;
            showUndo(false);
        }
    });

};

const renderInboundHindiTranslation = (box, translatedText) => {
    box.replaceChildren();
    const label = document.createElement('div');
    label.className = 'wa-msg-translation__label';
    label.textContent = 'Hindi';
    const text = document.createElement('div');
    text.className = 'wa-msg-translation__text';
    text.textContent = translatedText;
    box.appendChild(label);
    box.appendChild(text);
    box.dataset.filled = '1';
};

export const initInboxInboundHindiTranslate = (scope = document) => {
    const container = scope.querySelector('#waInboxMessages') ?? scope;
    if (!container || container.dataset.waInboundHindiTranslateBound === '1') {
        return;
    }

    container.dataset.waInboundHindiTranslateBound = '1';

    const url = container.getAttribute('data-translate-reply-url') || '';

    container.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-wa-translate-hindi]');
        if (!button) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const bubble = button.closest('.wa-inbox-bubble');
        const bodyEl = bubble?.querySelector('.wa-inbox-bubble-body');
        const translationBox = bubble?.querySelector('[data-wa-translation-box]');
        if (!bodyEl || !translationBox) {
            return;
        }

        if (!translationBox.classList.contains('d-none')) {
            translationBox.classList.add('d-none');

            return;
        }

        if (translationBox.dataset.filled === '1') {
            translationBox.classList.remove('d-none');

            return;
        }

        const originalText = bodyEl.textContent?.trim() ?? '';
        if (!originalText || !url) {
            return;
        }

        button.classList.add('is-loading');
        translationBox.classList.remove('d-none');
        translationBox.replaceChildren();
        const loading = document.createElement('span');
        loading.className = 'text-muted small';
        loading.textContent = 'Translating…';
        translationBox.appendChild(loading);

        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': resolveCsrfToken(),
                },
                body: JSON.stringify({
                    text: originalText,
                    target_language: 'hi',
                    mode: 'inbound',
                }),
            });

            if (!response.ok) {
                const message = await readJsonError(response, 'Could not translate this message.');
                window.alert(message);
                translationBox.classList.add('d-none');
                translationBox.replaceChildren();

                return;
            }

            const data = await response.json();
            if (typeof data.translated_text !== 'string' || data.translated_text === '') {
                window.alert('Could not translate this message.');
                translationBox.classList.add('d-none');
                translationBox.replaceChildren();

                return;
            }

            renderInboundHindiTranslation(translationBox, data.translated_text);
        } catch {
            window.alert('Could not translate this message. Please check your connection.');
            translationBox.classList.add('d-none');
            translationBox.replaceChildren();
        } finally {
            button.classList.remove('is-loading');
        }
    });
};

export const initInboxReplyTranslate = (scope = document) => {
    scope.querySelectorAll('[data-inbox-reply-translate]').forEach((root) => {
        bindTranslateRoot(root);
    });
};