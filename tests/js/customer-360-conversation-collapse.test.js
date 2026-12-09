import { describe, expect, it } from 'vitest';
import { initUnifiedTimeline } from '../../resources/js/unified-timeline';

describe('collapsed communication rows and timeline search', () => {
    it('expands a communication row from its summary and collapses it again', () => {
        document.body.innerHTML = `
            <details class="c360-feed-comm" data-c360-feed-comm>
                <summary class="c360-feed-comm-summary">✉ Email · Order Confirmation · rdservice.in · 08:09 AM</summary>
                <div class="c360-feed-comm-details">Recipient</div>
            </details>
            <details class="c360-comm-collapse" data-c360-comm-collapse>
                <summary class="c360-comm-collapse-summary">Email · Order Confirmation · rdservice.in · 08:09 AM</summary>
                <div>Subject</div>
            </details>
        `;

        document.querySelectorAll('details').forEach((row) => {
            expect(row.open).toBe(false);
            row.querySelector('summary').click();
            expect(row.open).toBe(true);
            row.querySelector('summary').click();
            expect(row.open).toBe(false);
        });
    });

    it('keeps timeline search hidden until the magnifying glass is clicked', () => {
        document.body.innerHTML = `
            <div data-unified-timeline data-timeline-base-url="/timeline">
                <div data-timeline-filters>
                    <button type="button" data-timeline-search-toggle aria-label="Search timeline" title="Search timeline" aria-expanded="false" aria-controls="c360-timeline-search">
                        <i class="bi bi-search"></i>
                    </button>
                    <input id="c360-timeline-search" data-timeline-search value="" hidden>
                </div>
            </div>
        `;

        initUnifiedTimeline(document);
        const input = document.querySelector('#c360-timeline-search');
        const toggle = document.querySelector('[data-timeline-search-toggle]');

        expect(input.hidden).toBe(true);
        toggle.click();
        expect(input.hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');
        expect(document.activeElement).toBe(input);

        input.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));
        expect(input.hidden).toBe(true);
        expect(toggle.getAttribute('aria-expanded')).toBe('false');
    });
});
