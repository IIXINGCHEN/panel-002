import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

// Monitors.vue needs the browser to render, so read its markup and styles: a
// long monitor name must stay in its own column, the address gives way first,
// and the table gives the Monitor column room before it hides less important
// columns.

const js = new URL('../../resources/js/', import.meta.url).pathname;
const source = readFileSync(join(js, 'pages/workspace/Monitors.vue'), 'utf8');

const row =
    source.match(
        /<DashTr\s+v-for="monitor in shown"[\s\S]*?(?=<DashTd>\s*<StatusBadge)/,
    )?.[0] ?? '';
const cell = row.match(/<DashTd first>[\s\S]*?<\/DashTd>/)?.[0] ?? '';
const anchor = cell.match(/<a\b[^>]*showHref\(monitor\)[^>]*>/)?.[0] ?? '';
const address = cell.match(/<span\b[^>]*font-ui-mono[^>]*>/)?.[0] ?? '';
const inner =
    cell.match(/<span\b[^>]*class="[^"]*\bflex-wrap\b[^"]*"[^>]*>/)?.[0] ?? '';
const style = source
    .slice(source.indexOf('<style>'))
    // What goes by the page's width instead of the window's (page-widths.ts).
    .replaceAll(/:where\((?:[^()]|\([^()]*\))*\)/g, '');

await test('a monitor name ends in an ellipsis with the full name as its title', () => {
    assert.match(anchor, /\btruncate\b/);
    assert.match(anchor, /\bmin-w-0\b/);
    assert.match(anchor, /:title="monitor\.name"/);
    assert.doesNotMatch(anchor, /\bshrink-0\b/);
});

await test('the address gives way completely before the name can shorten', () => {
    assert.match(inner, /\bflex-wrap\b/);
    assert.match(inner, /\bmax-h-5\b/);
    assert.match(inner, /\boverflow-hidden\b/);
    assert.match(address, /v-if="address\(monitor\)"/);
    assert.match(address, /\bflex-\[1_1_6ch\]/);
    assert.match(address, /\btruncate\b/);
    assert.doesNotMatch(cell, /max-w-\[200px\]/);
    assert.doesNotMatch(cell, /shrink-\[999\]/);
});

await test('columns size to their content and hide before the table scrolls', () => {
    assert.match(style, /\.monitors-table > table \{[^}]*min-width: 0;/);
    assert.match(
        style,
        /\.monitors-table th\.monitor-head \{[^}]*width: 420px;[^}]*min-width: 262px;/,
    );
    assert.match(
        style,
        /\.monitors-table th\.fit-head \{[^}]*width: 1px;[^}]*min-width: 0;/,
    );

    const order = ['checked-part', 'machine-col', 'response-col'].map(
        (name) => {
            const hidden = new RegExp(
                `\\.monitors-table \\.${name} \\{[^}]*display: none;`,
            );
            assert.match(
                style,
                hidden,
                `${name} hides when the table is narrow`,
            );
            return style.search(hidden);
        },
    );
    assert.deepEqual(
        order,
        [...order].sort((a, b) => a - b),
        'Checked goes first, then Machine, then Response',
    );
});

await test("a row's menu stays when the Checked column gives way", () => {
    const last = source.match(
        /<DashTd[^>]*>(?:(?!<DashTd)[\s\S])*?<DropdownMenu v-if="canManage">/,
    )?.[0];

    assert.ok(last, 'the menu sits in a cell of the row');
    assert.match(
        last.match(/<DashTd[^>]*>/)[0],
        /:class="\{ 'checked-part': !canManage \}"/,
        'the cell itself only goes when there is no menu in it',
    );
    assert.doesNotMatch(source, /\bchecked-col\b/);
});
