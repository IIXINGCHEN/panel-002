import assert from 'node:assert/strict';
import test from 'node:test';

import {
    followSavedAppearance,
    savedAppearanceSync,
    savedAppearance,
    storedWhileShown,
} from '../../resources/js/lib/savedAppearance.ts';

// Inertia loads as on a server, then listens on the document once there's a window.
globalThis.window = new EventTarget();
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

// The browser tells every other tab of the same origin when a tab changes localStorage,
// and the tab that changed it hears nothing, so only the tab under test is followed here.
function otherTabSaves(mode) {
    storage.set('appearance', mode);
    window.dispatchEvent(
        Object.assign(new Event('storage'), {
            key: 'appearance',
            newValue: mode,
        }),
    );
}

await test('a second tab shows the mode that another tab saved, without a new page', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        page('light', 1, 1),
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    // Tab A saves dark mode: the shared storage now holds it, so what tab B compares
    // a page against (the stored mode) is already dark while tab B still shows light.
    otherTabSaves('dark');
    assert.deepEqual(applied, ['dark']);

    // The page that save brings later is the mode tab B shows already.
    visit('success', page('dark', 2, 1));
    assert.deepEqual(applied, ['dark']);

    otherTabSaves('system');
    assert.deepEqual(applied, ['dark', 'system']);
});

await test('only a stored light, dark or system mode moves a second tab, and not after it stopped following', () => {
    reset();
    const applied = [];
    const stop = follow(
        page('light', 1, 1),
        () => 'light',
        (mode) => applied.push(mode),
    );

    // Other keys, a cleared storage and a corrupt value are left alone.
    storage.set('appearance', 'purple');
    const other = (key, newValue) =>
        window.dispatchEvent(
            Object.assign(new Event('storage'), { key, newValue }),
        );
    other('appearance-newest', 'dark');
    other('appearance', null);
    other('appearance', 'purple');
    other(null, null);
    assert.deepEqual(applied, []);

    stop();
    otherTabSaves('dark');
    assert.deepEqual(applied, []);
});

await test('staff viewing as someone follow their own browser’s mode and write nothing', () => {
    reset();
    let browser = 'light';
    const applied = [];
    follow(
        { ...page('light', 5, 77), viewingAs: { name: 'Sam' } },
        () => browser,
        (mode) => {
            applied.push(mode);
            browser = mode;
        },
    );

    otherTabSaves('dark');
    assert.deepEqual(applied, ['dark']);
    assert.equal(storage.has('appearance-newest'), false);
    assert.deepEqual([...storage.keys()], ['appearance']);
});

// A tab wired as in production: it compares a page with the mode it shows against what
// storage holds, and applying a mode writes storage, unless its own save is in flight.
function productionTab(initial) {
    const tab = {
        shown: storage.get('appearance') ?? 'system',
        saving: 0,
        applied: [],
    };
    const current = () =>
        storedWhileShown(
            () => storage.get('appearance') ?? null,
            () => tab.shown,
        );
    follow(
        initial,
        current,
        (mode) => {
            if (tab.saving === 0) {
                tab.shown = mode;
                storage.set('appearance', mode);
                tab.applied.push(mode);
            }
        },
        // A mode another tab saved is already in storage: show it, write nothing.
        (mode) => {
            if (tab.saving === 0) {
                tab.shown = mode;
                tab.applied.push(mode);
            }
        },
    );
    tab.applied.length = 0;

    return tab;
}

await test('a tab that dropped another tab’s save while its own was in flight catches up on its next page', () => {
    reset();
    storage.set('appearance', 'light');
    const b = productionTab(page('light', 1, 1));

    // Tab B picks dark and is still saving it...
    b.saving = 1;
    b.shown = 'dark';
    storage.set('appearance', 'dark');

    // ...when tab A saves light: B hears it and keeps its own pick until it has saved.
    otherTabSaves('light');
    assert.deepEqual(b.applied, []);
    assert.equal(b.shown, 'dark');

    // B's own save comes back with the account's newest mode, light. Still saving: kept.
    visit('success', page('light', 3, 1));
    b.saving = 0;
    assert.equal(b.shown, 'dark');

    // The next page equals what storage holds, but not what B shows, so B catches up.
    visit('navigate', page('light', 3, 1));
    assert.deepEqual(b.applied, ['light']);
    assert.equal(b.shown, 'light');
});

