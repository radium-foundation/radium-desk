import * as bootstrap from 'bootstrap';
import { initCorrectCustomerDetailsDialog } from './workspace/correct-customer-details-dialog';
import { WORKSPACE_LOADING_HTML } from './workspace/busy-state';
import { setActiveWorkspaceContext } from './workspace/context';
import { initWorkspaceDialogShell } from './workspace/dialog-shell';
import { refreshHardwareWorkspacePreservingOperatorState } from './hardware-dashboard-async';
import { clearHardwarePageCache } from './hardware-dashboard-page-cache';
import { csrfToken, workspaceFetch, workspaceFetchHeaders } from './workspace/http';

export const SERIAL_ALLOCATE_MESSAGES = {
    mixedBranch: 'Selected serials belong to different branches. Use serials from one branch only.',
    duplicate: 'This serial is already selected.',
    incomplete: 'Select all required serials before allocating.',
    wrongProduct: 'This serial cannot be allocated to this product.',
    noEligible: 'No eligible serials are currently available for this product.',
    lineFull: 'This line already has the required number of serials.',
};

const modalHost = () => document.querySelector('[data-workspace-modal-host]');
const modalContent = () => document.querySelector('[data-workspace-modal-content]');

const ACTION_FAILURE_MESSAGE = 'This hardware action could not be completed.';

const showError = (root, message) => {
    if (!root) {
        return;
    }

    let alert = root.querySelector('[data-hardware-action-error]');
    if (!alert) {
        alert = document.createElement('div');
        alert.className = 'alert alert-danger py-2 px-3 small mb-3';
        alert.setAttribute('data-hardware-action-error', 'true');
        alert.setAttribute('role', 'alert');
        const body = root.querySelector('.c360-dialog-body');
        (body ?? root).prepend(alert);
    }

    alert.textContent = message;
};

const actionErrorMessage = (payload) => (
    payload?.message
    ?? payload?.errors?.[Object.keys(payload?.errors ?? {})[0]]?.[0]
    ?? ACTION_FAILURE_MESSAGE
);

const escapeHtml = (value) => String(value)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const displayBranch = (code) => {
    const upper = String(code || '').toUpperCase();
    if (upper === 'DELHI-RETAIL' || upper === 'DELHI') {
        return 'Delhi';
    }
    if (upper === 'MUMBAI') {
        return 'Mumbai';
    }

    return code || '';
};

const serialValue = (serial) => String(serial?.serial_number ?? serial?.serial ?? serial ?? '').trim();

const normalizeSerial = (value) => String(value || '').trim().toUpperCase();

const parseSerialList = (value) => {
    if (!value) {
        return [];
    }

    return String(value)
        .split(/[\s,;]+/)
        .map(normalizeSerial)
        .filter(Boolean)
        .filter((serial, index, list) => list.indexOf(serial) === index);
};

const collectPickers = (root) => Array.from(root.querySelectorAll('[data-hardware-serial-picker]')).map((el) => ({
    el,
    itemId: el.dataset.itemId,
    qty: Number(el.dataset.qty || '0'),
    searchUrl: el.dataset.searchUrl,
    query: el.querySelector('[data-hardware-serial-query]'),
    results: el.querySelector('[data-hardware-serial-results]'),
    selected: el.querySelector('[data-hardware-serial-selected]'),
    count: el.querySelector('[data-hardware-serial-count]'),
    lineError: el.querySelector('[data-hardware-serial-line-error]'),
    chosen: [],
    timer: null,
}));

const setLineError = (picker, message) => {
    if (!picker.lineError) {
        return;
    }

    picker.lineError.textContent = message || '';
    picker.lineError.classList.toggle('d-none', !message);
};

const setFormError = (root, message) => {
    const el = root.querySelector('[data-hardware-serial-client-error]');
    if (!el) {
        return;
    }

    el.textContent = message || '';
    el.classList.toggle('d-none', !message);
};

const uniqueBranches = (pickers) => {
    const codes = {};
    pickers.forEach((picker) => {
        picker.chosen.forEach((row) => {
            if (row.branch_code) {
                codes[row.branch_code] = true;
            }
        });
    });

    return Object.keys(codes);
};

const allChosen = (pickers) => pickers.flatMap((picker) => picker.chosen);

const selectionComplete = (pickers) => pickers.length > 0 && pickers.every((picker) => picker.chosen.length === picker.qty);

