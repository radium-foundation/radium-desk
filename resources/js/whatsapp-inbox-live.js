import { initInboxSilentSync } from './inbox-silent-sync';
import { rehydrateInboxInboundTranslations } from './inbox-reply-translate';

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
        onAfterSync: () => rehydrateInboxInboundTranslations(pageRoot),
    });
};