import assert from 'node:assert/strict';
import test from 'node:test';
import { reloadWait } from '../../resources/js/lib/panelHealth.ts';
import {
    createRestartDriver,
    editionAllows,
    installIf,
    installOnEdition,
    screenShown,
} from '../../resources/js/lib/restartDriver.ts';

// A watch that only writes down what it is asked, and timers that wait to be run.
function harness({ online = true, active = true } = {}) {
    const calls = [];
    const timers = [];
    const seen = { listening: 0, removed: 0, hooks: null, online, active };
    const watch = {
        arm: () => calls.push('arm'),
        suspect: () => calls.push('suspect'),
        reset: () => calls.push('reset'),
        beat: () => {},
        woke: () => calls.push('woke'),
        stop: () => calls.push('stop'),
        retry: async () => {},
        state: () => ({}),
        active: () => seen.active,
        nextDelay: () => 3_000,
        tick: async () => {
            calls.push('tick');
        },
    };
    const driver = createRestartDriver({
        watch,
        online: () => seen.online,
        listen: (hooks) => {
            seen.listening++;
            seen.hooks = hooks;

            return () => seen.removed++;
        },
        setTimer: (run, ms) => {
            const timer = { run, ms, cleared: false };
            timers.push(timer);

            return timer;
        },
        clearTimer: (timer) => (timer.cleared = true),
        every: () => () => {},
    });
    const pending = () => timers.filter((timer) => !timer.cleared);

    return { driver, calls, timers, seen, pending };
}

await test('nothing is asked, scheduled or listened to before the listeners are installed', () => {
    const { driver, calls, timers, seen } = harness();
    driver.watchForRestart();
    driver.suspectRestart();
    assert.deepEqual(calls, []);
    assert.equal(timers.length, 0);
    assert.equal(seen.listening, 0);
    assert.equal(driver.installed(), false);
});

await test('once installed, a restart that was started is watched and asked after the usual wait', () => {
    const { driver, calls, pending, seen } = harness();
    driver.install();
    assert.equal(driver.installed(), true);
    assert.equal(seen.listening, 1);
    driver.watchForRestart();
    assert.deepEqual(calls, ['arm']);
    assert.equal(pending().length, 1);
    assert.equal(pending()[0].ms, 3_000);
});

await test('a failed request starts a look at once, and one is not asked twice at the same time', () => {
    const { driver, calls, pending } = harness();
    driver.install();
    driver.suspectRestart();
    driver.suspectRestart();
    assert.deepEqual(calls, ['suspect', 'suspect']);
    assert.equal(pending().length, 1);
    assert.equal(pending()[0].ms, 300);
});

await test('a failed request counts for nothing while the page is leaving or the browser is offline', () => {
    const { driver, calls, seen, pending } = harness();
    driver.install();
    seen.hooks.leaving(true);
    driver.suspectRestart();
    seen.hooks.leaving(false);
    seen.online = false;
    driver.suspectRestart();
    assert.deepEqual(calls, []);
    assert.equal(pending().length, 0);
    seen.online = true;
    driver.suspectRestart();
    assert.deepEqual(calls, ['suspect']);
});

await test('a failed request told through the listeners is counted the same way', () => {
    const { driver, calls, seen } = harness();
    driver.install();
    seen.hooks.suspect();
    assert.deepEqual(calls, ['suspect']);
    driver.install()();
});

await test('no ask is scheduled when the watch is not active', () => {
    const { driver, pending, seen } = harness({ active: false });
    driver.install();
    driver.watchForRestart();
    assert.equal(pending().length, 0);
    seen.active = true;
    driver.watchForRestart();
    assert.equal(pending().length, 1);
});

await test('the ask runs, then the next one is scheduled while the watch is active', async () => {
    const { driver, calls, timers, seen } = harness();
    driver.install();
    driver.watchForRestart();
    timers[0].run();
    await new Promise((resolve) => setImmediate(resolve));
    assert.deepEqual(calls, ['arm', 'tick']);
    assert.equal(timers.length, 2);
    seen.active = false;
    timers[1].run();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(timers.length, 2, 'nothing more once the watch is over');
});

await test('installing twice and disposing once keeps it on', () => {
    const { driver, seen, calls } = harness();
    const first = driver.install();
    driver.install();
    assert.equal(seen.listening, 1, 'the listeners go on once');
    first();
    assert.equal(driver.installed(), true);
    assert.equal(seen.removed, 0);
    assert.equal(calls.includes('stop'), false);
    driver.watchForRestart();
    assert.deepEqual(calls, ['arm']);
});

