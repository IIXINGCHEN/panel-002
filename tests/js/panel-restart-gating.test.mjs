import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';

// The restarting screen's listeners are installed by the screen itself, when it
// is mounted and the edition allows it (lib/restartDriver.ts, tried in
// restart-driver.test.mjs). These read app.ts and its layout choice, since the
// app entry needs the browser: what they check is that nothing there installs
// them, and that the pages for the public get no frame around them.

const js = new URL('../../resources/js/', import.meta.url).pathname;
const read = (path) => readFileSync(join(js, path), 'utf8');

await test('the app entry does not install the listeners for every page', () => {
    const app = read('app.ts');
    assert.doesNotMatch(
        app,
        /usePanelRestart|installPanelRestart|PanelRestart/,
    );
    // The frame is only put around pages that pick a layout.
    assert.match(
        app,
        /layout === null\s*\?\s*null\s*:\s*\[ViewingAsFrame,/,
        'a page with no layout gets no frame',
    );
});

await test('public status pages, their embeds and the other pages without a layout get no frame', () => {
    const app = read('app.ts');
    const picks = app.slice(
        app.indexOf('function pickLayout'),
        app.indexOf('return AdminLayout'),
    );
    const bare = picks.slice(0, picks.indexOf('return null'));
    for (const prefix of ['status/', 'errors/', 'themes/', 'survey/']) {
        assert.ok(
            bare.includes(`name.startsWith('${prefix}')`),
            `${prefix} has no layout`,
        );
    }

    // Both status pages (the page and its embed) pick no layout of their own
    // and never reach for the screen or the listeners.
    for (const page of ['status/Show.vue', 'status/Embed.vue']) {
        const source = read(`pages/${page}`);
        assert.doesNotMatch(
            source,
            /ViewingAsFrame|PanelRestartScreen|usePanelRestart|installPanelRestart/,
            page,
        );
        assert.doesNotMatch(source, /defineOptions\(\{[^}]*layout/, page);
    }
});
