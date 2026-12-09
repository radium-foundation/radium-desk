import { readFileSync } from 'node:fs';
import { resolve } from 'node:path';
import { describe, expect, it } from 'vitest';

const css = readFileSync(resolve(process.cwd(), 'resources/css/app.css'), 'utf8');

function ruleBlock(selector) {
    const start = css.indexOf(selector);
    expect(start).toBeGreaterThan(-1);

    return css.slice(start, start + 1600);
}

describe('collapsed communication layout', () => {
    it('keeps collapsed rows at 13px and ellipsizes inside a zero min-width line', () => {
        const summary = ruleBlock('.c360-feed-comm-summary,\n.c360-comm-collapse-summary {');
        const line = ruleBlock('.c360-feed-comm-line,\n.c360-comm-collapse-line {');

        expect(summary).toContain('font-size: 0.8125rem');
        expect(summary).toContain('line-height: 1.35');
        expect(summary).toContain('font-weight: 500');
        expect(summary).toContain('min-width: 0');
        expect(summary).toContain('max-width: 100%');
        expect(summary).toContain('overflow-x: hidden');

        expect(line).toContain('flex: 1 1 0%');
        expect(line).toContain('min-width: 0');
        expect(line).toContain('overflow: hidden');
        expect(line).toContain('text-overflow: ellipsis');
        expect(line).toContain('white-space: nowrap');
        expect(line).toContain('font-size: 0.8125rem');
    });

    it('clips the timeline card chain without clipping the shipment review menu', () => {
        const timeline = ruleBlock('.c360-stitch-card[data-c360-stitch-card="activity"],\n.c360-stitch-card[data-c360-stitch-card="activity"] .c360-activity-panel');
        const shipment = ruleBlock('.c360-stitch-card[data-c360-stitch-card="shipment"] {');

        expect(timeline).toContain('.c360-activity-panel');
        expect(timeline).toContain('.c360-business-timeline-item');
        expect(timeline).toContain('.c360-activity-item');
        expect(timeline).toContain('.unified-timeline-item');
        expect(timeline).toContain('min-width: 0');
        expect(timeline).toContain('max-width: 100%');
        expect(timeline).toContain('overflow-x: hidden');
        expect(timeline).not.toContain('data-c360-stitch-card="shipment"');

        expect(shipment).toContain('overflow: visible');
    });

    it('renders the missing invoice notice as small muted copy', () => {
        const notice = ruleBlock('.c360-statutory-invoice-empty');

        expect(notice).toContain('font-size: 0.78rem');
        expect(notice).toContain('color: #64748b');
        expect(notice).toContain('padding: 0.15rem 0 0.25rem');
    });
});
