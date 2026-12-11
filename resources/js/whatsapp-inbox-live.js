import { initInboxSilentSync } from './inbox-silent-sync';

export const initWhatsAppInboxLive = (pageRoot) => {
    if (!pageRoot) {
        return { destroy: () => {} };
    }

    return initInboxSilentSync({
        pageRoot,
        channelName: 'whatsapp-inbox',
        eventName: 'WhatsAppInboxUpdated',
        searchInputId: 'waInboxSearchInput',
        messagesContainerId: 'waInboxMessages',
        composerSelector: '#waComposerTextarea',
        baseDocumentTitle: 'WhatsApp Inbox',
    });
};