const isDuplicate = (pickers, serialNumber, exceptPicker = null) => {
    const needle = serialNumber.toUpperCase();

    return pickers.some((picker) => {
        if (exceptPicker && picker === exceptPicker) {
            return false;
        }

        return picker.chosen.some((row) => row.serial_number.toUpperCase() === needle);
    });
};

const renderSelected = (picker) => {
    if (!picker.selected) {
        return;
    }

    picker.selected.replaceChildren();
    picker.chosen.forEach((row) => {
        const item = document.createElement('li');
        item.className = 'd-flex justify-content-between align-items-center gap-2 mb-1';
        const branch = displayBranch(row.branch_code);
        item.innerHTML = `<span>✓ ${escapeHtml(row.serial_number)}${branch ? ` · ${escapeHtml(branch)}` : ''}</span>`
            + `<input type="hidden" name="serials[${escapeHtml(picker.itemId)}][]" value="${escapeHtml(row.serial_number)}">`;
        const remove = document.createElement('button');
        remove.type = 'button';
        remove.className = 'btn btn-sm btn-link p-0';
        remove.setAttribute('data-hardware-serial-remove', row.serial_number);
        remove.textContent = 'Remove';
        remove.addEventListener('click', () => {
            picker.chosen = picker.chosen.filter((entry) => entry.serial_number !== row.serial_number);
            renderSelected(picker);
            picker.lastResults?.length && renderResults(picker, picker.lastResults);
            updateAllocateState(picker.root, picker.pickers);
        });
        item.append(remove);
        picker.selected.append(item);
    });

    if (picker.count) {
        picker.count.textContent = `Serials allocated: ${picker.chosen.length} / ${picker.qty}`;
    }
};

const renderResults = (picker, serials) => {
    picker.lastResults = serials;
    picker.results.replaceChildren();
    if (!serials.length) {
        picker.results.textContent = SERIAL_ALLOCATE_MESSAGES.noEligible;
        return;
    }

    serials.forEach((serial) => {
        const value = serialValue(serial);
        if (!value) {
            return;
        }

        const selected = picker.chosen.some((item) => item.serial_number === value);
        const button = document.createElement('button');
        button.type = 'button';
        button.className = 'btn btn-sm btn-outline-secondary me-1 mb-1';
        button.textContent = value;
        if (selected) {
            button.classList.add('active');
        }
        button.addEventListener('click', () => {
            chooseSerial(picker, {
                serial_number: value,
                branch_code: serial.branch_code || '',
            });
        });
        picker.results.append(button);
    });
};

const chooseSerial = (picker, row) => {
    const pickers = picker.pickers;
    const root = picker.root;
    setLineError(picker, '');

    const alreadyHere = picker.chosen.some((item) => item.serial_number === row.serial_number);
    if (alreadyHere) {
        picker.chosen = picker.chosen.filter((item) => item.serial_number !== row.serial_number);
        renderSelected(picker);
        picker.lastResults?.length && renderResults(picker, picker.lastResults);
        updateAllocateState(root, pickers);
        return;
    }

    if (isDuplicate(pickers, row.serial_number)) {
        setLineError(picker, SERIAL_ALLOCATE_MESSAGES.duplicate);
        setFormError(root, SERIAL_ALLOCATE_MESSAGES.duplicate);
        return;
    }

    if (picker.chosen.length >= picker.qty) {
        setLineError(picker, SERIAL_ALLOCATE_MESSAGES.lineFull);
        return;
    }

    const prospective = pickers.flatMap((entry) => (
        entry === picker ? entry.chosen.concat([row]) : entry.chosen
    ));
    const nextBranches = {};
    prospective.forEach((item) => {
        if (item.branch_code) {
            nextBranches[item.branch_code] = true;
        }
    });
    if (Object.keys(nextBranches).length > 1) {
        setLineError(picker, SERIAL_ALLOCATE_MESSAGES.mixedBranch);
        setFormError(root, SERIAL_ALLOCATE_MESSAGES.mixedBranch);
        return;
    }

    picker.chosen.push(row);
    renderSelected(picker);
    picker.lastResults?.length && renderResults(picker, picker.lastResults);
    updateAllocateState(root, pickers);
};

