import * as bootstrap from 'bootstrap';
import {
    INTAKE_CREATE_MISSING_ORDER_ERROR,
    intakeCreateNetworkErrorMessage,
    parseIntakeJsonResponse,
    resolveIntakeCreateErrorMessage,
} from './intake-create-errors';
import { csrfToken } from './workspace/http';

export const formatIntakePreviewValue = (value) => {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    if (Array.isArray(value)) {
        return value.join(', ');
    }

    if (typeof value === 'object') {
        return JSON.stringify(value);
    }

    return String(value);
};

export const LEGACY_UNPAID_IMPORT_WARNING = 'Payment Failed / Unpaid — Do not assign Ref. No. until payment is received';

const UNPAID_PAYMENT_VALUES = new Set(['unpaid', 'not paid', 'not_paid']);

export const legacyPaymentBlocksPaidImport = (preview) => {
    if (!preview || typeof preview !== 'object') {
        return false;
    }

    if (preview.blocks_paid_legacy_import === true) {
        return true;
    }

    const tone = preview.payment_status_presentation?.tone;

    if (tone === 'failed' || tone === 'unpaid') {
        return true;
    }

    return UNPAID_PAYMENT_VALUES.has(String(preview.payment_status ?? '').trim().toLowerCase());
};

export const isLegacyOneClickEligible = (intake) => (
    Boolean(
        intake?.requires_confirmation
        && intake?.legacy_preview
        && intake?.legacy_preview_complete === true
        && !legacyPaymentBlocksPaidImport(intake.legacy_preview),
    )
);

export const resolveIntakeOutcome = (intake) => {
    if (intake?.classification === 'new_contact') {
        return 'new_contact';
    }

    if (intake?.requires_confirmation && intake?.legacy_preview) {
        if (isLegacyOneClickEligible(intake)) {
            return 'legacy_confirm';
        }

        return 'legacy_preview';
    }

    return 'matches';
};

const previewField = (label, value) => (
    value === null || value === undefined || value === ''
        ? []
        : [[label, value]]
);

const formatPreviewDisplayValue = (value) => {
    if (value === null || value === undefined || value === '') {
        return '—';
    }

    return String(value).replace(/\n/g, '<br>');
};

const PAYMENT_STATUS_ICONS = {
    check: '✓',
    clock: '⏱',
    x: '✕',
    dash: '—',
    question: '?',
};

export const renderLegacyPaymentStatusHtml = (presentation) => {
    if (!presentation || typeof presentation !== 'object') {
        return '—';
    }

    const tone = presentation.tone ?? 'unknown';
    const label = presentation.label ?? 'STATUS UNKNOWN';
    const icon = PAYMENT_STATUS_ICONS[presentation.icon] ?? PAYMENT_STATUS_ICONS.question;
    const prominent = tone === 'failed' || tone === 'unpaid' ? ' dashboard-payment-status--alert' : '';

    return `
        <span class="dashboard-payment-status dashboard-payment-status--${tone}${prominent}" role="status">
            <span class="dashboard-payment-status__icon" aria-hidden="true">${icon}</span>
            <span class="dashboard-payment-status__label">${label}</span>
        </span>
    `.trim();
};

const escapePreviewHtml = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

export const renderOrderTypeBadgeHtml = (preview = {}) => {
    const kind = preview.order_type === 'hardware' ? 'hardware' : 'service';
    const label = preview.order_type_label
        || (kind === 'hardware' ? 'Hardware Order' : 'Service Order');

    if (!preview.order_type && !preview.order_type_label) {
        return '';
    }

    return `<span class="dashboard-order-type dashboard-order-type--${kind}" data-legacy-order-type="${kind}">${escapePreviewHtml(label)}</span>`;
};

