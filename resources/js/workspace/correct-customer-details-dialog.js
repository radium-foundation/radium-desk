import {
    animateDialogStep,
    buildFieldChanges,
    correctionDialogChangeOptions,
    initChangeDetection,
    initReasonCounter,
    renderReviewCards,
    renderReviewVerificationSource,
} from './c360-dialog';

const GSTIN_FORMAT = /^[0-9]{2}[A-Z]{5}[0-9]{4}[A-Z][1-9A-Z]Z[0-9A-Z]$/;
const GSTIN_ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ';
const GST_STATE_CODES = new Set([
    '01', '02', '03', '04', '05', '06', '07', '08', '09', '10',
    '11', '12', '13', '14', '15', '16', '17', '18', '19', '20',
    '21', '22', '23', '24', '26', '27', '29', '30', '31', '32',
    '33', '34', '35', '36', '37', '38', '97', '99',
]);

const FIELD_DEFINITIONS = [
    {
        key: 'customer_name',
        label: 'Customer Name',
        inputName: 'customer_name',
        originalDatasetKey: 'originalCustomerName',
    },
    {
        key: 'customer_phone',
        label: 'Mobile Number',
        inputName: 'customer_phone',
        originalDatasetKey: 'originalCustomerPhone',
    },
    {
        key: 'customer_email',
        label: 'Email Address',
        inputName: 'customer_email',
        originalDatasetKey: 'originalCustomerEmail',
    },
    {
        key: 'buyer_gstin',
        label: 'Customer GSTIN',
        inputName: 'buyer_gstin',
        originalDatasetKey: 'originalBuyerGstin',
    },
];

export const normalizeGstin = (value) => String(value ?? '').toUpperCase().replace(/\s+/g, '');

const hasRecognizedStateCode = (code) => GST_STATE_CODES.has(code);

const hasValidChecksum = (gstin) => {
    if (gstin.length !== 15) {
        return false;
    }

    let sum = 0;
    let weight = 1;

    for (let index = 0; index < 14; index += 1) {
        const code = GSTIN_ALPHABET.indexOf(gstin[index]);
        if (code < 0) {
            return false;
        }

        const product = weight * code;
        sum += Math.floor(product / 36) + (product % 36);
        weight = weight === 1 ? 2 : 1;
    }

    const checkIndex = (36 - (sum % 36)) % 36;

    return gstin[14] === GSTIN_ALPHABET[checkIndex];
};

export const validateGstinStrict = (value) => {
    const normalized = normalizeGstin(value);

    if (normalized === '') {
        return {
            valid: true,
            empty: true,
            normalized,
            message: 'B2C — no GSTIN',
        };
    }

    if (normalized.length !== 15) {
        return {
            valid: false,
            empty: false,
            normalized,
            message: `Enter 15 characters (${normalized.length}/15)`,
        };
    }

    if (!GSTIN_FORMAT.test(normalized) || !hasRecognizedStateCode(normalized.slice(0, 2))) {
        return {
            valid: false,
            empty: false,
            normalized,
            message: 'Invalid GSTIN format',
        };
    }

    if (!hasValidChecksum(normalized)) {
        return {
            valid: false,
            empty: false,
            normalized,
            message: 'Invalid GSTIN check digit',
        };
    }

    const stateCode = normalized.slice(0, 2);

    return {
        valid: true,
        empty: false,
        normalized,
        stateCode,
        message: `Valid 15-char GSTIN (State ${stateCode})`,
    };
};

const displayGstinValue = (value) => (
    value === null || value === undefined || String(value).trim() === ''
        ? 'Empty (B2C)'
        : String(value)
);

const presentChanges = (changes) => changes.map((change) => {
    if (change.label !== 'Customer GSTIN') {
        return change;
    }

    return {
        ...change,
        current: displayGstinValue(change.current),
        next: displayGstinValue(change.next),
    };
});

const gstinBlocksReview = (form) => {
    const input = form.querySelector('[data-buyer-gstin-input]');
    if (!(input instanceof HTMLInputElement)) {
        return false;
    }

    const normalized = normalizeGstin(input.value);

    return normalized !== '' && !validateGstinStrict(normalized).valid;
};

const renderGstinStatus = (form) => {
    const input = form.querySelector('[data-buyer-gstin-input]');
    const status = form.querySelector('[data-buyer-gstin-status]');
    if (!(input instanceof HTMLInputElement) || !(status instanceof HTMLElement)) {
        return;
    }

    const result = validateGstinStrict(input.value);
    status.textContent = result.message;
    status.classList.toggle('text-success', result.valid && !result.empty);
    status.classList.toggle('text-danger', !result.valid);
    status.classList.toggle('text-muted', Boolean(result.valid && result.empty));
};

