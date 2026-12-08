const selectedLabel = (count) => (count === 1 ? '1 selected' : `${count} selected`);

const selectionSets = new WeakMap();
const selectionScopes = new WeakMap();

export const hardwareSelectedFulfilmentIdSet = (workspace) => {
    let selected = selectionSets.get(workspace);
    if (!selected) {
        selected = new Set();
        selectionSets.set(workspace, selected);
    }

    return selected;
};

export const hardwareSelectedFulfilmentIds = (workspace) => [...hardwareSelectedFulfilmentIdSet(workspace)];

export const hardwareControlRoot = (workspace) => {
    if (!workspace) {
        return document;
    }

    return workspace.closest('#dashboard-service-cases-panel') ?? workspace;
};

export const clearHardwareSelectedFulfilmentIds = (workspace) => {
    hardwareSelectedFulfilmentIdSet(workspace).clear();
};

const selectionScopeKey = (workspace) => [
    workspace.dataset.hardwareScope || 'active',
    workspace.dataset.hardwareFilter || 'needs_action',
    workspace.dataset.hardwareSearch || '',
].join('|');

export const syncHardwareSelectionScope = (workspace) => {
    const next = selectionScopeKey(workspace);
    const previous = selectionScopes.get(workspace);
    if (previous !== undefined && previous !== next) {
        clearHardwareSelectedFulfilmentIds(workspace);
    }
    selectionScopes.set(workspace, next);
};

export const initHardwareDashboardSelection = (root = document) => {
    const workspace = root.querySelector('[data-hardware-workspace]');
    if (!workspace || workspace.dataset.hardwareSelectionBound === '1') {
        return;
    }
    workspace.dataset.hardwareSelectionBound = '1';

    const selectedIds = hardwareSelectedFulfilmentIdSet(workspace);
    syncHardwareSelectionScope(workspace);

    const controls = hardwareControlRoot(workspace);
    const countLabel = controls.querySelector('[data-hardware-selection-count]');
    const eligibleLabel = controls.querySelector('[data-hardware-selection-eligible]');
    const eligibleJoiner = controls.querySelector('[data-hardware-selection-joiner]');
    const actionsToggle = controls.querySelector('[data-hardware-actions-toggle]');
    const actionsLabel = controls.querySelector('[data-hardware-actions-label]');
    const downloadLabels = controls.querySelector('[data-hardware-download-labels]');
    const downloadManifests = controls.querySelector('[data-hardware-download-manifests]');
    const printConsolidatedManifest = controls.querySelector('[data-hardware-print-consolidated-manifest]');
    const downloadPackage = controls.querySelector('[data-hardware-download-package]');
    const openSelected = controls.querySelector('[data-hardware-open-selected]');
    const clearSelected = controls.querySelector('[data-hardware-clear-selected]');
    const selectAll = workspace.querySelector('[data-hardware-select-all]');

    const visibleBoxes = () => Array.from(workspace.querySelectorAll('[data-hardware-select]'))
        .filter((input) => !input.closest('.dashboard-case-row--filtered-out'));

    const fulfilmentIdFromInput = (input) => {
        const direct = input.getAttribute('data-hardware-fulfilment-id');
        if (direct) {
            return Number(direct);
        }
        const fromRow = input.closest('tr')?.getAttribute('data-hardware-fulfilment-id');
        return fromRow ? Number(fromRow) : null;
    };

    const rememberBox = (input) => {
        const id = fulfilmentIdFromInput(input);
        if (!id) {
            return;
        }
        if (input.checked) {
            selectedIds.add(id);
        } else {
            selectedIds.delete(id);
        }
    };

    const reapplySelection = () => {
        visibleBoxes().forEach((input) => {
            const id = fulfilmentIdFromInput(input);
            input.checked = id !== null && selectedIds.has(id);
        });
        update();
    };

    const update = () => {
        const boxes = visibleBoxes();
        boxes.forEach((input) => {
            input.closest('tr')?.classList.toggle('dashboard-case-row--selected', input.checked);
        });
        const checked = boxes.filter((input) => input.checked);
        const selectedCount = selectedIds.size;
        if (selectAll) {
            selectAll.checked = boxes.length > 0 && checked.length === boxes.length;
            selectAll.indeterminate = checked.length > 0 && checked.length < boxes.length;
        }
        if (actionsToggle) {
            actionsToggle.disabled = selectedCount === 0;
        }
        if (actionsLabel) {
            actionsLabel.textContent = selectedCount > 0 ? `Actions (${selectedCount})` : 'Actions';
        }
        if (countLabel) {
            countLabel.textContent = selectedLabel(selectedCount);
        }
        if (eligibleLabel) {
            if (selectedCount > 0) {
                eligibleLabel.textContent = selectedCount === 1
                    ? '1 eligible for download'
                    : `${selectedCount} eligible for download`;
                eligibleLabel.classList.remove('d-none');
            } else {
                eligibleLabel.textContent = '';
                eligibleLabel.classList.add('d-none');
            }
        }
        if (eligibleJoiner) {
            eligibleJoiner.hidden = selectedCount === 0;
        }
        if (openSelected) {
            openSelected.disabled = checked.length === 0;
        }
        const downloadReady = selectedCount > 0;
        if (downloadLabels) {
            downloadLabels.disabled = !downloadReady;
        }
        if (downloadManifests) {
            downloadManifests.disabled = !downloadReady;
        }
        if (printConsolidatedManifest) {
            printConsolidatedManifest.disabled = !downloadReady;
        }
        if (downloadPackage) {
            downloadPackage.disabled = !downloadReady;
        }
        workspace.dispatchEvent(new CustomEvent('hardware:selection-changed'));
    };

    workspace.addEventListener('change', (event) => {
        if (event.target.matches('[data-hardware-select-all]')) {
            const checked = event.target.checked;
            visibleBoxes().forEach((input) => {
                input.checked = checked;
                rememberBox(input);
            });
            update();
            return;
        }
        if (event.target.matches('[data-hardware-select]')) {
            rememberBox(event.target);
            update();
        }
    });

    openSelected?.addEventListener('click', () => {
        const first = visibleBoxes().find((input) => input.checked)?.closest('tr[data-incident-id]');
        if (!first) {
            return;
        }

        first.dispatchEvent(new MouseEvent('click', { bubbles: true }));
    });

    clearSelected?.addEventListener('click', () => {
        clearHardwareSelectedFulfilmentIds(workspace);
        visibleBoxes().forEach((input) => {
            input.checked = false;
        });
        if (selectAll) {
            selectAll.checked = false;
            selectAll.indeterminate = false;
        }
        update();
    });

    workspace.addEventListener('click', (event) => {
        const trigger = event.target.closest('[data-hardware-product-detail]');
        if (!trigger) {
            return;
        }

        event.preventDefault();
        event.stopPropagation();
        const cell = trigger.closest('td');
        const popover = cell?.querySelector('.dashboard-hardware-product-popover');
        if (!popover) {
            return;
        }

        const open = popover.hasAttribute('hidden');
        popover.toggleAttribute('hidden', !open);
        trigger.setAttribute('aria-expanded', open ? 'true' : 'false');
    });

    document.addEventListener('hardware:rows-loaded', (event) => {
        if (!workspace.contains(event.target) && event.target !== workspace) {
            return;
        }
        reapplySelection();
    });

    visibleBoxes().forEach((input) => {
        if (input.checked) {
            rememberBox(input);
        }
    });
    update();
};