await test('disposing twice counts once', () => {
    const { driver, seen } = harness();
    const first = driver.install();
    driver.install();
    first();
    first();
    assert.equal(driver.installed(), true, 'the other install is still there');
    assert.equal(seen.removed, 0);
});

await test('the last dispose takes the listeners off and stops the watch', () => {
    const { driver, calls, seen, pending } = harness();
    const first = driver.install();
    const second = driver.install();
    driver.watchForRestart();
    assert.equal(pending().length, 1);
    first();
    second();
    assert.equal(driver.installed(), false);
    assert.equal(seen.removed, 1);
    assert.equal(calls.filter((call) => call === 'stop').length, 1);
    assert.equal(pending().length, 0, 'the wait for the next ask is dropped');

    // And nothing starts again until it is installed again.
    calls.length = 0;
    driver.watchForRestart();
    driver.suspectRestart();
    assert.deepEqual(calls, []);
    driver.install();
    assert.equal(seen.listening, 2);
});

await test('losing the network drops what was counted and the wait; getting it back counts as a wake and asks again soon', () => {
    const { driver, calls, seen, pending } = harness();
    driver.install();
    driver.watchForRestart();
    assert.equal(pending().length, 1);
    seen.hooks.offline();
    assert.equal(pending().length, 0);
    assert.deepEqual(calls, ['arm', 'reset']);
    seen.hooks.online();
    assert.deepEqual(calls, ['arm', 'reset', 'woke']);
    assert.equal(pending().length, 1);
    assert.equal(pending()[0].ms, 1_000);
});

await test('the edition decides: only a self-hosted panel installs anything', () => {
    for (const props of [
        {},
        { selfHostedEdition: false },
        { selfHostedEdition: undefined },
        { selfHostedEdition: 'true' },
        { selfHostedEdition: 1 },
        { selfHostedEdition: null },
    ]) {
        assert.equal(editionAllows(props), false, JSON.stringify(props));
        let installs = 0;
        const disposer = installOnEdition(props, () => {
            installs++;

            return () => {};
        });
        assert.equal(installs, 0, JSON.stringify(props));
        assert.equal(disposer, undefined);
    }

    let installs = 0;
    const disposer = installOnEdition({ selfHostedEdition: true }, () => {
        installs++;

        return () => {};
    });
    assert.equal(editionAllows({ selfHostedEdition: true }), true);
    assert.equal(installs, 1);
    assert.equal(typeof disposer, 'function');

    assert.equal(
        installIf(false, () => assert.fail('installed')),
        undefined,
    );
});

await test('a false flag leaves the driver off', () => {
    const { driver, calls, seen } = harness();
    installOnEdition({ selfHostedEdition: false }, () => driver.install());
    driver.watchForRestart();
    driver.suspectRestart();
    assert.equal(driver.installed(), false);
    assert.equal(seen.listening, 0);
    assert.deepEqual(calls, []);
});

await test('the screen is only up where its listeners are on', () => {
    for (const phase of ['away', 'back']) {
        assert.equal(screenShown(true, phase), true, phase);
        assert.equal(screenShown(false, phase), false, phase);
    }
    for (const phase of ['idle', 'watching']) {
        assert.equal(screenShown(true, phase), false, phase);
    }
});

await test('someone who pressed "Try again" does not wait to reload, the rest wait their random time', () => {
    assert.equal(
        reloadWait(true, () => 0.9),
        0,
    );
    assert.equal(
        reloadWait(false, () => 0),
        0,
    );
    assert.equal(
        reloadWait(false, () => 0.5),
        2_500,
    );
    assert.ok(reloadWait(false, () => 0.999) > 0);
});

await test('an ask that was out when the listeners came off does not schedule another', async () => {
    const calls = [];
    const timers = [];
    let finish;
    const watch = {
        arm: () => {},
        suspect: () => {},
        reset: () => {},
        beat: () => {},
        woke: () => {},
        stop: () => {},
        retry: async () => {},
        state: () => ({}),
        active: () => true,
        nextDelay: () => 3_000,
        tick: () => new Promise((resolve) => (finish = resolve)),
    };
    const driver = createRestartDriver({
        watch,
        listen: () => () => {},
        setTimer: (run, ms) => {
            const timer = { run, ms, cleared: false };
            timers.push(timer);
            calls.push('timer');

            return timer;
        },
        clearTimer: (timer) => (timer.cleared = true),
    });
    const dispose = driver.install();
    driver.watchForRestart();
    timers[0].run();
    dispose();
    finish();
    await new Promise((resolve) => setImmediate(resolve));
    assert.equal(timers.length, 1, 'no new wait after the listeners came off');
});
