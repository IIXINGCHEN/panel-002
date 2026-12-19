import assert from 'node:assert/strict';
import { readdirSync, readFileSync, statSync } from 'node:fs';
import { join } from 'node:path';
import test from 'node:test';
import {
    loadInBackground,
    savesData,
} from '../../resources/js/lib/backgroundLoad.ts';

// A browser with requestIdleCallback that runs nothing until the test says so.
function browser({ saveData }) {
    const idle = [];

    globalThis.window = {};
    globalThis.requestIdleCallback = (callback) => idle.push(callback);
    Object.defineProperty(globalThis, 'navigator', {
        value: saveData === undefined ? {} : { connection: { saveData } },
        configurable: true,
    });

    return {
        // A task starts after a microtask and schedules the next when it ends,
        // so let those settle between idle moments.
        async runIdle() {
            for (let turn = 0; turn < 10; turn++) {
                while (idle.length) idle.shift()();
                await new Promise((resolve) => setImmediate(resolve));
            }
        },
        scheduled: () => idle.length,
    };
}

await test('nothing is downloaded in the background when the browser asks to save data', async () => {
    const page = browser({ saveData: true });
    const ran = [];

    assert.equal(savesData(), true);
    assert.equal(
        loadInBackground([() => ran.push('home'), () => ran.push('machines')]),
        false,
    );

    await page.runIdle();
    assert.equal(page.scheduled(), 0);
    assert.deepEqual(ran, []);
});

await test('otherwise every task runs, one per idle moment, in order', async () => {
    const page = browser({ saveData: false });
    const ran = [];

    assert.equal(
        loadInBackground([() => ran.push('home'), () => ran.push('machines')]),
        true,
    );
    assert.deepEqual(ran, [], 'nothing runs before the browser is idle');

    await page.runIdle();
    assert.deepEqual(ran, ['home', 'machines']);
});

await test('a browser without the connection API still preloads', async () => {
    const page = browser({ saveData: undefined });
    const ran = [];

    assert.equal(savesData(), false);
    assert.equal(loadInBackground([() => ran.push('home')]), true);
    await page.runIdle();
    assert.deepEqual(ran, ['home']);
});

await test('no page code schedules idle downloads without going through loadInBackground', () => {
    const root = new URL('../../resources/js/', import.meta.url).pathname;
    const files = [];
    const walk = (dir) => {
        for (const entry of readdirSync(dir)) {
            const path = join(dir, entry);
            if (statSync(path).isDirectory()) {
                if (!['actions', 'routes', 'wayfinder'].includes(entry)) {
                    walk(path);
                }
            } else if (/\.(ts|vue)$/.test(entry)) {
                files.push(path);
            }
        }
    };
    walk(root);

    const bypassing = files.filter(
        (path) =>
            !path.endsWith('lib/backgroundLoad.ts') &&
            /requestIdleCallback|connection\?*\.saveData/.test(
                readFileSync(path, 'utf8'),
            ),
    );
    assert.deepEqual(bypassing, []);

    for (const file of ['lib/pages.ts', 'lib/warmPages.ts']) {
        assert.match(
            readFileSync(join(root, file), 'utf8'),
            /loadInBackground\(/,
            `${file} preloads through loadInBackground`,
        );
    }
});