export const formatPreviewFieldValue = (label, value, preview = {}) => {
    if (label === 'Order type') {
        return renderOrderTypeBadgeHtml(preview);
    }

    if (label === 'Payment status') {
        if (preview.payment_status_presentation) {
            return renderLegacyPaymentStatusHtml(preview.payment_status_presentation);
        }

        if (value === null || value === undefined || value === '') {
            return renderLegacyPaymentStatusHtml({
                label: 'STATUS UNKNOWN',
                tone: 'unknown',
                icon: 'question',
            });
        }

        return formatPreviewDisplayValue(value);
    }

    return formatPreviewDisplayValue(value);
};

const legacyPreviewCustomerOrderIdField = (preview = {}) => {
    const customerOrderId = preview.customer_order_id;
    const orderId = preview.order_id;

    if (! customerOrderId || ! orderId) {
        return [];
    }

    if (String(customerOrderId).toLowerCase() === String(orderId).toLowerCase()) {
        return [];
    }

    return [['Customer Order ID', customerOrderId]];
};

export const buildLegacyPreviewSections = (preview = {}) => {
    const sections = [
        {
            title: 'Order',
            fields: [
                ...(preview.order_type_label || preview.order_type
                    ? [['Order type', preview.order_type_label ?? preview.order_type]]
                    : []),
                ['Order ID', preview.order_id],
                ...legacyPreviewCustomerOrderIdField(preview),
                ['Order date', preview.legacy_order_date],
                ['Status', preview.legacy_order_status],
                ...previewField('Order year', preview.purchase_year),
            ],
        },
        {
            title: 'Customer',
            fields: [
                ['Customer name', preview.customer_name],
                ['Mobile', preview.mobile],
                ...previewField('Email', preview.email),
            ],
        },
        {
            title: 'Delivery Address',
            fields: preview.delivery_address_display
                ? [['Delivery Address', preview.delivery_address_display]]
                : [],
        },
        {
            title: 'Product / Hardware',
            fields: [
                ['Product / model', preview.product_model],
                ...previewField('Serial number', preview.serial_number),
                ...previewField('Variant', preview.product_variant),
                ...previewField('SKU', preview.product_sku),
            ],
        },
        {
            title: 'Payment',
            fields: [
                ...(preview.payment_status || preview.payment_method || preview.payment_amount || preview.payment_amount_display
                    ? [['Payment status', preview.payment_status ?? null, preview]]
                    : []),
                ...previewField('Payment method', preview.payment_method),
                ...previewField('Cashfree Order ID', preview.cashfree_order_id),
                ...previewField('Amount paid', preview.payment_amount_display ?? preview.payment_amount),
            ],
        },
        {
            title: 'Invoice',
            fields: [
                ...previewField('Invoice number', preview.invoice_number),
                ...previewField('Invoice date', preview.invoice_date),
            ],
        },
        {
            title: 'Shipment',
            fields: [
                ...previewField('Shipment status', preview.shipment_status),
                ...previewField('AWB / tracking', preview.awb),
            ],
        },
    ];

    return sections.filter((section) => section.fields.length > 0);
};

export const buildLegacyPreviewSummaryHtml = (preview) => {
    const sections = buildLegacyPreviewSections(preview);
    const warning = legacyPaymentBlocksPaidImport(preview)
        ? `<div class="alert alert-danger dashboard-legacy-payment-warning py-2 small mb-2" role="alert" data-legacy-payment-warning>${LEGACY_UNPAID_IMPORT_WARNING}</div>`
        : '';

    return warning + sections.map((section) => `
        <div class="dashboard-legacy-preview-card__section mb-2">
            <div class="dashboard-legacy-preview-card__section-title small text-muted text-uppercase mb-1">${section.title}</div>
            <dl class="dashboard-legacy-preview-card__fields mb-0">
                ${section.fields.map(([label, value]) => `
                    <dt>${label}</dt>
                    <dd class="dashboard-legacy-preview-card__value">${formatPreviewFieldValue(label, value, preview)}</dd>
                `).join('')}
            </dl>
        </div>
    `).join('');
};

const parseJsonResponse = parseIntakeJsonResponse;

