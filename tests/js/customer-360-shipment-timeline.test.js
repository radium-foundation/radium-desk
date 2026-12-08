import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const read = (relativePath) => readFileSync(resolve(process.cwd(), relativePath), 'utf8');

describe('customer 360 shipment timeline and review popover', () => {
    it('keeps the review menu outside the action-row clip and the timeline collapsed', () => {
        const shipment = read('resources/views/customer-360/partials/hardware-fulfilment.blade.php');
        const css = read('resources/css/app.css');
        const clip = css.indexOf('Review popover clipping');
        const clipRule = css.slice(clip, clip + 900);

        expect(shipment).toContain('<details class="c360-last-scan-steps" data-c360-shipment-journey>');
        expect(shipment).not.toContain('<details class="c360-last-scan-steps" open');
        expect(shipment).toContain('Shipment Timeline');
        expect(shipment).toContain('of {{ $timelineTotal }} stages');
        expect(shipment).toContain('Current status');
        expect(shipment).toContain('c360-shipment-action c360-shipment-action--review');
        expect(css).toContain('height: 30px');
        expect(css).toContain('overflow: visible;');
        expect(clipRule).toContain('overflow: visible');
        expect(clipRule).not.toMatch(/\{\s*[^}]*overflow-x/);
        expect(css).toContain('.c360-send-review__menu');
        expect(css).toMatch(/\.c360-send-review__menu\s*\{[^}]*overflow:\s*visible/);
        expect(css).toMatch(/\.c360-fulfilment-actions \.btn[\s\S]*height:\s*30px/);
    });

    it('opens the shipment timeline when Last scan is clicked', () => {
        document.body.innerHTML = `
            <details class="c360-last-scan-steps" data-c360-shipment-journey>
                <summary class="c360-last-scan-toggle" data-c360-last-scan-toggle>In Transit-EN-ROUTE</summary>
                <div class="c360-shipment-timeline">
                    <span>Shipment Timeline</span>
                    <span>3 of 5 stages</span>
                    <span>Current status</span>
                </div>
            </details>
        `;

        const details = document.querySelector('[data-c360-shipment-journey]');
        expect(details.open).toBe(false);
        details.querySelector('[data-c360-last-scan-toggle]').click();
        expect(details.open).toBe(true);
        expect(details.textContent).toContain('3 of 5 stages');
        expect(details.textContent).toContain('Current status');
    });
});
