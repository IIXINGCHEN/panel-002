import assert from 'node:assert/strict';
import test from 'node:test';

import {
    followSavedAppearance,
    savedAppearanceSync,
    savedAppearance,
} from '../../resources/js/lib/savedAppearance.ts';

// Inertia loads as on a server, then listens on the document once there's a window.
globalThis.window = {};
globalThis.document = new EventTarget();

// The browser's localStorage, shared by every tab; each followSavedAppearance call is one tab.
let storage = new Map();
let blocked = false;
globalThis.localStorage = {
    getItem(key) {
        if (blocked) throw new Error('storage is blocked');
        return storage.get(key) ?? null;
    },
    setItem(key, value) {
        if (blocked) throw new Error('storage is blocked');
        storage.set(key, String(value));
    },
};

// Every save of the mode bumps the account's appearance_version.
let saves = 0;
const page = (appearance, version = ++saves, id = 1) => ({
    auth: {
        user: {
            id,
            appearance,
            appearance_version: version,
            // Saves within one second share a timestamp, so the version decides.
            updated_at: '2026-12-17T10:00:00.000000Z',
        },
    },
});

// Each test starts with empty storage and with the tabs of the one before closed.
const tabs = [];
const follow = (...args) => {
    const stop = followSavedAppearance(...args);
    tabs.push(stop);
    return stop;
};
const reset = () => {
    tabs.splice(0).forEach((stop) => stop());
    storage = new Map();
    blocked = false;
};

function visit(type, props) {
    document.dispatchEvent(
        new CustomEvent(`inertia:${type}`, { detail: { page: { props } } }),
    );
}

await test('only light, dark and system count as a saved mode', () => {
    reset();
    assert.equal(savedAppearance(page('dark')), 'dark');
    assert.equal(savedAppearance(page('system')), 'system');
    assert.equal(savedAppearance(page(null)), null);
    assert.equal(savedAppearance(page('purple')), null);
    assert.equal(savedAppearance({ auth: { user: null } }), null);
    assert.equal(savedAppearance({}), null);
});

await test('the open page takes the mode saved on the account, on load and after a reload, without a new page', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        page('dark'),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['dark']);

    // Ask AI's set_appearance_mode is followed by a partial reload of auth.
    visit('success', page('system'));
    assert.deepEqual(applied, ['dark', 'system']);

    // The same mode again, a page with nobody signed in, or nothing saved yet: left alone.
    visit('success', page('system'));
    visit('navigate', { auth: { user: null } });
    visit('navigate', page(null));
    assert.deepEqual(applied, ['dark', 'system']);

    visit('navigate', page('light'));
    assert.deepEqual(applied, ['dark', 'system', 'light']);
});

await test('a page from history or the prefetch cache, saved before the newest one seen, doesn’t bring an old mode back', () => {
    reset();
    let browser = 'dark';
    const applied = [];
    const before = page('dark');
    follow(
        page('light'),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['light']);

    visit('navigate', before);
    visit('success', before);
    assert.deepEqual(applied, ['light']);
});