let listenersWired = false;
let pendingLegacyConfirm = null;
let legacyConfirmContext = {};

const getLegacyConfirmModal = () => document.getElementById('legacySearchConfirmModal');

const createLegacyServiceRequest = async (
    intake,
    legacyConfirmModal,
    {
        source,
        notes = '',
        highPriority = false,
        submitButton = null,
    } = {},
) => {
    if (submitButton?.disabled) {
        return null;
    }

    if (legacyPaymentBlocksPaidImport(intake?.legacy_preview)) {
        legacyConfirmContext.showToast?.(LEGACY_UNPAID_IMPORT_WARNING, 'danger');

        return null;
    }

    const createUrl = intake?.create_url ?? '/service-requests/quick';
    const preview = intake?.legacy_preview ?? {};
    const parsedQuery = intake?.parsed_query ?? {};
    const legacyConfirmError = legacyConfirmModal?.querySelector('#legacy_search_confirm_error');

    if (!source) {
        legacyConfirmContext.showToast?.('Select a source before continuing.', 'danger');

        return null;
    }

    if (!preview.order_id) {
        legacyConfirmContext.showToast?.(INTAKE_CREATE_MISSING_ORDER_ERROR, 'danger');

        return null;
    }

    const originalButtonHtml = submitButton?.innerHTML ?? 'Create Service Request';

    if (submitButton) {
        submitButton.disabled = true;
        submitButton.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status" aria-hidden="true"></span>Creating…';
    }

    if (legacyConfirmError) {
        legacyConfirmError.textContent = '';
        legacyConfirmError.classList.add('d-none');
    }

    try {
        const body = new FormData();
        body.append('action', 'legacy_import');
        body.append('legacy_order_id', preview.order_id);
        body.append('source', source);
        body.append('notes', notes.trim());

        if (highPriority) {
            body.append('high_priority', '1');
        }

        if (parsedQuery.phone) {
            body.append('phone', parsedQuery.phone);
        }

        const response = await fetch(createUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
                'X-Requested-With': 'XMLHttpRequest',
            },
            body,
        });

        const data = await parseJsonResponse(response);

        if (data === null) {
            legacyConfirmContext.showToast?.(resolveIntakeCreateErrorMessage(response, null), 'danger');

            return null;
        }

        if (!response.ok) {
            const message = resolveIntakeCreateErrorMessage(response, data);

            if (legacyConfirmError) {
                legacyConfirmError.textContent = message;
                legacyConfirmError.classList.remove('d-none');
            }

            legacyConfirmContext.showToast?.(message, 'danger');

            return null;
        }

        legacyConfirmContext.showToast?.(data.message ?? `Service Case ${data.display_reference} created`);

        return data;
    } catch {
        legacyConfirmContext.showToast?.(intakeCreateNetworkErrorMessage(), 'danger');

        return null;
    } finally {
        if (submitButton) {
            submitButton.disabled = false;
            submitButton.innerHTML = originalButtonHtml;
        }
    }
};

