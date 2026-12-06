import { describe, it, expect } from 'vitest';

// Every page and component must compile (template and script). A broken
// template otherwise only shows up when someone opens that page.
const modules = import.meta.glob(['../../resources/js/Pages/**/*.vue', '../../resources/js/Components/**/*.vue', '../../resources/js/Layouts/**/*.vue']);

describe('Vue single-file components', () => {
    it('finds the pages', () => {
        expect(Object.keys(modules).length).toBeGreaterThan(30);
    });

    for (const [path, load] of Object.entries(modules)) {
        it(`compiles ${path.replace('../../resources/js/', '')}`, async () => {
            const mod = await load();
            expect(mod.default).toBeTypeOf('object');
        });
    }
});
