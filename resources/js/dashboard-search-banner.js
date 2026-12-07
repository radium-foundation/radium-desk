import { legacyPaymentBlocksPaidImport } from './intake-search-flow';

const getSearchBanner = (card) => card?.querySelector('[data-dashboard-search-banner]') ?? null;

export const resolveSearchBannerMessage = ({
    matchCount = 0,
    query = '',
    error = null,
    intake = null,
    historical = null,
    statutoryInvoiceCount = 0,
} = {}) => {
    if (error) {
        return error;
    }

    if (statutoryInvoiceCount > 0 && statutoryInvoiceCount === matchCount) {
        const trimmedQuery = query.trim();
        const label = statutoryInvoiceCount === 1 ? 'statutory invoice' : 'statutory invoices';

        return trimmedQuery !== ''
            ? `Showing ${statutoryInvoiceCount} ${label} for ${trimmedQuery}`
            : `Showing ${statutoryInvoiceCount} ${label}`;
    }

    if (historical?.url) {
        const trimmedQuery = (historical.query || query).trim();

        return trimmedQuery !== ''
            ? `Historical invoice lookup available for ${trimmedQuery}`
            : 'Historical invoice lookup available';
    }

    if (intake?.requires_confirmation && intake?.legacy_preview) {
        if (legacyPaymentBlocksPaidImport(intake.legacy_preview)) {
            return 'Payment Failed / Unpaid — create a new inquiry case. Do not assign Ref. No. until payment is received';
        }

        return 'Legacy order found — create service request';
    }

    if (intake?.classification === 'new_contact') {
        return 'No existing record — create new service request';
    }

    if ((intake?.matches ?? []).length > 0) {
        return 'Desk record found — create service request';
    }

    if (matchCount === 0) {
        const trimmedQuery = query.trim();

        return trimmedQuery !== ''
            ? `No record found for ${trimmedQuery}`
            : 'No record found.';
    }

    const trimmedQuery = query.trim();

    return trimmedQuery !== ''
        ? `Showing results for ${trimmedQuery}`
        : `Showing ${matchCount} matching ${matchCount === 1 ? 'service case' : 'service cases'}`;
};

export const showSearchBanner = (card, {
    matchCount = 0,
    query = '',
    error = null,
    intake = null,
    historical = null,
    statutoryInvoiceCount = 0,
} = {}) => {
    const banner = getSearchBanner(card);

    if (!banner) {
        return;
    }

    const title = banner.querySelector('[data-dashboard-search-banner-title]');
    const message = banner.querySelector('[data-dashboard-search-banner-message]');
    const bannerMessage = resolveSearchBannerMessage({
        matchCount,
        query,
        error,
        intake,
        historical,
        statutoryInvoiceCount,
    });

    banner.classList.toggle('dashboard-search-banner--error', Boolean(error));

    if (error || matchCount === 0) {
        title?.classList.add('d-none');
    } else {
        title?.classList.remove('d-none');
    }

    if (message) {
        message.textContent = bannerMessage;
    }

    banner.classList.remove('d-none');
    banner.hidden = false;
};

export const hideSearchBanner = (card) => {
    const banner = getSearchBanner(card);

    if (!banner) {
        return;
    }

    banner.classList.remove('dashboard-search-banner--error');
    banner.classList.add('d-none');
    banner.hidden = true;
};
