import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { initCustomerIntake } from '../../resources/js/customer-intake';
import { resetWorkspaceSession } from '../../resources/js/workspace/session';

const jsonResponse = (body) => ({
    ok: true,
    status: 200,
    headers: {
        get: (name) => (name.toLowerCase() === 'content-type' ? 'application/json' : null),
    },
    json: async () => body,
});

describe('customer intake form action', () => {
    beforeEach(() => {
        resetWorkspaceSession();
        vi.stubGlobal('fetch', vi.fn());
    });

    afterEach(() => {
        document.body.innerHTML = '';
        resetWorkspaceSession();
        vi.unstubAllGlobals();
        vi.restoreAllMocks();
    });

    it('posts legacy import to the form action attribute when an input is named action', async () => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf-token">
            <div class="modal" id="quickCreateModal">
                <form id="customerIntakeForm" action="/service-requests/quick" method="POST">
                    <input type="hidden" name="action" id="intake_action" value="legacy_import">
                    <input type="hidden" name="legacy_order_id" id="intake_legacy_order_id" value="RD153045">
                    <textarea name="notes" id="intake_notes">Device will not power on.</textarea>
                    <button type="submit" id="intake-submit-button">Create</button>
                </form>
            </div>
        `;

        initCustomerIntake({ showToast: vi.fn() });

        fetch.mockResolvedValueOnce(jsonResponse({
            message: 'Service Case SC00001 created',
            incident_id: 1,
            display_reference: 'SC00001',
        }));

        document.getElementById('customerIntakeForm').requestSubmit();

        await vi.waitFor(() => {
            expect(fetch).toHaveBeenCalled();
        });

        const [url, options] = fetch.mock.calls[0];
        const requestedUrl = String(url);

        expect(requestedUrl).toBe('/service-requests/quick');
        expect(requestedUrl).not.toContain('HTMLInputElement');
        expect(requestedUrl).not.toContain('[object');
        expect(options.method).toBe('POST');
        expect(options.body).toBeInstanceOf(FormData);
        expect(options.body.get('action')).toBe('legacy_import');
        expect(document.getElementById('intake_action')?.value).toBe('legacy_import');
    });
});