const updateAllocateState = (root, pickers) => {
    const form = root.matches?.('form') ? root : root.querySelector('#hardware-action-serial-form');
    const submit = form?.querySelector('[data-hardware-action-submit]');
    const branches = uniqueBranches(pickers);
    const mixed = branches.length > 1;
    const complete = selectionComplete(pickers) && !mixed;
    const selectedCount = allChosen(pickers).length;
    const required = pickers.reduce((sum, picker) => sum + picker.qty, 0);

    if (mixed) {
        setFormError(root, SERIAL_ALLOCATE_MESSAGES.mixedBranch);
    } else {
        const current = root.querySelector('[data-hardware-serial-client-error]');
        if (current && (current.textContent === SERIAL_ALLOCATE_MESSAGES.mixedBranch
            || current.textContent === SERIAL_ALLOCATE_MESSAGES.duplicate
            || current.textContent === SERIAL_ALLOCATE_MESSAGES.incomplete)) {
            setFormError(root, '');
        }
    }

    const totals = root.querySelector('[data-hardware-serial-totals]');
    if (totals) {
        totals.textContent = `Total required: ${required} · Total selected: ${selectedCount}`;
    }

    const branchEl = root.querySelector('[data-hardware-serial-branch]');
    if (branchEl) {
        branchEl.textContent = branches.length === 1
            ? `Branch: ${displayBranch(branches[0])}`
            : 'Branch: Derived from selected serials';
    }

    if (!submit || form?.dataset.hardwareSubmitting === '1') {
        return;
    }

    const idle = submit.getAttribute('data-hardware-serial-submit-idle') || submit.textContent;
    submit.textContent = idle;
    if (complete) {
        submit.removeAttribute('disabled');
    } else {
        submit.setAttribute('disabled', 'disabled');
    }
};

