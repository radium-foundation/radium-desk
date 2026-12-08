import { beforeEach, describe, expect, it, vi } from 'vitest';
import { initHardwareDashboardBulkDownload } from '../../resources/js/hardware-dashboard-bulk-download';
import { initHardwareDashboardPreshipCancel } from '../../resources/js/hardware-dashboard-preship-cancel';
import { initHardwareDashboardSelection } from '../../resources/js/hardware-dashboard-selection';

const jsonResponse = (payload, status = 422) => ({
    ok: status >= 200 && status < 300,
    status,
    headers: {
        get: (name) => (name === 'Content-Type' ? 'application/json' : null),
    },
    json: async () => payload,
    blob: async () => new Blob(['nope']),
});

const workspaceHtml = () => `
    <div id="dashboard-service-cases-panel">
        <div class="dashboard-hardware-actions" data-hardware-selection-bar>
            <button type="button" data-hardware-actions-toggle disabled>
                <span data-hardware-actions-label>Actions</span>
                <span aria-hidden="true">▾</span>
            </button>
            <div data-hardware-selection-summary>
                <span data-hardware-selection-count>0 selected</span>
                <span data-hardware-selection-joiner hidden> · </span>
                <span data-hardware-selection-eligible></span>
            </div>
            <button type="button" data-hardware-download-package disabled>Download package</button>
            <button type="button" data-hardware-download-labels disabled>Download labels</button>
            <button type="button" data-hardware-download-manifests disabled>Download manifests</button>
            <button type="button" data-hardware-print-consolidated-manifest disabled>Print manifest (1-page)</button>
            <button type="button" data-hardware-open-selected disabled>Open selected</button>
            <button type="button" data-hardware-cancel-order disabled>Cancel order</button>
            <button type="button" data-hardware-clear-selected>Clear selection</button>
        </div>
        <div data-hardware-workspace
             data-hardware-download-labels-url="/inventory/hardware-fulfilments/bulk/download/labels"
             data-hardware-download-manifests-url="/inventory/hardware-fulfilments/bulk/download/manifests"
             data-hardware-print-consolidated-manifest-url="/inventory/hardware-fulfilments/bulk/download/consolidated-manifest"
             data-hardware-download-package-url="/inventory/hardware-fulfilments/bulk/download/package">
            <table>
                <tr data-incident-id="91" data-hardware-fulfilment-id="10">
                    <td><input type="checkbox" data-hardware-select data-hardware-fulfilment-id="10" value="10"></td>
                </tr>
                <tr data-incident-id="92" data-hardware-fulfilment-id="11">
                    <td><input type="checkbox" data-hardware-select data-hardware-fulfilment-id="11" value="11"></td>
                </tr>
            </table>
        </div>
    </div>
`;

