import { hardwareControlRoot, hardwareSelectedFulfilmentIds } from './hardware-dashboard-selection';
import { csrfToken } from './workspace/http';

const DOWNLOAD_BUTTONS = '[data-hardware-download-labels], [data-hardware-download-manifests], [data-hardware-download-package], [data-hardware-print-consolidated-manifest]';

let consolidatedPrintInFlight = false;

const parseSummaryHeader = (headerValue) => {
    if (!headerValue) {
        return null;
    }
    try {
        const decoded = atob(headerValue);
        return JSON.parse(decoded);
    } catch {
        return null;
    }
};

const reasonForRow = (row) => row.download_failure || row.exclusion_reason || '';

const showReconciliation = (workspace, title, payload) => {
    const dialog = workspace.querySelector('[data-hardware-bulk-download-dialog]');
    if (!dialog || !payload) {
        return;
    }

    const titleEl = dialog.querySelector('[data-hardware-bulk-download-title]');
    const summaryEl = dialog.querySelector('[data-hardware-bulk-download-summary]');
    const body = dialog.querySelector('[data-hardware-bulk-download-rows]');

    if (titleEl) {
        titleEl.textContent = title;
    }

    if (summaryEl) {
        const parts = [
            `${payload.selected ?? 0} selected`,
            `${payload.included ?? 0} included`,
            `${payload.excluded ?? 0} excluded`,
            `${payload.failed ?? 0} failed`,
        ];
        if (payload.archive_ready === false && payload.pdf_ready !== true) {
            parts.push('No archive produced — see details below.');
        }
        if (payload.message) {
            parts.push(payload.message);
        }
        summaryEl.textContent = parts.join(' · ');
    }

    if (body) {
        body.replaceChildren();
        (payload.rows ?? []).forEach((row) => {
            const tr = document.createElement('tr');
            const reason = reasonForRow(row);
            tr.innerHTML = `<td>${row.source_id ?? row.fulfilment_id}</td><td>${row.result}</td><td>${reason}</td>`;
            body.append(tr);
        });
    }

    dialog.classList.remove('d-none');
    dialog.hidden = false;
};

const triggerBlobDownload = (blob, filename) => {
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename || 'hardware-download.zip';
    anchor.click();
    URL.revokeObjectURL(url);
};

const filenameFromDisposition = (disposition) => {
    if (!disposition) {
        return null;
    }
    const match = /filename="?([^";]+)"?/i.exec(disposition);
    return match ? match[1] : null;
};

