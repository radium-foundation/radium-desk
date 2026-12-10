import { afterEach, describe, expect, it, vi } from 'vitest';
import {
    cleanupOrphanedBootstrapModalChrome,
    disposeCommercialRestoreModalElement,
    relocateCommercialRestoreModalFromContent,
    teardownCommercialRestoreModals,
} from '../../resources/js/customer-360-drawer';

describe('customer-360 commercial restore modal teleport', () => {
    afterEach(() => {
        document.body.innerHTML = '';
        document.body.classList.remove('modal-open');
        delete globalThis.bootstrap;
        vi.restoreAllMocks();
    });

    it('moves the restore modal from drawer content to a body portal', () => {
        document.body.innerHTML = `
            <div data-customer-360-content-host>
                <div class="modal fade" data-commercial-restore-modal id="c360-commercial-restore-1">
                    <form data-commercial-restore-form></form>
                </div>
            </div>
        `;

        const contentHost = document.querySelector('[data-customer-360-content-host]');
        const modal = relocateCommercialRestoreModalFromContent(contentHost);

        expect(modal).not.toBeNull();
        expect(contentHost.querySelector('[data-commercial-restore-modal]')).toBeNull();
        expect(document.querySelector('[data-c360-commercial-restore-modal-portal]')?.parentElement).toBe(document.body);
        expect(document.querySelector('[data-commercial-restore-form]')).not.toBeNull();
    });

    it('disposes duplicate teleported modals when content reloads', () => {
        globalThis.bootstrap = {
            Modal: {
                getInstance: vi.fn(() => ({ dispose: vi.fn() })),
            },
        };

        document.body.innerHTML = `
            <div data-c360-commercial-restore-modal-portal>
                <div class="modal fade" data-commercial-restore-modal id="c360-commercial-restore-1"></div>
            </div>
            <div data-customer-360-content-host>
                <div class="modal fade" data-commercial-restore-modal id="c360-commercial-restore-2"></div>
            </div>
        `;

        const contentHost = document.querySelector('[data-customer-360-content-host]');
        relocateCommercialRestoreModalFromContent(contentHost);

        expect(document.querySelectorAll('[data-commercial-restore-modal]')).toHaveLength(1);
        expect(document.querySelector('[data-commercial-restore-modal]')?.id).toBe('c360-commercial-restore-2');
    });

    it('teardown removes modal chrome and orphaned backdrop', () => {
        document.body.classList.add('modal-open');
        document.body.innerHTML = `
            <div class="modal-backdrop show"></div>
            <div class="modal fade show" data-commercial-restore-modal></div>
        `;

        teardownCommercialRestoreModals();

        expect(document.querySelector('[data-commercial-restore-modal]')).toBeNull();
        expect(document.querySelector('.modal-backdrop')).toBeNull();
        expect(document.body.classList.contains('modal-open')).toBe(false);
    });

    it('disposeCommercialRestoreModalElement disposes Bootstrap instance when present', () => {
        const dispose = vi.fn();
        globalThis.bootstrap = {
            Modal: {
                getInstance: vi.fn(() => ({ dispose })),
            },
        };

        document.body.innerHTML = '<div class="modal" data-commercial-restore-modal></div>';
        const modal = document.querySelector('[data-commercial-restore-modal]');

        disposeCommercialRestoreModalElement(modal);

        expect(dispose).toHaveBeenCalledTimes(1);
        expect(document.querySelector('[data-commercial-restore-modal]')).toBeNull();
    });

    it('cleanupOrphanedBootstrapModalChrome clears body modal lock', () => {
        document.body.classList.add('modal-open');
        document.body.style.overflow = 'hidden';
        document.body.insertAdjacentHTML('beforeend', '<div class="modal-backdrop show"></div>');

        cleanupOrphanedBootstrapModalChrome();

        expect(document.querySelector('.modal-backdrop')).toBeNull();
        expect(document.body.classList.contains('modal-open')).toBe(false);
        expect(document.body.style.overflow).toBe('');
    });
});