describe('hardware toolbar actions dropdown', () => {
    beforeEach(() => {
        document.body.innerHTML = workspaceHtml();
        initHardwareDashboardSelection(document);
        initHardwareDashboardBulkDownload(document);
    });

    it('stays in the toolbar and does not hide when nothing is selected', () => {
        const toggle = document.querySelector('[data-hardware-actions-toggle]');
        const bar = document.querySelector('[data-hardware-selection-bar]');
        const tableTop = document.querySelector('table').getBoundingClientRect().top;

        expect(toggle.disabled).toBe(true);
        expect(document.querySelector('[data-hardware-actions-label]').textContent).toBe('Actions');
        expect(bar.classList.contains('d-none')).toBe(false);
        expect(bar.hidden).toBe(false);
        expect(document.querySelector('table').getBoundingClientRect().top).toBe(tableTop);
    });

    it('activates Actions (N) and wires every bulk trigger without moving the table', async () => {
        const fetchMock = vi.fn(async () => jsonResponse({
            selected: 1,
            included: 0,
            excluded: 1,
            failed: 0,
            archive_ready: false,
            rows: [],
        }));
        vi.stubGlobal('fetch', fetchMock);
        const table = document.querySelector('table');
        const before = table.getBoundingClientRect().top;
        const first = document.querySelector('[data-hardware-select]');
        first.checked = true;
        first.dispatchEvent(new Event('change', { bubbles: true }));

        const toggle = document.querySelector('[data-hardware-actions-toggle]');
        expect(toggle.disabled).toBe(false);
        expect(document.querySelector('[data-hardware-actions-label]').textContent).toBe('Actions (1)');
        expect(document.querySelector('[data-hardware-selection-count]').textContent).toBe('1 selected');
        expect(document.querySelector('[data-hardware-selection-eligible]').textContent)
            .toBe('1 eligible for download');
        expect(document.querySelector('[data-hardware-selection-joiner]').hidden).toBe(false);
        expect(document.querySelector('[data-hardware-download-package]').disabled).toBe(false);
        expect(document.querySelector('[data-hardware-download-labels]').disabled).toBe(false);
        expect(document.querySelector('[data-hardware-download-manifests]').disabled).toBe(false);
        expect(document.querySelector('[data-hardware-print-consolidated-manifest]').disabled).toBe(false);
        expect(document.querySelector('[data-hardware-open-selected]').disabled).toBe(false);
        expect(table.getBoundingClientRect().top).toBe(before);

        const urls = [];
        const trigger = async (selector) => {
            const before = fetchMock.mock.calls.length;
            document.querySelector(selector).click();
            await vi.waitFor(() => {
                expect(fetchMock.mock.calls.length).toBe(before + 1);
            });
            urls.push(fetchMock.mock.calls.at(-1)[0]);
            first.dispatchEvent(new Event('change', { bubbles: true }));
        };
        await trigger('[data-hardware-download-package]');
        await trigger('[data-hardware-download-labels]');
        await trigger('[data-hardware-download-manifests]');
        await trigger('[data-hardware-print-consolidated-manifest]');

        expect(urls).toEqual([
            '/inventory/hardware-fulfilments/bulk/download/package',
            '/inventory/hardware-fulfilments/bulk/download/labels',
            '/inventory/hardware-fulfilments/bulk/download/manifests',
            '/inventory/hardware-fulfilments/bulk/download/consolidated-manifest',
        ]);

        const opened = [];
        document.querySelector('tr[data-incident-id="91"]').addEventListener('click', () => {
            opened.push('row');
        });
        document.querySelector('[data-hardware-open-selected]').click();
        expect(opened).toEqual(['row']);

        document.querySelector('[data-hardware-clear-selected]').click();
        expect(first.checked).toBe(false);
        expect(toggle.disabled).toBe(true);
        expect(document.querySelector('[data-hardware-actions-label]').textContent).toBe('Actions');
        expect(document.querySelector('[data-hardware-download-labels]').disabled).toBe(true);
        expect(document.querySelector('[data-hardware-selection-count]').textContent).toBe('0 selected');
        expect(table.getBoundingClientRect().top).toBe(before);
        vi.unstubAllGlobals();
    });

    it('keeps cancel wired when the action lives in the toolbar', async () => {
        document.body.innerHTML = `
            ${workspaceHtml()}
            <div data-hardware-preship-cancel-dialog hidden>
                <form data-hardware-preship-cancel-form></form>
                <p data-hardware-preship-cancel-ineligible hidden></p>
            </div>
        `;
        const workspace = document.querySelector('[data-hardware-workspace]');
        workspace.dataset.hardwarePreshipCancelEnabled = '1';
        workspace.append(document.querySelector('[data-hardware-preship-cancel-dialog]'));
        const box = workspace.querySelector('[data-hardware-select]');
        box.setAttribute('data-hardware-support-order-id', '77');
        const fetchMock = vi.fn(async () => jsonResponse({ eligible: false }, 422));
        vi.stubGlobal('fetch', fetchMock);

        initHardwareDashboardSelection(document);
        initHardwareDashboardPreshipCancel(document);

        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));

        await vi.waitFor(() => {
            expect(fetchMock.mock.calls.some((call) => String(call[0]).includes('/orders/77/pre-shipment-cancellations/preflight'))).toBe(true);
        });

        document.querySelector('[data-hardware-cancel-order]').click();
        await vi.waitFor(() => {
            expect(fetchMock.mock.calls.filter((call) => String(call[0]).includes('/orders/77/pre-shipment-cancellations/preflight')).length)
                .toBeGreaterThanOrEqual(1);
        });
        vi.unstubAllGlobals();
    });
});
