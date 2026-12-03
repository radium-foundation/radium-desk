import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const root = join(dirname(fileURLToPath(import.meta.url)), '../..');
const css = readFileSync(join(root, 'resources/css/app.css'), 'utf8');
const cockpit = readFileSync(join(root, 'resources/js/customer-360-cockpit.js'), 'utf8');

describe('customer 360 drawer polish', () => {
    it('covers the viewport from the top and stays above the top bar', () => {
        const drawer = css.slice(css.indexOf('.customer-360-drawer {'), css.indexOf('.customer-360-drawer.is-open'));

        expect(drawer).toContain('top: 0;');
        expect(drawer).toContain('height: 100vh;');
        expect(drawer).toContain('height: 100dvh;');
        expect(drawer).toContain('z-index: 1080;');
        expect(drawer).not.toContain('top: var(--topbar-height)');
        expect(css).toContain('.app-topbar {\n    height: var(--topbar-height);');
        expect(css).toMatch(/\.app-topbar \{[^}]*z-index: 1030;/s);
        expect(css).not.toMatch(/body\.customer-360-drawer-open \.app-topbar\s*,/);
        expect(css).toContain('max-width: 540px;');
        expect(css).toContain('.customer-360-drawer-backdrop');
        expect(css).toContain('.customer-360-drawer-body {\n    flex: 1;\n    overflow-y: auto;');
    });

    it('uses 13px service facts and centers the paid badge', () => {
        expect(css).toContain('.c360-stitch-card .c360-v2-kv .c360-snapshot-field-label');
        expect(css).toMatch(/\.c360-stitch-card \.c360-v2-kv > span:last-child \{[^}]*font-size: 13px;[^}]*font-weight: 500;/s);
        expect(css).toMatch(/\.c360-stitch-card \.c360-v2-payment-summary \{[^}]*display: inline-flex;[^}]*align-items: center;[^}]*gap: 8px;/s);
        expect(css).toMatch(/\.c360-stitch-card \.c360-v2-payment-summary \.badge[\s\S]*line-height: 1;/);
    });

    it('leaves cmd and ctrl c to the browser', () => {
        const guard = cockpit.indexOf('if (event.metaKey || event.ctrlKey || event.altKey)');
        const shortcuts = cockpit.indexOf('const shortcutMap');

        expect(guard).toBeGreaterThan(-1);
        expect(guard).toBeLessThan(shortcuts);
        expect(cockpit).not.toMatch(/c:\s*'call'/);
    });
});
