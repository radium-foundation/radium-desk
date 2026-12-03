import { readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { describe, expect, it } from 'vitest';

const appCssPath = join(
    dirname(fileURLToPath(import.meta.url)),
    '../../resources/css/app.css',
);

describe('customer 360 drawer layout', () => {
    it('covers the viewport from the top above the top bar', () => {
        const css = readFileSync(appCssPath, 'utf8');
        const drawerRule = css.match(/\.customer-360-drawer\s*\{([^}]+)\}/s)?.[1] ?? '';

        expect(drawerRule).toContain('top: 0');
        expect(drawerRule).toContain('height: 100vh');
        expect(drawerRule).toContain('height: 100dvh');
        expect(drawerRule).toContain('z-index: 1080');
        expect(drawerRule).not.toContain('top: var(--topbar-height)');
    });
});