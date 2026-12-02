import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initHardwareDashboardBulkDownload } from '../../resources/js/hardware-dashboard-bulk-download';
import { initHardwareDashboardSelection } from '../../resources/js/hardware-dashboard-selection';

const summaryHeader = (payload) => btoa(JSON.stringify(payload));

const jsonResponse = (payload, status = 422) => ({
    ok: status >= 200 && status < 300,
    status,
    headers: {
        get: (name) => (name === 'Content-Type' ? 'application/json' : null),
    },
    json: async () => payload,
    blob: async () => new Blob(['nope']),
});

const pdfResponse = () => ({
    ok: true,
    status: 200,
    headers: {
        get: (name) => {
            if (name === 'Content-Type') {
                return 'application/pdf';
            }
            if (name === 'Content-Disposition') {
                return 'attachment; filename="shiprocket-manifest-20261202-120000.pdf"';
            }
            if (name === 'X-Hardware-Bulk-Download-Summary') {
                return summaryHeader({
                    selected: 1,
                    submitted: 1,
                    included: 1,
                    excluded: 0,
                    failed: 0,
                    pdf_ready: true,
                    rows: [{ source_id: 'RDE1', result: 'included' }],
                });
            }
            return null;
        },
    },
    blob: async () => new Blob(['%PDF-1.4'], { type: 'application/pdf' }),
    json: async () => ({}),
});

const zipResponse = () => ({
    ok: true,
    status: 200,
    headers: {
        get: (name) => {
            if (name === 'Content-Type') {
                return 'application/zip';
            }
            if (name === 'Content-Disposition') {
                return 'attachment; filename="hardware-manifests-test.zip"';
            }
            if (name === 'X-Hardware-Bulk-Download-Summary') {
                return summaryHeader({
                    selected: 1,
                    included: 1,
                    excluded: 0,
                    failed: 0,
                    archive_ready: true,
                    rows: [],
                });
            }
            return null;
        },
    },
    blob: async () => new Blob(['PK'], { type: 'application/zip' }),
    json: async () => ({}),
});

