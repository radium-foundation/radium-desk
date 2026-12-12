import { initInboxSilentSync } from './inbox-silent-sync';

export const initEmailInboxLive = (pageRoot, { onAfterSync } = {}) => {
    if (!pageRoot) {
        return { destroy: () => {} };
    }

    return initInboxSilentSync({
        pageRoot,
        channelName: 'email-inbox',
        eventName: 'EmailInboxUpdated',
        searchInputId: 'emailInboxSearchInput',
        messagesContainerId: 'emailInboxMessages',
        composerSelector: '#emailInboxComposerBody',
        baseDocumentTitle: 'Email Inbox',
        onAfterSync,
    });
};