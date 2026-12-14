import {
    buildEligibleAwServiceReferenceFromMantraRdExpiry,
    proposeOemSubscriptionExpiryFromDraft,
} from './dashboard-oem-rd-expiry-prefill';

/** @type {Map<number, { sessionPublicId: string, completeAssignmentUrl: string, oem: string, proposedRdExpiryYmd: string|null, proposedRdExpiryDisplay: string|null, serviceReferenceOverride: string|null }>} */
const OEM_INLINE_COMPLETION = new Map();

const readAcplOemReference = (draft) => {
    const raw = draft?.oem_reference ?? draft?.fields?.oem_reference;
    if (typeof raw !== 'string') {
        return '';
    }

    return raw.trim();
};

export const getOemInlineCompletionContext = (incidentId) => {
    const id = Number(incidentId);
  if (!Number.isFinite(id) || id <= 0) {
        return null;
    }

    return OEM_INLINE_COMPLETION.get(id) ?? null;
};

export const clearOemInlineCompletionContext = (incidentId) => {
    OEM_INLINE_COMPLETION.delete(Number(incidentId));
};

export const registerOemInlineCompletionFromSession = (incidentId, session, baseUrl) => {
    const id = Number(incidentId);
    const draft = session?.draft;
    if (!draft || session?.status !== 'draft_ready') {
        clearOemInlineCompletionContext(id);
        return false;
    }

    const sessionPublicId = session.public_id;
    if (!sessionPublicId || !baseUrl) {
        return false;
    }

    const oem = draft.oem ?? session.oem ?? 'mantra';
    const oemReference = readAcplOemReference(draft);
    const proposedRdExpiryYmd = proposeOemSubscriptionExpiryFromDraft(draft, oem);

    if (!proposedRdExpiryYmd && oemReference === '') {
        clearOemInlineCompletionContext(id);
        return false;
    }

    const awDisplay = proposedRdExpiryYmd
        ? buildEligibleAwServiceReferenceFromMantraRdExpiry(proposedRdExpiryYmd)
        : null;

    OEM_INLINE_COMPLETION.set(id, {
        sessionPublicId,
        completeAssignmentUrl: `${baseUrl}/${id}/oem-handoff/sessions/${sessionPublicId}/complete-assignment`,
        oem,
        proposedRdExpiryYmd,
        proposedRdExpiryDisplay: oemReference !== '' ? oemReference : awDisplay,
        serviceReferenceOverride: oemReference !== '' ? oemReference : null,
    });

    return true;
};