await test('a tab that never heard another tab’s save catches up on its next page', () => {
    reset();
    storage.set('appearance', 'light');
    const b = productionTab(page('light', 1, 1));

    // Tab A saved dark and wrote storage; no event reached B (a page restored from cache).
    storage.set('appearance', 'dark');
    visit('navigate', page('dark', 2, 1));
    assert.deepEqual(b.applied, ['dark']);
    assert.equal(b.shown, 'dark');

    // Once it shows the saved mode, more pages leave it alone.
    visit('success', page('dark', 2, 1));
    assert.deepEqual(b.applied, ['dark']);
});

// Two tabs of one browser, each with its own window. The browser queues a storage event
// for every other tab when a tab changes the stored value, and a tab in the background
// handles them later, so the events are delivered when the test says so.
const queue = [];
const browserTabs = [];

function writeStorage(from, mode) {
    const before = storage.get('appearance');
    storage.set('appearance', mode);
    from.writes.push(mode);

    // Setting the value it already holds fires nothing.
    if (before !== mode) {
        browserTabs
            .filter((other) => other !== from)
            .forEach((other) => queue.push({ tab: other, newValue: mode }));
    }
}

/** Handles the queued events and says whether it ran out of them (it gives up on a loop). */
function deliverEvents(limit = 40) {
    for (let n = 0; queue.length > 0 && n < limit; n++) {
        const { tab, newValue } = queue.shift();
        tab.heard++;
        withWindow(tab.window, () =>
            tab.window.dispatchEvent(
                Object.assign(new Event('storage'), {
                    key: 'appearance',
                    newValue,
                }),
            ),
        );
    }

    return queue.length === 0;
}

function withWindow(own, run) {
    const outer = globalThis.window;
    globalThis.window = own;
    try {
        return run();
    } finally {
        globalThis.window = outer;
    }
}

function browserTab(initial) {
    const tab = {
        window: new EventTarget(),
        shown: storage.get('appearance') ?? 'system',
        saving: 0,
        heard: 0,
        writes: [],
    };
    const current = () =>
        storedWhileShown(
            () => storage.get('appearance') ?? null,
            () => tab.shown,
        );
    const stop = withWindow(tab.window, () =>
        followSavedAppearance(
            initial,
            current,
            (mode) => {
                if (tab.saving === 0) {
                    tab.shown = mode;
                    writeStorage(tab, mode);
                }
            },
            (mode) => {
                if (tab.saving === 0) {
                    tab.shown = mode;
                }
            },
        ),
    );
    tabs.push(() => withWindow(tab.window, stop));
    browserTabs.push(tab);
    tab.pick = (mode) => {
        tab.shown = mode;
        writeStorage(tab, mode);
    };

    return tab;
}

const resetBrowser = () => {
    reset();
    queue.length = 0;
    browserTabs.length = 0;
};

await test('a background tab that gets queued changes ends on what storage holds and writes nothing back', () => {
    resetBrowser();
    storage.set('appearance', 'light');
    const a = browserTab(page('light', 1, 1));
    const b = browserTab(page('light', 1, 1));

    // Tab A picked dark and then light while tab B was in the background: both events
    // wait in B's queue, and storage already holds light.
    queue.push({ tab: b, newValue: 'dark' }, { tab: b, newValue: 'light' });
    assert.equal(deliverEvents(), true);

    assert.equal(b.shown, 'light');
    assert.deepEqual(b.writes, []);
    assert.equal(storage.get('appearance'), 'light');

    // Nothing went back to tab A, so nothing is left to repeat.
    assert.equal(a.heard, 0);
    assert.equal(a.shown, 'light');
    assert.equal(b.heard, 2);
});

await test('an event that is older than what storage holds can’t move a tab off the stored mode', () => {
    resetBrowser();
    storage.set('appearance', 'light');
    const b = browserTab(page('light', 1, 1));

    queue.push({ tab: b, newValue: 'dark' });
    assert.equal(deliverEvents(), true);

    assert.equal(b.shown, 'light');
    assert.deepEqual(b.writes, []);
});

await test('two View as tabs that change the mode quickly settle without a save guard', () => {
    resetBrowser();
    storage.set('appearance', 'light');
    const viewingAs = (props) => ({ ...props, viewingAs: { name: 'Sam' } });
    const a = browserTab(viewingAs(page('light', 5, 77)));
    const b = browserTab(viewingAs(page('light', 5, 77)));

    // Nothing is saving on the server while viewing as someone, so each pick applies.
    a.pick('dark');
    a.pick('light');
    assert.equal(deliverEvents(), true);

    assert.equal(a.shown, 'light');
    assert.equal(b.shown, 'light');
    assert.equal(storage.get('appearance'), 'light');

    // Tab B only showed what A stored: it wrote nothing and sent nothing back.
    assert.deepEqual(b.writes, []);
    assert.equal(a.heard, 0);
    assert.deepEqual([...storage.keys()], ['appearance']);
});