await test('a cached page from the same second as a newer save still loses to it', () => {
    reset();
    let browser = 'light';
    const applied = [];
    const first = page('dark');
    const second = page('light');
    follow(
        second,
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    visit('navigate', first);
    assert.deepEqual(applied, []);

    // The same account at the same version, as a partial reload brings it: still followed.
    visit('success', page('light', second.auth.user.appearance_version));
    assert.deepEqual(applied, []);
});

await test('another account signing in follows its own saves, even with a lower count', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        page('light', 9, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    const before = page('dark', 8, 1);
    visit('success', { auth: { user: null } });
    visit('success', page('dark', 2, 2));
    assert.deepEqual(applied, ['dark']);

    // Back to a page from the first account's history, older than its newest save: left alone.
    visit('navigate', page('light', 3, 2));
    visit('navigate', before);
    assert.deepEqual(applied, ['dark', 'light']);
});

await test('going back to an account from an older page restores that account’s newest mode', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        page('light', 9, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    // Account B signs in with a dark mode, then A comes back through an older cached page.
    visit('navigate', page('dark', 2, 2));
    assert.deepEqual(applied, ['dark']);

    visit('navigate', page('dark', 8, 1));
    assert.deepEqual(applied, ['dark', 'light']);
});

await test('staff viewing as someone keep their own browser’s mode, not the person’s', () => {
    reset();
    let browser = 'light';
    const applied = [];
    const viewingAs = (props) => ({ ...props, viewingAs: { name: 'Sam' } });
    follow(
        viewingAs(page('dark', undefined, 77)),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, []);

    visit('navigate', viewingAs(page('dark', undefined, 77)));
    visit('success', viewingAs(page('system', undefined, 77)));
    assert.deepEqual(applied, []);

    // Back as themselves, their own saved mode applies again.
    visit('success', page('dark', undefined, 78));
    assert.deepEqual(applied, ['dark']);
});

// Events reach every tab the test follows, so these two drive each tab's own sync instead.
function tab(initial) {
    const state = { browser: initial.auth.user.appearance, applied: [] };
    const sync = savedAppearanceSync(
        () => state.browser,
        (mode) => {
            state.applied.push(mode);
            state.browser = mode;
        },
    );
    sync(initial);
    state.applied.length = 0;

    return { state, sync };
}

await test('a second tab can’t bring back a mode that another tab has already moved past', () => {
    reset();
    // Both tabs start in dark mode, on the account's second save.
    const a = tab(page('dark', 2, 1));
    const b = tab(page('dark', 2, 1));

    // Tab A saves dark mode again as version 3. Tab B never sees that page.
    a.sync(page('dark', 3, 1));
    assert.deepEqual(a.state.applied, []);

    // Tab B applies a cached page from version 2 with light mode: A's newer save wins.
    b.sync(page('light', 2, 1));
    assert.deepEqual(b.state.applied, []);
    assert.equal(b.state.browser, 'dark');
});

await test('a mode that one tab saved is what the other tab restores from an older page', () => {
    reset();
    const a = tab(page('light', 1, 1));
    const b = tab(page('light', 1, 1));

    a.sync(page('dark', 3, 1));
    assert.deepEqual(a.state.applied, ['dark']);

    // B only has an older page: the version 3 mode from the shared storage is what it applies.
    b.sync(page('light', 2, 1));
    assert.deepEqual(b.state.applied, ['dark']);
});

await test('with storage blocked, a tab still goes by what it has seen itself', () => {
    reset();
    blocked = true;
    let browser = 'light';
    const applied = [];
    follow(
        page('dark', 3, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['dark']);

    // An older cached page doesn't win, and nothing throws.
    visit('navigate', page('light', 2, 1));
    assert.deepEqual(applied, ['dark']);

    // A newer save is still followed.
    visit('success', page('light', 4, 1));
    assert.deepEqual(applied, ['dark', 'light']);
});

await test('unreadable stored data is ignored', () => {
    reset();
    storage.set('appearance-newest', '{not json');
    let browser = 'light';
    const applied = [];
    follow(
        page('dark', 3, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, ['dark']);

    storage.set(
        'appearance-newest',
        JSON.stringify({ 1: { version: 99, mode: 'purple' } }),
    );
    visit('success', page('system', 4, 1));
    assert.deepEqual(applied, ['dark', 'system']);
});

await test('staff viewing as someone neither read nor write the shared newest save', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        { ...page('dark', 5, 77), viewingAs: { name: 'Sam' } },
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, []);
    assert.equal(storage.has('appearance-newest'), false);
});

await test('a fresh page load takes the server’s mode even when storage holds a newer version, and later saves apply', () => {
    reset();
    // The account's count went back down (a restored backup): storage still has version 10.
    storage.set(
        'appearance-newest',
        JSON.stringify({ 1: { version: 10, mode: 'dark' } }),
    );
    let browser = 'light';
    const applied = [];
    follow(
        page('light', 5, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );
    assert.deepEqual(applied, []);
    assert.deepEqual(JSON.parse(storage.get('appearance-newest'))[1], {
        version: 5,
        mode: 'light',
    });

    visit('success', page('dark', 6, 1));
    assert.deepEqual(applied, ['dark']);
});

await test('a page from history is not fresh: it still loses to a newer stored version', () => {
    reset();
    storage.set(
        'appearance-newest',
        JSON.stringify({ 1: { version: 10, mode: 'dark' } }),
    );
    const a = tab(page('dark', 10, 1));
    a.sync(page('light', 5, 1));
    assert.deepEqual(a.state.applied, []);
    a.sync(page('light', 5, 1), true);
    assert.deepEqual(a.state.applied, ['light']);
});

await test('storage that lags behind the tab is written again on the next page', () => {
    reset();
    const a = tab(page('dark', 3, 1));
    storage = new Map();
    a.sync(page('dark', 3, 1));
    assert.deepEqual(JSON.parse(storage.get('appearance-newest'))[1], {
        version: 3,
        mode: 'dark',
    });
});
