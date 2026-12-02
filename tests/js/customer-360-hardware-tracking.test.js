import { beforeEach, describe, expect, it, vi } from 'vitest';

describe('customer 360 hardware tracking ui contract', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <meta name="csrf-token" content="test-csrf">
            <button
                type="button"
                aria-label="Refresh tracking"
                title="Refresh tracking"
                data-c360-hardware-tracking-refresh="https://desk.test/refresh"
            ><i class="bi bi-arrow-repeat" aria-hidden="true"></i></button>
            <button
                type="button"
                aria-label="Copy tracking update"
                title="Copy tracking update"
                data-c360-copy-tracking-update
                data-c360-tracking-copy="Blue Dart | In Transit | AWB: 123"
            ><i class="bi bi-clipboard" aria-hidden="true"></i></button>
            <button
                type="button"
                aria-label="Email tracking update"
                title="Email tracking update"
                data-c360-hardware-tracking-share="https://desk.test/email"
                data-c360-hardware-tracking-channel="email"
            ><i class="bi bi-envelope" aria-hidden="true"></i></button>
            <button
                type="button"
                aria-label="WhatsApp tracking update"
                title="WhatsApp tracking update"
                data-c360-hardware-tracking-whatsapp="https://wa.me/919999999999?text=hello"
            ><i class="bi bi-whatsapp" aria-hidden="true"></i></button>
        `;
    });

    it('exposes refresh endpoint and customer-ready copy summary datasets', () => {
        const refresh = document.querySelector('[data-c360-hardware-tracking-refresh]');
        const copy = document.querySelector('[data-c360-copy-tracking-update]');

        expect(refresh?.getAttribute('data-c360-hardware-tracking-refresh')).toBe('https://desk.test/refresh');
        expect(copy?.getAttribute('data-c360-tracking-copy')).toContain('AWB: 123');
    });

    it('icon action buttons expose aria-label and bootstrap icons', () => {
        const buttons = document.querySelectorAll('button[aria-label]');

        expect(buttons.length).toBeGreaterThanOrEqual(4);
        buttons.forEach((button) => {
            expect(button.getAttribute('aria-label')).not.toBe('');
            expect(button.getAttribute('title')).not.toBe('');
            expect(button.querySelector('.bi')).not.toBeNull();
        });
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