const searchPicker = async (picker, { autoSelect = false } = {}) => {
    const q = picker.query.value.trim();
    const tokens = parseSerialList(q);
    if (tokens.length === 0 && q.length < 2) {
        picker.results.textContent = '';
        return;
    }
    if (tokens.length === 1 && q.length < 2) {
        picker.results.textContent = '';
        return;
    }

    const url = new URL(picker.searchUrl, window.location.origin);
    url.searchParams.set('commerce_order_item_id', picker.itemId);
    url.searchParams.set('q', q);

    try {
        const response = await workspaceFetch(url.toString(), {
            headers: workspaceFetchHeaders('application/json'),
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok) {
            const errors = payload.errors || {};
            picker.results.textContent = (errors.q || errors.serials || errors.branch || [payload.message || SERIAL_ALLOCATE_MESSAGES.wrongProduct])[0];
            return;
        }

        const serials = payload.serials ?? [];
        renderResults(picker, serials);

        if (autoSelect || tokens.length > 1) {
            const byNumber = {};
            serials.forEach((serial) => {
                const value = normalizeSerial(serialValue(serial));
                if (value !== '') {
                    byNumber[value] = serial;
                }
            });

            tokens.forEach((token) => {
                const match = byNumber[token];
                if (!match) {
                    return;
                }

                chooseSerial(picker, {
                    serial_number: serialValue(match),
                    branch_code: match.branch_code || '',
                });
            });

            if (tokens.length > 1) {
                picker.query.value = '';
            }
        }
    } catch {
        picker.results.textContent = 'Search failed.';
    }
};

let activeSerialPickers = [];

const bindCourierChangeToggle = (root) => {
    root.querySelectorAll('[data-hardware-courier-change-toggle]').forEach((button) => {
        if (button.dataset.hardwareCourierToggleBound === '1') {
            return;
        }
        button.dataset.hardwareCourierToggleBound = '1';
        button.addEventListener('click', () => {
            const panelId = button.getAttribute('aria-controls');
            const panel = panelId ? root.querySelector(`#${panelId}`) : null;
            if (!panel) {
                return;
            }
            const expanded = button.getAttribute('aria-expanded') === 'true';
            button.setAttribute('aria-expanded', expanded ? 'false' : 'true');
            panel.classList.toggle('d-none', expanded);
            panel.hidden = expanded;
        });
    });
};

export const bindExternalCourierForm = (root) => {
    root.querySelectorAll('[data-hardware-external-courier-code]').forEach((select) => {
        if (select.dataset.hardwareExternalCourierBound === '1') {
            return;
        }
        select.dataset.hardwareExternalCourierBound = '1';
        const form = select.closest('form');
        const otherWrap = form?.querySelector('[data-hardware-external-other-wrap]');
        const otherInput = form?.querySelector('[data-hardware-external-other-wrap] input[name="courier_name"]');
        const sync = () => {
            const isOther = select.value === 'other';
            if (otherWrap) {
                otherWrap.classList.toggle('d-none', !isOther);
            }
            if (otherInput) {
                otherInput.required = isOther;
            }
        };
        select.addEventListener('change', sync);
        sync();
    });
};

export const bindHardwareActionForms = (root) => {
    bindSerialPickers(root);
    bindMeasuredParcelForms(root);
    bindCourierChangeToggle(root);
    bindExternalCourierForm(root);
    root.querySelectorAll('[data-hardware-action-form]').forEach((form) => {
        form.addEventListener('submit', (event) => {
            event.preventDefault();
            void submitForm(form);
        });
    });
};

export const bindMeasuredParcelForms = (root) => {
    root.querySelectorAll('[data-hardware-measured-parcel]').forEach((form) => {
        if (form.dataset.hardwareMeasuredBound === '1') {
            return;
        }
        form.dataset.hardwareMeasuredBound = '1';
        const onChange = () => updateMeasuredParcelState(form);
        form.querySelectorAll('input[type="number"]').forEach((input) => {
            input.addEventListener('input', onChange);
            input.addEventListener('change', onChange);
        });
        onChange();
    });
};

const measuredNumber = (form, selector) => {
    const raw = form.querySelector(selector)?.value ?? '';
    if (raw === '' || Number.isNaN(Number(raw))) {
        return null;
    }

    return Number(raw);
};

const updateMeasuredParcelState = (form) => {
    const divisor = Number(form.dataset.volumetricDivisor || '5000');
    const maxDim = Number(form.dataset.maxDimension || '200');
    const maxWeight = Number(form.dataset.maxWeight || '99.999');
    const length = measuredNumber(form, '[data-hardware-measured-length]');
    const breadth = measuredNumber(form, '[data-hardware-measured-breadth]');
    const height = measuredNumber(form, '[data-hardware-measured-height]');
    const weight = measuredNumber(form, '[data-hardware-measured-weight]');
    const dimsOk = [length, breadth, height].every((value) => value !== null && value > 0.5 && value <= maxDim);
    const weightOk = weight !== null && weight > 0 && weight <= maxWeight;
    const actual = form.querySelector('[data-hardware-measured-actual-display]');
    const volumetric = form.querySelector('[data-hardware-measured-volumetric-display]');
    if (actual) {
        actual.textContent = weightOk ? `${weight.toFixed(2)} kg` : '—';
    }
    if (volumetric) {
        volumetric.textContent = dimsOk
            ? `${((length * breadth * height) / divisor).toFixed(2)} kg`
            : '—';
    }
    form.querySelectorAll('[data-hardware-measured-submit]').forEach((submit) => {
        if (dimsOk && weightOk) {
            submit.removeAttribute('disabled');
        } else {
            submit.setAttribute('disabled', 'disabled');
        }
    });
};

export const bindSerialPickers = (root) => {
    const pickers = collectPickers(root);
    if (pickers.length === 0) {
        activeSerialPickers = [];
        return pickers;
    }

    pickers.forEach((picker) => {
        picker.root = root;
        picker.pickers = pickers;
        if (!picker.query || !picker.results || !picker.selected || !picker.itemId || !picker.searchUrl) {
            return;
        }

        picker.query.addEventListener('input', () => {
            window.clearTimeout(picker.timer);
            picker.timer = window.setTimeout(() => {
                void searchPicker(picker);
            }, 200);
        });
        picker.query.addEventListener('keydown', (event) => {
            if (event.key !== 'Enter' && event.key !== 'Tab') {
                return;
            }

            const tokens = parseSerialList(picker.query.value);
            if (tokens.length <= 1) {
                return;
            }

            event.preventDefault();
            window.clearTimeout(picker.timer);
            void searchPicker(picker, { autoSelect: true });
        });
        picker.query.addEventListener('paste', (event) => {
            const pasted = event.clipboardData?.getData('text') ?? '';
            const tokens = parseSerialList(pasted);
            if (tokens.length <= 1) {
                return;
            }

            event.preventDefault();
            picker.query.value = pasted;
            window.clearTimeout(picker.timer);
            void searchPicker(picker, { autoSelect: true });
        });
        renderSelected(picker);
    });

    activeSerialPickers = pickers;
    updateAllocateState(root, pickers);

    return pickers;
};

const closeModal = () => {
    const host = modalHost();
    const Modal = window.bootstrap?.Modal ?? bootstrap.Modal;
    if (!host || !Modal?.getOrCreateInstance) {
        return;
    }

    Modal.getOrCreateInstance(host).hide();
};

let showToast = () => {};

const handleSuccess = (payload) => {
    closeModal();

    if (payload.ok === true) {
        const workspace = document.querySelector('[data-hardware-workspace]');
        if (workspace) {
            clearHardwarePageCache(workspace);
        }
        void refreshHardwareWorkspacePreservingOperatorState(document);
    }

    if (payload.refresh_customer360 && payload.incident_id) {
        document.dispatchEvent(new CustomEvent('customer360:refresh', {
            detail: { incidentId: payload.incident_id },
        }));
    }

    if (payload.status) {
        showToast(payload.status);
    }

    const next = payload.next_action;
    const dialogUrl = payload.action_dialog_url;
    if (payload.mutating && dialogUrl && next && next !== 'Ready' && next !== 'View' && next !== 'Completed') {
        window.setTimeout(() => {
            void openDialog(dialogUrl);
        }, 350);
    }
};

const submitForm = async (form) => {
    const root = form.closest('[data-hardware-action-dialog-root]') ?? form;
    const submit = form.querySelector('[data-hardware-action-submit]');
    const isSerialForm = form.id === 'hardware-action-serial-form';
    const isShipAndLabelForm = form.id === 'hardware-action-ship-and-label-form';
    const isConfirmCourierForm = form.id === 'hardware-action-courier-confirm-form';
    const submitIdleLabel = submit?.textContent ?? '';

    if (form.dataset.hardwareSubmitting === '1') {
        return;
    }

    if (isSerialForm) {
        const host = form.querySelector('[data-hardware-serial-allocate]') ?? form;
        const pickers = activeSerialPickers;
        if (Array.isArray(pickers) && pickers.length) {
            const mixed = uniqueBranches(pickers).length > 1;
            if (!selectionComplete(pickers) || mixed) {
                setFormError(host, mixed ? SERIAL_ALLOCATE_MESSAGES.mixedBranch : SERIAL_ALLOCATE_MESSAGES.incomplete);
                updateAllocateState(host, pickers);
                return;
            }
        }
    }

    if (form.hasAttribute('data-hardware-measured-parcel')) {
        updateMeasuredParcelState(form);
        const measuredSubmit = form.querySelector('[data-hardware-measured-submit]');
        if (measuredSubmit?.hasAttribute('disabled')) {
            return;
        }
    }

    form.dataset.hardwareSubmitting = '1';
    submit?.setAttribute('disabled', 'disabled');
    if (isSerialForm && submit) {
        submit.textContent = 'Allocating…';
    } else if (isShipAndLabelForm && submit) {
        submit.textContent = 'Shipping…';
    } else if (isConfirmCourierForm && submit) {
        submit.textContent = 'Confirming…';
    }

    try {
        const body = new FormData(form);
        const response = await workspaceFetch(form.action, {
            method: 'POST',
            headers: {
                ...workspaceFetchHeaders('application/json'),
                'X-CSRF-TOKEN': csrfToken(),
            },
            body,
        });
        const payload = await response.json().catch(() => ({}));
        if (!response.ok || payload.ok !== true) {
            const message = actionErrorMessage(payload);
            showError(root, message);
            if (isSerialForm) {
                setFormError(form, message);
            }
            return;
        }

        handleSuccess(payload);
    } catch (error) {
        showError(root, error?.message ?? ACTION_FAILURE_MESSAGE);
    } finally {
        form.dataset.hardwareSubmitting = '';
        if (isSerialForm) {
            const pickers = activeSerialPickers;
            if (Array.isArray(pickers)) {
                updateAllocateState(form, pickers);
            } else {
                submit?.setAttribute('disabled', 'disabled');
                const idle = submit?.getAttribute('data-hardware-serial-submit-idle');
                if (submit && idle) {
                    submit.textContent = idle;
                }
            }
        } else if (form.hasAttribute('data-hardware-measured-parcel')) {
            updateMeasuredParcelState(form);
        } else if ((isShipAndLabelForm || isConfirmCourierForm) && submit && submitIdleLabel !== '') {
            submit.textContent = submitIdleLabel;
            submit.removeAttribute('disabled');
        } else {
            submit?.removeAttribute('disabled');
        }
    }
};

const escapeSelectorValue = (value) => {
    if (typeof CSS !== 'undefined' && typeof CSS.escape === 'function') {
        return CSS.escape(value);
    }

    return String(value).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
};

const serialSummaryPanel = (summary) => {
    const nested = summary?.querySelector('[data-hardware-serial-panel]') ?? null;
    if (nested) {
        return nested;
    }

    const owner = summary?.getAttribute('data-hardware-serial-id');
    if (!owner) {
        return document.querySelector('[data-hardware-serial-panel][data-hardware-serial-detached="1"]');
    }

    return document.querySelector(`[data-hardware-serial-panel][data-hardware-serial-owner="${escapeSelectorValue(owner)}"]`);
};

const summaryForSerialPanel = (panel) => {
    const owner = panel?.getAttribute('data-hardware-serial-owner');
    if (owner) {
        return document.querySelector(`[data-hardware-serial-summary][data-hardware-serial-id="${escapeSelectorValue(owner)}"]`);
    }

    return panel?.closest('[data-hardware-serial-summary]') ?? null;
};

let serialSummaryCloseTimer = null;

const cancelSerialSummaryClose = () => {
    if (serialSummaryCloseTimer !== null) {
        window.clearTimeout(serialSummaryCloseTimer);
        serialSummaryCloseTimer = null;
    }
};

const closeHardwareSerialSummary = (summary) => {
    if (!summary) {
        return;
    }
    const toggle = summary.querySelector('[data-hardware-serial-toggle]');
    const panel = serialSummaryPanel(summary);
    summary.classList.remove('is-open');
    toggle?.setAttribute('aria-expanded', 'false');
    if (panel) {
        panel.hidden = true;
        panel.style.top = '';
        panel.style.left = '';
        if (panel.dataset.hardwareSerialDetached === '1' && summary.contains(panel) === false) {
            summary.appendChild(panel);
            delete panel.dataset.hardwareSerialDetached;
            delete panel.dataset.hardwareSerialOwner;
        }
    }
};

const closeAllHardwareSerialSummaries = (except = null) => {
    cancelSerialSummaryClose();
    document.querySelectorAll('[data-hardware-serial-summary].is-open').forEach((summary) => {
        if (summary !== except) {
            closeHardwareSerialSummary(summary);
        }
    });
};

const scheduleSerialSummaryClose = (summary) => {
    cancelSerialSummaryClose();
    serialSummaryCloseTimer = window.setTimeout(() => {
        serialSummaryCloseTimer = null;
        closeHardwareSerialSummary(summary);
    }, 220);
};

const openHardwareSerialSummary = (summary) => {
    const toggle = summary.querySelector('[data-hardware-serial-toggle]');
    const panel = serialSummaryPanel(summary);
    if (!toggle || !panel) {
        return;
    }

    cancelSerialSummaryClose();
    closeAllHardwareSerialSummaries(summary);
    summary.classList.add('is-open');
    toggle.setAttribute('aria-expanded', 'true');
    panel.hidden = false;
    // Port to body so modal overflow cannot clip the list. Stacking is CSS z-index 1105.
    if (panel.parentElement !== document.body) {
        document.body.appendChild(panel);
        panel.dataset.hardwareSerialDetached = '1';
        panel.dataset.hardwareSerialOwner = summary.getAttribute('data-hardware-serial-id') || '';
    }
    const rect = toggle.getBoundingClientRect();
    const width = Math.min(panel.offsetWidth || 280, window.innerWidth - 16);
    const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
    let top = rect.bottom + 4;
    if (top + panel.offsetHeight > window.innerHeight - 8) {
        top = Math.max(8, rect.top - panel.offsetHeight - 4);
    }
    panel.style.top = `${top}px`;
    panel.style.left = `${left}px`;
};

export const initHardwareSerialSummaries = () => {
    if (typeof window === 'undefined') {
        return;
    }
    window.RadiumDesk = window.RadiumDesk || {};
    if (window.RadiumDesk.hardwareSerialSummariesBound === true) {
        return;
    }
    window.RadiumDesk.hardwareSerialSummariesBound = true;

    document.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-hardware-serial-toggle]');
        if (toggle) {
            event.preventDefault();
            event.stopPropagation();
            const summary = toggle.closest('[data-hardware-serial-summary]');
            if (!summary) {
                return;
            }
            if (summary.classList.contains('is-open')) {
                closeHardwareSerialSummary(summary);
            } else {
                openHardwareSerialSummary(summary);
            }
            return;
        }

        if (!event.target.closest('[data-hardware-serial-panel]')) {
            closeAllHardwareSerialSummaries();
        }
    });

    document.addEventListener('pointerover', (event) => {
        const panel = event.target.closest('[data-hardware-serial-panel]');
        const summary = event.target.closest('[data-hardware-serial-summary]')
            ?? (panel ? summaryForSerialPanel(panel) : null);
        if (summary) {
            openHardwareSerialSummary(summary);
        }
    });

    document.addEventListener('pointerout', (event) => {
        const related = event.relatedTarget instanceof Element
            ? event.relatedTarget.closest('[data-hardware-serial-summary], [data-hardware-serial-panel]')
            : null;
        if (related) {
            return;
        }

        const leavingPanel = event.target.closest('[data-hardware-serial-panel]');
        const summary = event.target.closest('[data-hardware-serial-summary]')
            ?? (leavingPanel ? summaryForSerialPanel(leavingPanel) : null);
        if (summary) {
            scheduleSerialSummaryClose(summary);
        }
    });

    document.addEventListener('keydown', (event) => {
        if (event.key !== 'Escape' && event.code !== 'Escape' && event.keyCode !== 27) {
            return;
        }

        if (!document.querySelector('[data-hardware-serial-summary].is-open')) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        closeAllHardwareSerialSummaries();
    }, true);
};