export const initHardwareDashboardBulkDownload = (root = document) => {
    const workspace = root.querySelector('[data-hardware-workspace]');
    if (!workspace?.dataset.hardwareDownloadLabelsUrl) {
        return;
    }

    const controls = hardwareControlRoot(workspace);
    const dialog = workspace.querySelector('[data-hardware-bulk-download-dialog]');
    dialog?.querySelector('[data-hardware-bulk-download-close]')?.addEventListener('click', () => {
        dialog.classList.add('d-none');
        dialog.hidden = true;
    });

    const collectFulfilmentIds = () => {
        const persisted = hardwareSelectedFulfilmentIds(workspace);
        if (persisted.length > 0) {
            return persisted;
        }

        const ids = new Set();
        workspace.querySelectorAll('[data-hardware-select]:checked').forEach((input) => {
            const id = input.getAttribute('data-hardware-fulfilment-id')
                ?? input.closest('tr')?.getAttribute('data-hardware-fulfilment-id');
            if (id) {
                ids.add(Number(id));
            }
        });
        return [...ids];
    };

    const postDownload = async (url, title, options = {}) => {
        if (options.pdf && consolidatedPrintInFlight) {
            return;
        }

        const fulfilmentIds = collectFulfilmentIds();
        if (fulfilmentIds.length === 0) {
            showReconciliation(workspace, title, {
                selected: 0,
                included: 0,
                excluded: 0,
                failed: 0,
                archive_ready: false,
                rows: [{
                    fulfilment_id: 0,
                    source_id: '—',
                    result: 'excluded',
                    exclusion_reason: 'Select hardware orders before downloading.',
                }],
            });
            return;
        }

        const buttons = controls.querySelectorAll(DOWNLOAD_BUTTONS);
        const printButton = options.pdf
            ? controls.querySelector('[data-hardware-print-consolidated-manifest]')
            : null;
        const printLabel = printButton?.textContent ?? '';
        buttons.forEach((button) => {
            button.disabled = true;
        });
        if (options.pdf) {
            consolidatedPrintInFlight = true;
            if (printButton) {
                printButton.textContent = 'Printing…';
                printButton.setAttribute('aria-busy', 'true');
            }
        }

        try {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: options.pdf ? 'application/pdf, application/json' : 'application/json, application/zip',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrfToken(),
                    'X-Requested-With': 'XMLHttpRequest',
                },
                body: JSON.stringify({ fulfilment_ids: fulfilmentIds }),
            });

            const contentType = response.headers.get('Content-Type') ?? '';
            const summaryHeader = response.headers.get('X-Hardware-Bulk-Download-Summary');
            const summary = parseSummaryHeader(summaryHeader);

            if (contentType.includes('application/json')) {
                const payload = await response.json();
                showReconciliation(workspace, title, payload);
                return;
            }

            if (options.pdf) {
                if (!response.ok || !contentType.includes('application/pdf')) {
                    showReconciliation(workspace, title, summary ?? {
                        selected: fulfilmentIds.length,
                        included: 0,
                        excluded: 0,
                        failed: fulfilmentIds.length,
                        pdf_ready: false,
                        message: 'Consolidated manifest could not be downloaded.',
                        rows: [],
                    });
                    return;
                }

                const blob = await response.blob();
                const filename = filenameFromDisposition(response.headers.get('Content-Disposition'))
                    ?? 'shiprocket-manifest.pdf';
                triggerBlobDownload(blob, filename);
                if (summary) {
                    showReconciliation(workspace, title, summary);
                }
                return;
            }

            if (!response.ok) {
                showReconciliation(workspace, title, summary ?? {
                    selected: fulfilmentIds.length,
                    included: 0,
                    excluded: 0,
                    failed: fulfilmentIds.length,
                    archive_ready: false,
                    rows: [],
                });
                return;
            }

            const blob = await response.blob();
            const filename = filenameFromDisposition(response.headers.get('Content-Disposition'))
                ?? 'hardware-download.zip';
            triggerBlobDownload(blob, filename);
            if (summary) {
                showReconciliation(workspace, title, summary);
            }
        } catch {
            showReconciliation(workspace, title, {
                selected: fulfilmentIds.length,
                included: 0,
                excluded: 0,
                failed: fulfilmentIds.length,
                archive_ready: options.pdf ? undefined : false,
                pdf_ready: options.pdf ? false : undefined,
                message: options.pdf ? 'Consolidated manifest could not be downloaded.' : undefined,
                rows: [{
                    source_id: '—',
                    result: 'failed',
                    download_failure: options.pdf
                        ? 'Consolidated manifest could not be downloaded.'
                        : 'Download request failed.',
                }],
            });
        } finally {
            if (options.pdf) {
                consolidatedPrintInFlight = false;
                if (printButton) {
                    printButton.textContent = printLabel;
                    printButton.removeAttribute('aria-busy');
                }
            }
            workspace.dispatchEvent(new CustomEvent('hardware:selection-changed'));
        }
    };

    controls.querySelector('[data-hardware-download-labels]')?.addEventListener('click', () => {
        postDownload(workspace.dataset.hardwareDownloadLabelsUrl, 'Download existing labels');
    });
    controls.querySelector('[data-hardware-download-manifests]')?.addEventListener('click', () => {
        postDownload(workspace.dataset.hardwareDownloadManifestsUrl, 'Download existing manifests');
    });
    controls.querySelector('[data-hardware-print-consolidated-manifest]')?.addEventListener('click', () => {
        postDownload(
            workspace.dataset.hardwarePrintConsolidatedManifestUrl,
            'Print manifest (1-page)',
            { pdf: true },
        );
    });
    controls.querySelector('[data-hardware-download-package]')?.addEventListener('click', () => {
        postDownload(workspace.dataset.hardwareDownloadPackageUrl, 'Download complete package');
    });
};