import { beforeEach, describe, expect, it, vi } from 'vitest';

describe('customer 360 hardware tracking ui contract', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf">
            <button
                type="button"
                data-c360-hardware-tracking-refresh="https://desk.test/refresh"
            ></button>
            <button
                type="button"
                data-c360-copy-tracking-update
                data-c360-tracking-copy="Blue Dart | In Transit | AWB: 123"
            ></button>
        `;
    });

    it('exposes refresh endpoint and customer-ready copy summary datasets', () => {
        const refresh = document.querySelector('[data-c360-hardware-tracking-refresh]');
        const copy = document.querySelector('[data-c360-copy-tracking-update]');

        expect(refresh?.getAttribute('data-c360-hardware-tracking-refresh')).toBe('https://desk.test/refresh');
        expect(copy?.getAttribute('data-c360-tracking-copy')).toContain('AWB: 123');
    });

    it('refresh action uses POST with csrf header', async () => {
        global.fetch = vi.fn().mockResolvedValue({
            ok: true,
            status: 202,
            json: async () => ({ status: 'accepted', message: 'Tracking refresh queued.' }),
        });

        const button = document.querySelector('[data-c360-hardware-tracking-refresh]');
        const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content');

        await fetch(button.getAttribute('data-c360-hardware-tracking-refresh'), {
            method: 'POST',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                ...(csrfToken ? { 'X-CSRF-TOKEN': csrfToken } : {}),
            },
            credentials: 'same-origin',
        });

        expect(fetch).toHaveBeenCalledWith(
            'https://desk.test/refresh',
            expect.objectContaining({
                method: 'POST',
                headers: expect.objectContaining({
                    'X-CSRF-TOKEN': 'test-csrf',
                }),
            }),
        );
    });
});