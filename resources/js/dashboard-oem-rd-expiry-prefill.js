/**
 * Proposed RD subscription expiry from Mantra OEM capture (informational draft only — not persisted until admin tick).
 */

export const OEM_RD_EXPIRY_INELIGIBLE_FOR_AW_MESSAGE =
    'Mantra RD expiry is too near or has passed — Service Reference was not filled. Enter a valid AW reference manually.';

export const OEM_RD_EXPIRY_ELIGIBILITY_MIN_CALENDAR_DAYS_AFTER_TODAY = 3;

const ASIA_KOLKATA = 'Asia/Kolkata';

const isValidCalendarYmd = (ymd) => {
    const match = /^(\d{4})-(\d{2})-(\d{2})$/.exec(ymd);
    if (!match) {
        return false;
    }

    const year = Number(match[1]);
    const month = Number(match[2]);
    const day = Number(match[3]);
    if (!Number.isFinite(year) || !Number.isFinite(month) || !Number.isFinite(day)) {
        return false;
    }

    const probe = new Date(Date.UTC(year, month - 1, day));

    return probe.getUTCFullYear() === year
        && probe.getUTCMonth() === month - 1
        && probe.getUTCDate() === day;
};

export const normalizeRdSubscriptionExpiryYmd = (value) => {
    if (typeof value !== 'string') {
        return null;
    }

    const trimmed = value.trim();
    if (!/^\d{4}-\d{2}-\d{2}$/.test(trimmed) || !isValidCalendarYmd(trimmed)) {
        return null;
    }

    return trimmed;
};

/**
 * @param {Record<string, unknown>|null|undefined} draft Normalized dashboard session draft view
 * @returns {string|null} ISO date (Y-m-d) for HTML date input, or null
 */
/**
 * @param {string|null|undefined} ymd ISO date Y-m-d from Mantra rd_expiry_date
 * @returns {string|null} Human-readable d/m/Y for Service Reference input (e.g. 29/01/2027)
 */
export const formatRdExpiryYmdForServiceReferenceInput = (ymd) => {
    const normalized = normalizeRdSubscriptionExpiryYmd(typeof ymd === 'string' ? ymd : null);
    if (!normalized) {
        return null;
    }

    const [year, month, day] = normalized.split('-');

    return `${day}/${month}/${year}`;
};

/**
 * @param {string|null|undefined} ymd ISO date Y-m-d from Mantra rd_expiry_date
 * @returns {string|null} AW-DD-MM-YYYY (e.g. AW-08-07-2026 from 2026-07-08)
 */
export const formatRdExpiryYmdAsAwServiceReference = (ymd) => {
    const normalized = normalizeRdSubscriptionExpiryYmd(typeof ymd === 'string' ? ymd : null);
    if (!normalized) {
        return null;
    }

    const [year, month, day] = normalized.split('-');

    return `AW-${day}-${month}-${year}`;
};

/**
 * @param {string|null|undefined} value Service reference input (e.g. AW-31-12-2099)
 * @returns {string|null} ISO Y-m-d when value is AW-DD-MM-YYYY; null for other refs
 */
export const parseAwServiceReferenceExpiryYmd = (value) => {
    if (typeof value !== 'string') {
        return null;
    }

    const match = /^aw-(\d{2})-(\d{2})-(\d{4})$/i.exec(value.trim());
    if (!match) {
        return null;
    }

    const [, day, month, year] = match;
    const ymd = `${year}-${month}-${day}`;

    return normalizeRdSubscriptionExpiryYmd(ymd);
};

const ymdToUtcCalendarDate = (ymd) => {
    const normalized = normalizeRdSubscriptionExpiryYmd(ymd);
    if (!normalized) {
        return null;
    }

    const [year, month, day] = normalized.split('-').map((part) => Number(part));
    if (!Number.isFinite(year) || !Number.isFinite(month) || !Number.isFinite(day)) {
        return null;
    }

    return new Date(Date.UTC(year, month - 1, day));
};

const utcCalendarDateToYmd = (date) => {
    const year = date.getUTCFullYear();
    const month = String(date.getUTCMonth() + 1).padStart(2, '0');
    const day = String(date.getUTCDate()).padStart(2, '0');

    return `${year}-${month}-${day}`;
};

/**
 * @param {string} ymd ISO Y-m-d
 * @param {number} days signed calendar-day offset
 * @returns {string|null}
 */
export const addCalendarDaysToYmd = (ymd, days) => {
    const base = ymdToUtcCalendarDate(ymd);
    if (!base) {
        return null;
    }

    const shifted = new Date(base.getTime());
    shifted.setUTCDate(shifted.getUTCDate() + days);

    return utcCalendarDateToYmd(shifted);
};

/**
 * @param {Date} [referenceDate] defaults to now
 * @returns {string} today as Y-m-d in Asia/Kolkata
 */
export const getTodayYmdInAsiaKolkata = (referenceDate = new Date()) => {
    const formatter = new Intl.DateTimeFormat('en-CA', {
        timeZone: ASIA_KOLKATA,
        year: 'numeric',
        month: '2-digit',
        day: '2-digit',
    });

    return formatter.format(referenceDate);
};

