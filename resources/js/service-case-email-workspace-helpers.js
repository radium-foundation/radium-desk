/**
 * Email workspace helpers — re-export shared channel UX + email-specific cursors.
 */
export {
    canStartSend,
    isNearBottom,
    preferDefaultSubject,
    textToHtml,
    notifyChannelSuccess,
    notifyChannelFailure,
    highlightChannelTarget,
} from './c360-channel-ux';

export const buildThreadQuery = (baseUrl, params = {}) => {
    const url = new URL(baseUrl, window.location.origin);

    Object.entries(params).forEach(([key, value]) => {
        if (value === null || value === undefined || value === '') {
            return;
        }

        url.searchParams.set(key, String(value));
    });

    return `${url.pathname}${url.search}`;
};

export const oldestCursorFromMessages = (messages) => {
    if (! Array.isArray(messages) || messages.length === 0) {
        return null;
    }

    const first = messages[0];

    return {
        before_at: first.occurred_at,
        before_id: first.id,
        before_direction: first.direction,
    };
};

export const SERVICE_CASE_EMAIL_TEMPLATE_TOKENS = [
    'customer_name',
    'order_id',
    'case_reference',
    'serial',
    'email',
];

export const safeServiceCaseEmailValue = (value) => {
    const text = String(value ?? '')
        .replace(/<[^>]*>/g, '')
        .replace(/[\u0000-\u001F\u007F]/g, ' ')
        .trim();

    return text !== '' ? text : '—';
};

export const interpolateServiceCaseEmailTemplate = (template, context = {}) => SERVICE_CASE_EMAIL_TEMPLATE_TOKENS
    .reduce(
        (text, token) => text.split(`{${token}}`).join(safeServiceCaseEmailValue(context?.[token])),
        String(template ?? ''),
    );

export const readServiceCaseEmailComposeContext = (button) => ({
    customer_name: button?.dataset?.c360EmailCustomer || '',
    order_id: button?.dataset?.c360EmailOrderId || '',
    case_reference: button?.dataset?.c360EmailCase || '',
    serial: button?.dataset?.c360EmailSerial || '',
    email: button?.dataset?.c360EmailAddress || '',
});

export const newestCursorFromMessages = (messages) => {
    if (! Array.isArray(messages) || messages.length === 0) {
        return null;
    }

    const last = messages[messages.length - 1];

    return {
        since_at: last.occurred_at,
        since_id: last.id,
        since_direction: last.direction,
    };
};