export const openDialog = async (url) => {
    const host = modalHost();
    const content = modalContent();
    if (!host || !content) {
        return;
    }

    const response = await workspaceFetch(url, {
        headers: workspaceFetchHeaders('text/html'),
    });
    if (!response.ok) {
        return;
    }

    content.innerHTML = await response.text();
    const root = content.querySelector('[data-hardware-action-dialog-root]');
    bindHardwareActionForms(content);
    bootstrap.Modal.getOrCreateInstance(host).show();
    return root;
};

export const openLinkedWorkspaceModal = async (url) => {
    const host = modalHost();
    const content = modalContent();
    if (!host || !content || !url) {
        return;
    }

    host.classList.remove('workspace-modal--compact', 'workspace-modal--action');

    let parsedUrl = null;
    try {
        parsedUrl = new URL(url, window.location.origin);
    } catch {
        parsedUrl = null;
    }

    const incidentMatch = String(url).match(/\/incidents\/(\d+)\//);
    if (incidentMatch) {
        host.dataset.workspaceIncidentId = incidentMatch[1];
    }

    const context = parsedUrl?.searchParams.get('context');
    if (context) {
        setActiveWorkspaceContext(host, context);
    }

    content.innerHTML = WORKSPACE_LOADING_HTML;
    bootstrap.Modal.getOrCreateInstance(host).show();

    const response = await workspaceFetch(url, {
        headers: workspaceFetchHeaders('text/html'),
    });
    if (!response.ok) {
        content.innerHTML = '<div class="p-4 text-danger small" role="alert">Unable to open Correct Customer Details.</div>';
        return;
    }

    content.innerHTML = await response.text();
    initCorrectCustomerDetailsDialog(content);
    initWorkspaceDialogShell(host, content);
};

export const initHardwareActionDialog = (options = {}) => {
    showToast = options.showToast ?? showToast;
    bindMeasuredParcelForms(document);
    bindExternalCourierForm(document);
    initHardwareSerialSummaries();

    document.addEventListener('click', (event) => {
        const workspaceTrigger = event.target.closest('[data-hardware-open-workspace-modal]');
        if (!workspaceTrigger) {
            return;
        }

        const workspaceUrl = workspaceTrigger.getAttribute('data-hardware-open-workspace-modal');
        if (!workspaceUrl) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        void openLinkedWorkspaceModal(workspaceUrl);
    });

    document.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-hardware-action-dialog]');
        if (!trigger) {
            return;
        }

        const url = trigger.getAttribute('data-hardware-action-dialog');
        if (!url) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        void openDialog(url);
    });
};
