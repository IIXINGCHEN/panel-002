import assert from 'node:assert/strict';
import { globSync, readFileSync } from 'node:fs';
import { dirname, join } from 'node:path';
import test from 'node:test';
import { fileURLToPath } from 'node:url';
import { compile } from '@tailwindcss/node';
import { widthsNotReached } from '../../resources/js/lib/pageWidths.ts';
import { fitColumns } from '../../resources/js/lib/tableFit.ts';

const root = join(dirname(fileURLToPath(import.meta.url)), '../..');

await test('a page as wide as it would be alone in a window reaches the same widths', () => {
    assert.deepEqual(widthsNotReached(1536 - 248), []);
    assert.deepEqual(widthsNotReached(1280 - 248), ['2xl']);
    assert.deepEqual(widthsNotReached(1024 - 248), ['xl', '2xl']);
});

await test('a page beside an open Ask AI falls short of what its own room is too narrow for', () => {
    assert.deepEqual(widthsNotReached(1440 - 248 - 400), ['xl', '2xl']);
    assert.deepEqual(widthsNotReached(1280 - 248 - 400), [
        'sm',
        'md',
        'lg',
        'xl',
        '2xl',
    ]);
});

await test('lg: goes by the page and window-lg: by the window', async () => {
    const compiler = await compile(
        `@theme { --breakpoint-lg: 64rem; } @tailwind utilities; @plugin './page-widths.ts';`,
        { base: join(root, 'resources/css'), onDependency() {} },
    );
    const css = compiler
        .build(['lg:flex', 'max-lg:flex', 'window-lg:flex'])
        .replace(/\s+/g, ' ');

    assert.match(css, /\.lg\\:flex:where\(:not\(\.under-lg \*\)\) \{/);
    assert.match(css, /\.max-lg\\:flex:where\(\.under-lg \*\) \{/);
    assert.match(css, /\.window-lg\\:flex \{/);
});

// A rule written by hand that goes by the window, beside classes that go by the page, is how the
// log lines lost their text with Ask AI open.
await test('hand-written width rules in workspace pages go by the page too', () => {
    const fine = [
        'components/workspace/NotchToaster.vue',
        'components/workspace/shell/mobile/MobileTabBar.vue',
        // Only the space at the edges of a phone.
        'components/marketplace/MarketFrame.vue',
        'components/integrations/IntegrationList.vue',
    ];
    const js = join(root, 'resources/js');
    const files = globSync(
        '{components,layouts/workspace,pages/workspace}/**/*.{vue,css}',
        { cwd: js },
    );

    assert.ok(files.length > 200);
    const wrong = files.filter((file) => {
        const text = readFileSync(join(js, file), 'utf8');

        return (
            /@media[^{]*width/.test(text) &&
            !text.includes('.under-') &&
            !fine.includes(file)
        );
    });
    assert.deepEqual(wrong, []);
});

const machines = [
    { width: 340, shrinks: true, stays: true },
    { width: 210, drops: 2 },
    { width: 120 },
    { width: 150 },
    { width: 120, drops: 1 },
    { width: 76, stays: true },
];

await test('a table that fits keeps every column as it is', () => {
    assert.deepEqual(fitColumns(machines, 0), { off: [], short: null });
    assert.deepEqual(fitColumns(machines, -50), { off: [], short: null });
});

await test('the name is shortened before any column goes', () => {
    assert.deepEqual(fitColumns(machines, 100), { off: [], short: 240 });
});

await test('columns go in the order they are given, and no more than needed', () => {
    assert.deepEqual(fitColumns(machines, 200), { off: [4], short: 260 });
    assert.deepEqual(fitColumns(machines, 400), { off: [1, 4], short: 270 });
});

await test('the last column goes first when no order is given', () => {
    const columns = [{ width: 200, stays: true }, { width: 90 }, { width: 80 }];

    assert.deepEqual(fitColumns(columns, 60).off, [2]);
    assert.deepEqual(fitColumns(columns, 100).off, [1, 2]);
});

await test('a column with buttons never goes, however little room there is', () => {
    const { off, short } = fitColumns(machines, 5000);

    assert.ok(!off.includes(0) && !off.includes(5));
    assert.equal(short, 220);
});