const applyGstinReviewGate = (form, reviewButton, hasChanges) => {
    if (!(reviewButton instanceof HTMLButtonElement)) {
        return;
    }

    if (!hasChanges || gstinBlocksReview(form)) {
        reviewButton.disabled = true;
    }
};

const renderReviewReason = (form) => {
    const reasonSection = form.querySelector('[data-correct-customer-details-review-reason]');
    const reasonText = form.querySelector('[data-correct-customer-details-review-reason-text]');
    const reasonInput = form.querySelector('[name="reason"]');

    if (!(reasonSection instanceof HTMLElement) || !(reasonText instanceof HTMLElement)) {
        return;
    }

    const reason = reasonInput instanceof HTMLTextAreaElement
        ? reasonInput.value.trim()
        : '';

    if (reason === '') {
        reasonSection.classList.add('d-none');
        reasonText.textContent = '';
        return;
    }

    reasonSection.classList.remove('d-none');
    reasonText.textContent = reason;
};

const setStep = (form, step) => {
    const editStep = form.querySelector('[data-correct-customer-details-step="edit"]');
    const reviewStep = form.querySelector('[data-correct-customer-details-step="review"]');
    const reviewButton = form.querySelector('[data-correct-customer-details-review]');
    const backButton = form.querySelector('[data-correct-customer-details-back]');
    const confirmButton = form.querySelector('[data-correct-customer-details-confirm]');
    const noChangesAlert = form.querySelector('[data-correct-customer-details-no-changes]');
    const reviewList = form.querySelector('[data-correct-customer-details-review-list]');

    const isReview = step === 'review';
    const changes = presentChanges(buildFieldChanges(form, FIELD_DEFINITIONS));
    const activeStep = isReview ? reviewStep : editStep;

    editStep?.classList.toggle('d-none', isReview);
    reviewStep?.classList.toggle('d-none', !isReview);
    reviewButton?.classList.toggle('d-none', isReview);
    backButton?.classList.toggle('d-none', !isReview);
    confirmButton?.classList.toggle('d-none', !isReview || changes.length === 0);
    noChangesAlert?.classList.toggle('d-none', changes.length > 0);

    if (isReview) {
        renderReviewCards(reviewList, changes);
        renderReviewReason(form);
        renderReviewVerificationSource(form, {
            sectionSelector: '[data-correct-customer-details-review-source]',
            textSelector: '[data-correct-customer-details-review-source-text]',
        });
    }

    animateDialogStep(activeStep);
};

const bindGstinField = (form) => {
    const input = form.querySelector('[data-buyer-gstin-input]');
    const clear = form.querySelector('[data-buyer-gstin-clear]');
    if (!(input instanceof HTMLInputElement)) {
        return;
    }

    input.addEventListener('input', () => {
        const normalized = normalizeGstin(input.value).slice(0, 15);
        if (input.value !== normalized) {
            input.value = normalized;
        }

        if (normalized !== '' && clear instanceof HTMLInputElement && clear.checked) {
            clear.checked = false;
        }

        renderGstinStatus(form);
    });

    clear?.addEventListener('change', () => {
        if (!(clear instanceof HTMLInputElement) || !clear.checked) {
            renderGstinStatus(form);
            return;
        }

        input.value = '';
        input.dispatchEvent(new Event('input', { bubbles: true }));
    });

    renderGstinStatus(form);
};

const focusGstinInput = (form) => {
    const queryFocus = typeof window !== 'undefined'
        ? new URLSearchParams(window.location.search).get('focus')
        : null;
    if (form.dataset.focus !== 'gstin' && queryFocus !== 'gstin') {
        return;
    }

    const input = form.querySelector('[data-buyer-gstin-input]');
    if (!(input instanceof HTMLInputElement)) {
        return;
    }

    input.focus();
    input.select();
};

export const initCorrectCustomerDetailsDialog = (root) => {
    const form = root?.querySelector('[data-correct-customer-details-dialog]');

    if (!form) {
        return;
    }

    const reviewButton = form.querySelector('[data-correct-customer-details-review]');
    const backButton = form.querySelector('[data-correct-customer-details-back]');

    initReasonCounter(form);
    bindGstinField(form);

    initChangeDetection(form, {
        fieldDefinitions: FIELD_DEFINITIONS,
        reviewButton,
        ...correctionDialogChangeOptions,
        onChangesUpdate: (_changes, hasChanges) => {
            applyGstinReviewGate(form, reviewButton, hasChanges);
        },
    });

    reviewButton?.addEventListener('click', () => {
        if (gstinBlocksReview(form)) {
            renderGstinStatus(form);
            return;
        }

        if (!form.reportValidity()) {
            return;
        }

        setStep(form, 'review');
    });

    backButton?.addEventListener('click', () => {
        setStep(form, 'edit');
    });

    focusGstinInput(form);
};
