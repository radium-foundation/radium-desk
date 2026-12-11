import { createEchoInstance } from './live-dashboard-reverb';

const composerTyping = () => {
    const body = document.getElementById('emailInboxComposerBody');

    return body instanceof HTMLTextAreaElement && document.activeElement === body;
};

const showNewEmailBanner = () => {
    const banner = document.getElementById('emailInboxLiveBanner');
    if (!banner) {
        return;
    }

    banner.hidden = false;
};

export const initEmailInboxLive = (pageRoot) => {
    if (!pageRoot) {
        return { destroy: () => {} };
    }

    let lastSignature = pageRoot.dataset.liveSignature ?? '';
    let echo = null;
    let channel = null;

    const userId = pageRoot.dataset.userId;
    const hasEcho = Boolean(pageRoot.dataset.echoKey) && userId;

    if (hasEcho) {
        echo = createEchoInstance(pageRoot);

        if (echo) {
            channel = echo.private(`email-inbox.${userId}`);
            channel.listen('.EmailInboxUpdated', (payload) => {
                const signature = String(payload?.signature ?? '');

                if (signature !== '' && signature !== lastSignature && !composerTyping()) {
                    lastSignature = signature;
                    showNewEmailBanner();
                }
            });
        }
    }

    return {
        destroy: () => {
            if (channel) {
                echo?.leave?.(`email-inbox.${userId}`);
            }

            echo?.disconnect?.();
        },
    };
};