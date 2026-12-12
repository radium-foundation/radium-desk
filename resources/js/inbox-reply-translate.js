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
    const primaryLabelEl = root.querySelector('[data-inbox-translate-primary-label]');
    const spinner = root.querySelector('[data-inbox-translate-spinner]');
    const undoBtn = root.querySelector('[data-inbox-translate-undo]');
    const url = root.getAttribute('data-translate-url') || '';
    const primaryCode = root.getAttribute('data-primary-code') || '';
    const primaryLabel = root.getAttribute('data-primary-label') || 'Translate';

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

    if (primaryLabelEl && primaryLabel) {
        primaryLabelEl.textContent = `🌐 ${primaryLabel}`;
    }
};

export const initInboxReplyTranslate = (scope = document) => {
    scope.querySelectorAll('[data-inbox-reply-translate]').forEach((root) => {
        bindTranslateRoot(root);
    });
};