describe('hardware consolidated manifest print', () => {
    beforeEach(() => {
        document.head.innerHTML = '<meta name="csrf-token" content="csrf-test">';
        document.body.innerHTML = `
            <div data-hardware-workspace
                 data-hardware-download-labels-url="/inventory/hardware-fulfilments/bulk/download/labels"
                 data-hardware-download-manifests-url="/inventory/hardware-fulfilments/bulk/download/manifests"
                 data-hardware-download-package-url="/inventory/hardware-fulfilments/bulk/download/package"
                 data-hardware-print-consolidated-manifest-url="/inventory/hardware-fulfilments/bulk/download/consolidated-manifest">
                <div data-hardware-selection-bar>
                    <span data-hardware-selection-count></span>
                    <span data-hardware-selection-eligible></span>
                    <button type="button" data-hardware-download-labels disabled>Download labels</button>
                    <button type="button" data-hardware-download-manifests disabled>Download manifests</button>
                    <button type="button" data-hardware-print-consolidated-manifest disabled title="Download single consolidated Shiprocket manifest PDF for selected manifested orders">Print manifest (1-page)</button>
                    <button type="button" data-hardware-download-package disabled>Download package</button>
                </div>
                <table>
                    <tr data-hardware-fulfilment-id="10">
                        <td><input type="checkbox" data-hardware-select data-hardware-fulfilment-id="10"></td>
                    </tr>
                    <tr data-hardware-fulfilment-id="11">
                        <td><input type="checkbox" data-hardware-select data-hardware-fulfilment-id="11"></td>
                    </tr>
                </table>
                <div data-hardware-bulk-download-dialog hidden class="d-none">
                    <h2 data-hardware-bulk-download-title></h2>
                    <p data-hardware-bulk-download-summary></p>
                    <table><tbody data-hardware-bulk-download-rows></tbody></table>
                    <button type="button" data-hardware-bulk-download-close>Close</button>
                </div>
            </div>
        `;
        URL.createObjectURL = vi.fn(() => 'blob:manifest');
        URL.revokeObjectURL = vi.fn();
        initHardwareDashboardSelection(document);
        initHardwareDashboardBulkDownload(document);
    });

    afterEach(() => {
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    const selectFirst = () => {
        const box = document.querySelector('input[data-hardware-select][data-hardware-fulfilment-id="10"]');
        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));
    };

    it('enables the print button and posts selected fulfilment ids for a pdf download', async () => {
        selectFirst();
        const printButton = document.querySelector('[data-hardware-print-consolidated-manifest]');
        expect(printButton.disabled).toBe(false);
        expect(printButton.getAttribute('title')).toBe('Download single consolidated Shiprocket manifest PDF for selected manifested orders');

        vi.stubGlobal('fetch', vi.fn(async () => pdfResponse()));
        printButton.click();
        expect(printButton.textContent).toBe('Printing…');
        expect(printButton.getAttribute('aria-busy')).toBe('true');
        expect(printButton.disabled).toBe(true);

        await vi.waitFor(() => {
            expect(printButton.textContent).toBe('Print manifest (1-page)');
        });

        expect(fetch).toHaveBeenCalledTimes(1);
        const [url, options] = fetch.mock.calls[0];
        expect(url).toBe('/inventory/hardware-fulfilments/bulk/download/consolidated-manifest');
        expect(options.method).toBe('POST');
        expect(JSON.parse(options.body)).toEqual({ fulfilment_ids: [10] });
        expect(options.headers.Accept).toContain('application/pdf');
        expect(document.querySelector('input[data-hardware-select][data-hardware-fulfilment-id="10"]').checked).toBe(true);
        expect(URL.createObjectURL).toHaveBeenCalled();
        expect(URL.revokeObjectURL).toHaveBeenCalledWith('blob:manifest');
        expect(document.querySelector('[data-hardware-bulk-download-summary]').textContent)
            .toContain('1 included');
    });

    it('ignores a second print click while the first request is in flight', async () => {
        selectFirst();
        let release;
        const pending = new Promise((resolve) => {
            release = resolve;
        });
        vi.stubGlobal('fetch', vi.fn(() => pending));

        const printButton = document.querySelector('[data-hardware-print-consolidated-manifest]');
        printButton.click();
        printButton.disabled = false;
        printButton.click();
        expect(fetch).toHaveBeenCalledTimes(1);

        release(pdfResponse());
        await vi.waitFor(() => {
            expect(printButton.getAttribute('aria-busy')).toBeNull();
        });
    });

    it('shows a safe message for HTTP 422 and network failures', async () => {
        selectFirst();
        const printButton = document.querySelector('[data-hardware-print-consolidated-manifest]');

        vi.stubGlobal('fetch', vi.fn(async () => jsonResponse({
            selected: 1,
            included: 0,
            excluded: 1,
            failed: 0,
            pdf_ready: false,
            message: 'No manifested orders were eligible for consolidated print.',
            rows: [{
                source_id: 'RDE1',
                result: 'excluded',
                exclusion_reason: 'Not manifested yet.',
            }],
        })));

        printButton.click();
        await vi.waitFor(() => {
            expect(document.querySelector('[data-hardware-bulk-download-summary]').textContent)
                .toContain('No manifested orders were eligible for consolidated print.');
            expect(printButton.getAttribute('aria-busy')).toBeNull();
        });
        expect(document.querySelector('[data-hardware-bulk-download-rows]').textContent)
            .toContain('Not manifested yet.');
        expect(document.body.textContent).not.toContain('secret');

        vi.stubGlobal('fetch', vi.fn(async () => {
            throw new Error('socket exploded with provider body');
        }));
        printButton.disabled = false;
        printButton.click();
        await vi.waitFor(() => {
            expect(document.querySelector('[data-hardware-bulk-download-summary]').textContent)
                .toContain('Consolidated manifest could not be downloaded.');
        });
        expect(document.body.textContent).not.toContain('socket exploded');
    });

    it('keeps the existing manifest zip download on its own route', async () => {
        selectFirst();
        vi.stubGlobal('fetch', vi.fn(async () => zipResponse()));

        document.querySelector('[data-hardware-download-manifests]').click();
        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalledTimes(1);
            expect(URL.revokeObjectURL).toHaveBeenCalled();
        });

        const [url, options] = fetch.mock.calls[0];
        expect(url).toBe('/inventory/hardware-fulfilments/bulk/download/manifests');
        expect(JSON.parse(options.body)).toEqual({ fulfilment_ids: [10] });
        expect(options.headers.Accept).toContain('application/zip');
        expect(options.headers.Accept).not.toContain('application/pdf');
        expect(URL.revokeObjectURL).toHaveBeenCalled();
    });
});
