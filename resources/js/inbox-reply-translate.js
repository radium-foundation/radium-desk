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

/** @type {Map<string, { open: boolean, activeLang: 'hi' | 'en', texts: { hi?: string, en?: string } }>} */
const inboundTranslationState = new Map();

const inboundBubbleKey = (bubble, originalText) => {
    const id = bubble?.dataset?.waMessageId?.trim() ?? '';

    return id !== '' ? id : originalText;
};

const renderInboundTranslation = (box, state) => {
    box.replaceChildren();

    const header = document.createElement('div');
    header.className = 'wa-msg-translation__header';

    ['hi', 'en'].forEach((lang) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'wa-msg-translation__lang-btn';
        btn.dataset.waTranslateSwitch = lang;
        btn.textContent = lang === 'hi' ? 'Hindi' : 'English';
        if (state.activeLang === lang) {
            btn.classList.add('is-active');
        }
        header.appendChild(btn);
    });

    const text = document.createElement('div');
    text.className = 'wa-msg-translation__text';
    text.textContent = state.texts[state.activeLang] ?? '';

    box.appendChild(header);
    box.appendChild(text);
    box.dataset.filled = '1';
};

const showInboundLoading = (box) => {
    box.replaceChildren();
    const loading = document.createElement('span');
    loading.className = 'text-muted small';
    loading.textContent = 'Translating…';
    box.appendChild(loading);
    box.dataset.filled = '0';
};

const fetchInboundTranslation = async (url, originalText, targetLanguage) => {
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
            target_language: targetLanguage,
            mode: 'inbound',
        }),
    });

    if (!response.ok) {
        const message = await readJsonError(response, 'Could not translate this message.');
        throw new Error(message);
    }

    const data = await response.json();
    if (typeof data.translated_text !== 'string' || data.translated_text === '') {
        throw new Error('Could not translate this message.');
    }

    return data.translated_text;
};

const ensureInboundLang = async ({ bubble, button, translationBox, bodyEl, url, state, lang }) => {
    if (state.texts[lang]) {
        state.activeLang = lang;
        renderInboundTranslation(translationBox, state);

        return;
    }

    const originalText = bodyEl.textContent?.trim() ?? '';
    if (!originalText || !url) {
        return;
    }

    button.classList.add('is-loading');
    translationBox.classList.remove('d-none');
    showInboundLoading(translationBox);

    try {
        const translated = await fetchInboundTranslation(url, originalText, lang);
        state.texts[lang] = translated;
        state.activeLang = lang;
        state.open = true;
        renderInboundTranslation(translationBox, state);
    } catch (error) {
        window.alert(error instanceof Error ? error.message : 'Could not translate this message.');
        if (!state.texts.hi && !state.texts.en) {
            translationBox.classList.add('d-none');
            translationBox.replaceChildren();
            state.open = false;
        } else {
            renderInboundTranslation(translationBox, state);
        }
    } finally {
        button.classList.remove('is-loading');
    }
};

export const rehydrateInboxInboundTranslations = (scope = document) => {
    scope.querySelectorAll('#waInboxMessages .wa-inbox-bubble').forEach((bubble) => {
        const bodyEl = bubble.querySelector('.wa-inbox-bubble-body');
        const translationBox = bubble.querySelector('[data-wa-translation-box]');
        if (!bodyEl || !translationBox) {
            return;
        }

        const originalText = bodyEl.textContent?.trim() ?? '';
        const key = inboundBubbleKey(bubble, originalText);
        const state = inboundTranslationState.get(key);
        if (!state?.open) {
            return;
        }

        const cached = state.texts[state.activeLang];
        if (typeof cached !== 'string' || cached === '') {
            return;
        }

        renderInboundTranslation(translationBox, state);
        translationBox.classList.remove('d-none');
    });
};

export const initInboxInboundHindiTranslate = (scope = document) => {
    if (!scope || scope.dataset.waInboundHindiTranslateBound === '1') {
        return;
    }

    scope.dataset.waInboundHindiTranslateBound = '1';

    scope.addEventListener('click', async (event) => {
        const switchBtn = event.target.closest('[data-wa-translate-switch]');
        const translateBtn = switchBtn ? null : event.target.closest('[data-wa-translate-hindi]');
        const button = switchBtn ?? translateBtn;
        if (!button) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();

        const messagesRoot = event.target.closest('#waInboxMessages');
        const url = messagesRoot?.getAttribute('data-translate-reply-url') || '';

        const bubble = button.closest('.wa-inbox-bubble');
        const bodyEl = bubble?.querySelector('.wa-inbox-bubble-body');
        const translationBox = bubble?.querySelector('[data-wa-translation-box]');
        const hindiToggleBtn = bubble?.querySelector('[data-wa-translate-hindi]');
        if (!bodyEl || !translationBox || !hindiToggleBtn) {
            return;
        }

        const originalText = bodyEl.textContent?.trim() ?? '';
        const key = inboundBubbleKey(bubble, originalText);
        let state = inboundTranslationState.get(key);
        if (!state) {
            state = { open: false, activeLang: 'hi', texts: {} };
            inboundTranslationState.set(key, state);
        }

        if (switchBtn) {
            const lang = switchBtn.getAttribute('data-wa-translate-switch');
            if (lang !== 'hi' && lang !== 'en') {
                return;
            }

            await ensureInboundLang({
                bubble,
                button: hindiToggleBtn,
                translationBox,
                bodyEl,
                url,
                state,
                lang,
            });

            return;
        }

        if (!translationBox.classList.contains('d-none') && state.open) {
            translationBox.classList.add('d-none');
            state.open = false;

            return;
        }

        state.open = true;
        const lang = state.activeLang || 'hi';
        if (state.texts[lang]) {
            state.activeLang = lang;
            renderInboundTranslation(translationBox, state);
            translationBox.classList.remove('d-none');

            return;
        }

        await ensureInboundLang({
            bubble,
            button: hindiToggleBtn,
            translationBox,
            bodyEl,
            url,
            state,
            lang: 'hi',
        });
    });
};

export const initInboxReplyTranslate = (scope = document) => {
    scope.querySelectorAll('[data-inbox-reply-translate]').forEach((root) => {
        bindTranslateRoot(root);
    });
};