const wireLegacySearchConfirmListeners = () => {
    if (listenersWired) {
        return;
    }

    listenersWired = true;

    document.addEventListener('click', async (event) => {
        const submitButton = event.target.closest('[data-legacy-search-confirm-submit]');

        if (!submitButton || !pendingLegacyConfirm) {
            return;
        }

        const legacyConfirmModal = getLegacyConfirmModal();
        const legacyConfirmError = legacyConfirmModal?.querySelector('#legacy_search_confirm_error');
        const source = legacyConfirmModal?.querySelector('#legacy_search_confirm_source')?.value ?? '';
        const notes = legacyConfirmModal?.querySelector('#legacy_search_confirm_notes')?.value?.trim() ?? '';

        if (!notes) {
            if (legacyConfirmError) {
                legacyConfirmError.textContent = 'Comment / issue description is required.';
                legacyConfirmError.classList.remove('d-none');
            }

            return;
        }

        if (!source) {
            if (legacyConfirmError) {
                legacyConfirmError.textContent = 'Select a source before continuing.';
                legacyConfirmError.classList.remove('d-none');
            }

            return;
        }

        const highPriority = legacyConfirmModal?.querySelector('#legacy_search_confirm_high_priority')?.checked ?? false;

        const data = await createLegacyServiceRequest(
            pendingLegacyConfirm.intake,
            legacyConfirmModal,
            {
                source,
                notes,
                highPriority,
                submitButton,
            },
        );

        if (!data) {
            return;
        }

        const confirmContext = pendingLegacyConfirm;
        bootstrap.Modal.getInstance(legacyConfirmModal)?.hide();
        pendingLegacyConfirm = null;

        if (confirmContext.onSuccess) {
            await confirmContext.onSuccess(data);

            return;
        }

        await legacyConfirmContext.onLegacyCreateSuccess?.(data, confirmContext);
    });

    document.addEventListener('hidden.bs.modal', (event) => {
        if (event.target?.id !== 'legacySearchConfirmModal') {
            return;
        }

        if (pendingLegacyConfirm?.onCancel) {
            pendingLegacyConfirm.onCancel();
        }

        pendingLegacyConfirm = null;
    });
};

export const initLegacySearchConfirmModal = ({
    showToast = null,
    onLegacyCreateSuccess = null,
} = {}) => {
    legacyConfirmContext = {
        showToast: showToast ?? legacyConfirmContext.showToast,
        onLegacyCreateSuccess: onLegacyCreateSuccess ?? legacyConfirmContext.onLegacyCreateSuccess,
    };

    wireLegacySearchConfirmListeners();
};

export const openLegacySearchConfirmModal = (intake, query = '', callbacks = {}) => {
    if (legacyPaymentBlocksPaidImport(intake?.legacy_preview)) {
        legacyConfirmContext.showToast?.(LEGACY_UNPAID_IMPORT_WARNING, 'danger');

        return false;
    }

    const legacyConfirmModal = document.getElementById('legacySearchConfirmModal');

    if (!legacyConfirmModal) {
        legacyConfirmContext.showToast?.('Unable to open confirmation dialog.', 'danger');

        return false;
    }

    pendingLegacyConfirm = {
        intake,
        query,
        onSuccess: callbacks.onSuccess ?? null,
        onCancel: callbacks.onCancel ?? null,
    };

    const sourceSelect = legacyConfirmModal.querySelector('#legacy_search_confirm_source');
    const notesField = legacyConfirmModal.querySelector('#legacy_search_confirm_notes');
    const highPriorityField = legacyConfirmModal.querySelector('#legacy_search_confirm_high_priority');
    const legacyConfirmError = legacyConfirmModal.querySelector('#legacy_search_confirm_error');

    if (sourceSelect) {
        sourceSelect.value = intake?.default_source ?? '';
    }

    if (notesField) {
        notesField.value = '';
    }

    if (highPriorityField) {
        highPriorityField.checked = false;
    }

    if (legacyConfirmError) {
        legacyConfirmError.textContent = '';
        legacyConfirmError.classList.add('d-none');
    }

    const setLegacyConfirmField = (selector, value) => {
        const field = legacyConfirmModal.querySelector(selector);

        if (field) {
            field.textContent = formatIntakePreviewValue(value);
        }
    };

    const preview = intake?.legacy_preview ?? {};
    setLegacyConfirmField('[data-legacy-confirm-order-id]', preview.order_id);
    setLegacyConfirmField('[data-legacy-confirm-customer-name]', preview.customer_name);
    setLegacyConfirmField('[data-legacy-confirm-mobile]', preview.mobile);
    setLegacyConfirmField('[data-legacy-confirm-email]', preview.email);
    setLegacyConfirmField('[data-legacy-confirm-product-model]', preview.product_model);
    setLegacyConfirmField('[data-legacy-confirm-serial-number]', preview.serial_number);

    bootstrap.Modal.getOrCreateInstance(legacyConfirmModal).show();

    return true;
};