/**
 * Eligibility: expiry calendar date must be on or after today (IST) + 3 calendar days.
 *
 * @param {string|null|undefined} expiryYmd
 * @param {string|null|undefined} todayYmd optional inject for tests
 */
export const isMantraRdExpiryEligibleForAwPrefill = (expiryYmd, todayYmd = null) => {
    const normalizedExpiry = normalizeRdSubscriptionExpiryYmd(
        typeof expiryYmd === 'string' ? expiryYmd : null,
    );
    if (!normalizedExpiry) {
        return false;
    }

    const today = todayYmd ?? getTodayYmdInAsiaKolkata();
    const minAllowed = addCalendarDaysToYmd(today, OEM_RD_EXPIRY_ELIGIBILITY_MIN_CALENDAR_DAYS_AFTER_TODAY);
    if (!minAllowed) {
        return false;
    }

    return normalizedExpiry.localeCompare(minAllowed) >= 0;
};

/**
 * @param {string|null|undefined} expiryYmd
 * @param {string|null|undefined} todayYmd optional inject for tests
 * @returns {string|null} AW reference when eligible; null when ineligible or invalid
 */
export const buildEligibleAwServiceReferenceFromMantraRdExpiry = (expiryYmd, todayYmd = null) => {
    if (!isMantraRdExpiryEligibleForAwPrefill(expiryYmd, todayYmd)) {
        return null;
    }

    return formatRdExpiryYmdAsAwServiceReference(expiryYmd);
};

export const proposeRdSubscriptionExpiryFromMantraDraft = (draft) => {
    if (!draft || typeof draft !== 'object') {
        return null;
    }

    const oem = typeof draft.oem === 'string' ? draft.oem : 'mantra';
    if (oem !== 'mantra') {
        return null;
    }

    return normalizeRdSubscriptionExpiryYmd(
        typeof draft.rd_expiry_date === 'string' ? draft.rd_expiry_date : null,
    );
};

export const MORPHO_WHITELIST_ALREADY = 'already_whitelisted';

/**
 * Morpho uses DOM-captured `fields.expiry_date` only (never Mantra rd_expiry_date or warranty fields).
 *
 * @param {Record<string, unknown>|null|undefined} draft
 * @returns {string|null} ISO Y-m-d when already-whitelisted Morpho draft
 */
export const proposeMorphoSubscriptionExpiryFromDraft = (draft) => {
    if (!draft || typeof draft !== 'object') {
        return null;
    }

    const oem = typeof draft.oem === 'string' ? draft.oem : null;
    if (oem !== 'morpho') {
        return null;
    }

    const qualification = typeof draft.whitelist_qualification === 'string'
        ? draft.whitelist_qualification
        : null;
    if (qualification !== MORPHO_WHITELIST_ALREADY) {
        return null;
    }

    const fields = draft.fields;
    if (!fields || typeof fields !== 'object') {
        return null;
    }

    return normalizeRdSubscriptionExpiryYmd(
        typeof fields.expiry_date === 'string' ? fields.expiry_date : null,
    );
};

/**
 * @param {Record<string, unknown>|null|undefined} draft
 * @returns {string|null} Y-m-d from Mantra or eligible Morpho draft
 */
export const proposeOemSubscriptionExpiryFromDraft = (draft, sessionOem = null) => {
    if (!draft || typeof draft !== 'object') {
        return null;
    }

    const oem = typeof draft.oem === 'string' ? draft.oem : sessionOem;
    if (oem === 'morpho') {
        return proposeMorphoSubscriptionExpiryFromDraft({ ...draft, oem: 'morpho' });
    }

    if (oem === 'startek') {
        return proposeStartekSubscriptionExpiryFromDraft({
            ...draft,
            oem: 'startek',
        });
    }

    if (oem === 'mantra' || oem == null) {
        return proposeRdSubscriptionExpiryFromMantraDraft({
            ...draft,
            oem: 'mantra',
        });
    }

    return null;
};

/**
 * Startek desk-live drafts store RD validity on `rd_expiry_date` (and `fields.validity_date`).
 *
 * @param {Record<string, unknown>|null|undefined} draft
 * @returns {string|null}
 */
export const proposeStartekSubscriptionExpiryFromDraft = (draft) => {
    if (!draft || typeof draft !== 'object') {
        return null;
    }

    const oem = typeof draft.oem === 'string' ? draft.oem : null;
    if (oem !== 'startek') {
        return null;
    }

    const renewedValidity = draft.service_reference_source === 'acpl_oem_reference'
        && typeof draft.new_validity_date === 'string'
        ? draft.new_validity_date
        : null;
    const topLevel = typeof draft.rd_expiry_date === 'string' ? draft.rd_expiry_date : null;
    const fields = draft.fields;
    const fromFields = fields && typeof fields === 'object' && typeof fields.validity_date === 'string'
        ? fields.validity_date
        : null;

    return normalizeRdSubscriptionExpiryYmd(renewedValidity ?? topLevel ?? fromFields);
};