import assert from 'node:assert/strict';
import test from 'node:test';
import {
    AWAY_AFTER,
    BACKOFF_CAP_MS,
    BACK_AFTER,
    POLL_MS,
    RELOAD_JITTER_MS,
    SLOW_AFTER_MS,
    SUSPECT_AWAY_MS,
    SUSPECT_WATCH_MS,
    WATCH_MS,
    backoffDelay,
    reloadDelay,
    createKeptError,
    createPanelWatch,
    formatElapsed,
    isAwayStatus,
    reloadHref,
    hidesErrorPage,
    pingPanel,
    replyMayBeLost,
} from '../../resources/js/lib/panelHealth.ts';

// A panel that answers from a script of true (OK) and false (away).
function harness(answers = []) {
    const clock = { at: 1_000_000 };
    const seen = {
        recovered: 0,
        states: [],
        offline: false,
        asked: 0,
        probes: [],
    };
    const queue = [...answers];
    const watch = createPanelWatch({
        probe: async () => {
            seen.asked++;

            return queue.length ? queue.shift() : true;
        },
        offline: () => seen.offline,
        onProbe: (answered) => seen.probes.push(answered),
        onRecovered: () => seen.recovered++,
        onChange: (state) => seen.states.push(state.phase),
        now: () => clock.at,
    });
    const rounds = async (n, step = 3_000) => {
        for (let i = 0; i < n; i++) {
            clock.at += step;
            await watch.tick();
        }
    };

    return { watch, clock, seen, queue, rounds };
}

await test('only a plain OK counts as the panel answering', async () => {
    const answer =
        (status, ok = status < 400, body = { ok: true }) =>
        async () => ({ ok, status, json: async () => body });
    assert.equal(await pingPanel(answer(200), 50), true);
    assert.equal(await pingPanel(answer(503), 50), false);
    assert.equal(await pingPanel(answer(530), 50), false);
    // A proxy's sign-in or maintenance page can answer 200 too: not the panel.
    assert.equal(
        await pingPanel(
            async () => ({
                ok: true,
                status: 200,
                json: async () => {
                    throw new SyntaxError('Unexpected token <');
                },
            }),
            50,
        ),
        false,
    );
    assert.equal(await pingPanel(answer(200, true, { ok: false }), 50), false);
    assert.equal(await pingPanel(answer(200, true, {}), 50), false);
    assert.equal(await pingPanel(answer(200, true, null), 50), false);
    assert.equal(await pingPanel(answer(200, true, 'ok'), 50), false);
    assert.equal(await pingPanel(answer(0, false), 50), false);
    assert.equal(
        await pingPanel(async () => {
            throw new TypeError('Failed to fetch');
        }, 50),
        false,
    );
});

await test('a health check that hangs gives up at the timeout', async () => {
    const hang = (_url, { signal }) =>
        new Promise((_resolve, reject) =>
            signal.addEventListener('abort', () =>
                reject(new DOMException('Aborted', 'AbortError')),
            ),
        );
    assert.equal(await pingPanel(hang, 20), false);
});

await test('the health check is never cached and keeps the page’s cookies', async () => {
    let options;
    await pingPanel(async (_url, init) => {
        options = init;

        return { ok: true, json: async () => ({ ok: true }) };
    }, 50);
    assert.equal(options.cache, 'no-store');
    // Behind a proxy that signs people in with a cookie, a probe without it is turned away.
    assert.equal(options.credentials, 'same-origin');
});

await test('proxy and tunnel statuses count as the panel being away', () => {
    for (const status of [502, 503, 504, 520, 522, 524, 530]) {
        assert.equal(isAwayStatus(status), true, String(status));
    }
    for (const status of [200, 302, 401, 403, 404, 419, 422, 500, 501]) {
        assert.equal(isAwayStatus(status), false, String(status));
    }
});

await test('only a proxy’s own "upstream is down" statuses keep the error page off the screen', () => {
    for (const status of [502, 520, 522, 523, 525, 530]) {
        assert.equal(hidesErrorPage(status), true, String(status));
    }
    // A timeout can come from a healthy panel, and a 503 can be its own page.
    for (const status of [200, 500, 503, 504, 524]) {
        assert.equal(hidesErrorPage(status), false, String(status));
    }
});

await test('nothing is shown while the panel keeps answering', async () => {
    const { watch, rounds, seen } = harness();
    watch.suspect();
    await rounds(1);
    assert.equal(watch.state().phase, 'idle');
    assert.equal(watch.active(), false);
    assert.equal(seen.recovered, 0);
});

await test('one missed answer is not a restart', async () => {
    const { watch, rounds } = harness([false, true]);
    watch.suspect();
    await rounds(2);
    assert.equal(watch.state().phase, 'idle');
});

await test('missing answers in a row show the screen, answers in a row reload', async () => {
    const { watch, rounds, seen } = harness([false, false, false, true, true]);
    watch.arm();
    await rounds(AWAY_AFTER);
    assert.equal(watch.state().phase, 'away');
    assert.ok(watch.state().since !== null);
    await rounds(1);
    assert.equal(seen.recovered, 0);
    await rounds(BACK_AFTER);
    assert.equal(watch.state().phase, 'back');
    assert.equal(seen.recovered, 1);
    assert.equal(watch.active(), false);
});

await test('a single answer between misses does not reload', async () => {
    const { watch, rounds, seen } = harness([
        false,
        false,
        true,
        false,
        true,
        true,
    ]);
    watch.arm();
    await rounds(5);
    assert.equal(seen.recovered, 0);
    assert.equal(watch.state().phase, 'away');
    await rounds(1);
    assert.equal(seen.recovered, 1);
});

await test('a restart that was started is watched for a while, then dropped', async () => {
    const { watch, rounds, clock } = harness();
    watch.arm();
    await rounds(3);
    assert.equal(watch.state().phase, 'watching');
    clock.at += WATCH_MS;
    await watch.tick();
    assert.equal(watch.state().phase, 'idle');
});

await test('a restart that was started shows the screen once the panel goes away', async () => {
    const { watch, rounds } = harness([true, true, false, false]);
    watch.arm();
    await rounds(3);
    assert.equal(watch.state().phase, 'watching');
    await rounds(1);
    assert.equal(watch.state().phase, 'away');
});

await test('the hint shows after ten minutes and polling carries on', async () => {
    const { watch, rounds, clock, queue } = harness([false, false]);
    watch.arm();
    await rounds(2);
    assert.equal(watch.state().slow, false);
    // Ten minutes from the first miss.
    const since = watch.state().since;
    clock.at = since + SLOW_AFTER_MS - 1_000;
    assert.equal(watch.state().slow, false);
    clock.at = since + SLOW_AFTER_MS;
    assert.equal(watch.state().slow, true);
    queue.push(false, false);
    await rounds(2);
    assert.equal(watch.state().phase, 'away');
    assert.equal(watch.active(), true);
});

await test('"Try again" reloads at once when the panel answers, and says so when it does not', async () => {
    const { watch, queue, seen } = harness([false, false]);
    watch.arm();
    await watch.tick();
    await watch.tick();
    assert.equal(watch.state().phase, 'away');

    queue.push(false);
    await watch.retry();
    assert.equal(watch.state().retryFailed, true);
    assert.equal(watch.state().checking, false);
    assert.equal(seen.recovered, 0);

    queue.push(true);
    await watch.retry();
    assert.equal(seen.recovered, 1);
    assert.equal(watch.state().phase, 'back');
});

await test('it does not ask again while an ask is still out', async () => {
    let asked = 0;
    let release;
    const watch = createPanelWatch({
        probe: () => {
            asked++;

            return new Promise((resolve) => (release = resolve));
        },
        onRecovered: () => {},
    });
    watch.suspect();
    const first = watch.tick();
    await watch.tick();
    assert.equal(asked, 1);
    release(true);
    await first;
});

await test('the time away reads as minutes and seconds', () => {
    assert.equal(formatElapsed(0), '0:00');
    assert.equal(formatElapsed(42_900), '0:42');
    assert.equal(formatElapsed(65_000), '1:05');
    assert.equal(formatElapsed(12 * 60_000 + 5_000), '12:05');
    assert.equal(formatElapsed(3_723_000), '1:02:03');
    assert.equal(formatElapsed(-5), '0:00');
});

await test('a page whose own request failed waits longer before showing the screen', async () => {
    const { watch, rounds } = harness(Array(20).fill(false));
    watch.suspect();
    await rounds(AWAY_AFTER);
    assert.equal(watch.state().phase, 'watching');
    await rounds(Math.floor(SUSPECT_AWAY_MS / 3_000) - AWAY_AFTER);
    assert.equal(watch.state().phase, 'watching');
    await rounds(1);
    assert.equal(watch.state().phase, 'away');
    // Counted from the first miss, not from when it was decided.
    assert.ok(watch.state().since < 1_000_000 + SUSPECT_AWAY_MS);
});

await test('a restart the page started shows the screen without that wait, even after a suspect', async () => {
    const { watch, rounds } = harness([false, false]);
    watch.suspect();
    watch.arm();
    await rounds(AWAY_AFTER);
    assert.equal(watch.state().phase, 'away');
});

await test('a flaky connection that answers now and then never shows the screen', async () => {
    const { watch, rounds } = harness([
        false,
        false,
        false,
        true,
        false,
        false,
        false,
        true,
    ]);
    watch.suspect();
    await rounds(8);
    assert.equal(watch.state().phase, 'idle');
});

await test('nothing is asked or counted while the browser is offline', async () => {
    const { watch, rounds, seen } = harness(Array(20).fill(false));
    watch.arm();
    seen.offline = true;
    await rounds(10);
    assert.equal(seen.asked, 0);
    assert.equal(watch.state().phase, 'watching');
    seen.offline = false;
    await rounds(1);
    assert.equal(watch.state().phase, 'watching');
});

await test('misses from before the connection came back are forgotten', async () => {
    const { watch, rounds } = harness([false, false]);
    watch.arm();
    await rounds(1);
    watch.reset();
    await rounds(1);
    assert.equal(watch.state().phase, 'watching');
});

await test('misses either side of a long sleep do not add up', async () => {
    const { watch, rounds, clock } = harness([false, false]);
    watch.arm();
    await rounds(1);
    // A nap inside the watch: the first miss after it is counted from scratch.
    clock.at += 60_000;
    await watch.tick();
    assert.equal(watch.state().phase, 'watching');
});

await test('Reload goes to the page itself, without a #fragment that would only jump to it', () => {
    assert.equal(
        reloadHref('https://panel.example.com/acme/settings/general#updates'),
        'https://panel.example.com/acme/settings/general',
    );
    assert.equal(
        reloadHref('https://panel.example.com/acme/updates?view=packages#main'),
        'https://panel.example.com/acme/updates?view=packages',
    );
    assert.equal(
        reloadHref('https://panel.example.com/acme/updates'),
        'https://panel.example.com/acme/updates',
    );
    assert.equal(
        reloadHref('https://panel.example.com/acme/updates#'),
        'https://panel.example.com/acme/updates',
    );
});

await test('each answer is passed on once it is counted, so a kept-back error can be said at the first one', async () => {
    const { watch, rounds, seen } = harness([false, true, true]);
    watch.arm();
    await rounds(3);
    assert.deepEqual(seen.probes, [false, true, true]);
    // Still inside the watch window: the screen did not show, and the answer came at once.
    assert.equal(watch.state().phase, 'watching');
});

await test('nothing is passed on while the browser is offline', async () => {
    const { watch, rounds, seen } = harness();
    watch.arm();
    seen.offline = true;
    await rounds(2);
    assert.deepEqual(seen.probes, []);
});

// The wiring the composable does: an error page kept shut on a 502, the watch,
// and one toast. `answers` is what the health route says, in order.
function wired(answers) {
    const clock = { at: 1_000_000 };
    const toasts = [];
    const kept = createKeptError(() => toasts.push('could not reach'));
    const queue = [...answers];
    const watch = createPanelWatch({
        probe: async () => (queue.length ? queue.shift() : true),
        onProbe: (answered) => kept.answered(answered),
        onChange: (state) => kept.phase(state.phase),
        onRecovered: () => {},
        now: () => clock.at,
    });
    const tick = async () => {
        clock.at += 3_000;
        await watch.tick();
    };

    return { watch, kept, toasts, tick };
}

await test('a lone 502 that kept the error shut says it at the first answer, with no restart armed', async () => {
    const { watch, kept, toasts, tick } = wired([true, true]);
    watch.suspect();
    kept.keep();
    await tick();
    assert.deepEqual(toasts, ['could not reach']);
    assert.equal(watch.state().phase, 'idle');
    await tick();
    assert.deepEqual(toasts, ['could not reach']);
});

await test('the same, inside an armed restart window: said at the first answer, not when the window ends', async () => {
    const { watch, kept, toasts, tick } = wired([true]);
    watch.arm();
    kept.keep();
    await tick();
    assert.deepEqual(toasts, ['could not reach']);
    assert.equal(watch.state().phase, 'watching');
});

await test('a kept error is not said when the panel turns out to be away', async () => {
    const { watch, kept, toasts, tick } = wired([false, false, true, true]);
    watch.arm();
    kept.keep();
    for (let i = 0; i < 4; i++) await tick();
    assert.deepEqual(toasts, []);
    assert.equal(watch.state().phase, 'back');
});

await test('an error is said once per time it was kept, not for every answer', async () => {
    const { watch, kept, toasts, tick } = wired([true, true, true]);
    watch.arm();
    kept.keep();
    await tick();
    await tick();
    kept.keep();
    await tick();
    assert.equal(toasts.length, 2);
});

await test('a restart request whose reply is lost may still have restarted the panel', () => {
    // Nothing came back, or a proxy's page for a panel that is away.
    assert.equal(replyMayBeLost(null), true);
    for (const status of [502, 503, 504, 520, 524, 530]) {
        assert.equal(replyMayBeLost(status), true, String(status));
    }
    // A real answer from the panel is an answer: its error is shown as it was.
    for (const status of [400, 401, 403, 404, 419, 422, 429, 500]) {
        assert.equal(replyMayBeLost(status), false, String(status));
    }
});

await test('a lost reply starts a watch that needs the health route to miss as well', async () => {
    // The panel is fine: the reply was lost for some other reason.
    const fine = harness();
    fine.watch.suspect();
    await fine.rounds(10);
    assert.equal(fine.watch.state().phase, 'idle');
    assert.equal(fine.seen.states.includes('away'), false);

    // The machine hosts the panel: the health route misses for as long as it is rebooting.
    const gone = harness(Array(20).fill(false));
    gone.watch.suspect();
    await gone.rounds(Math.ceil(SUSPECT_AWAY_MS / 3_000) + 1);
    assert.equal(gone.watch.state().phase, 'away');
    await gone.rounds(20);
    assert.equal(gone.seen.recovered, 1);
});

await test('a watch that ran out ends whatever the checks say afterwards', async () => {
    // A restart was started, and the laptop was closed within the five minutes.
    const { watch, clock, seen, rounds } = harness([
        true,
        true,
        ...Array(10).fill(false),
    ]);
    watch.arm();
    await rounds(2, 1_000);
    assert.equal(watch.state().phase, 'watching');

    const askedBefore = seen.asked;

    // Opened hours later: the Wi-Fi is still joining, so the checks miss.
    clock.at += 4 * 60 * 60_000;
    await rounds(6);

    assert.equal(watch.state().phase, 'idle');
    assert.equal(watch.active(), false);
    assert.equal(seen.asked, askedBefore, 'nothing was asked after it ran out');
    assert.equal(seen.recovered, 0, 'the page was not reloaded');
    assert.equal(
        seen.states.includes('away'),
        false,
        'the screen did not show',
    );
    assert.equal(seen.states.includes('back'), false);
});

await test('a check that was out when the watch ran out does not count either', async () => {
    const clock = { at: 5_000_000 };
    const seen = { phases: [], recovered: 0 };
    let release;
    let calls = 0;
    const watch = createPanelWatch({
        probe: () => {
            calls++;

            return calls < 3
                ? Promise.resolve(false)
                : new Promise((resolve) => (release = resolve));
        },
        onRecovered: () => seen.recovered++,
        onChange: (state) => seen.phases.push(state.phase),
        now: () => clock.at,
    });
    watch.arm();
    clock.at += 1_000;
    await watch.tick();
    // The second ask goes out inside the watch and comes back after it.
    const second = watch.tick();
    clock.at += WATCH_MS;
    release?.(false);
    await second;
    assert.equal(watch.state().phase, 'idle');
    assert.equal(seen.phases.includes('away'), false);
});

await test('a watch that ended can be armed again, and counts from then', async () => {
    const { watch, clock, seen, rounds } = harness(Array(20).fill(false));
    watch.arm();
    clock.at += WATCH_MS;
    await rounds(1);
    assert.equal(watch.state().phase, 'idle');

    watch.arm();
    await rounds(2);
    assert.equal(watch.state().phase, 'away');
    assert.equal(seen.recovered, 0);
});

await test('a failed request is looked into for a minute, and one answer ends it', async () => {
    const quiet = harness(Array(40).fill(false));
    quiet.watch.suspect();
    // The health route misses, but the page is not asking for good: it ends.
    quiet.clock.at += SUSPECT_WATCH_MS;
    await quiet.rounds(3);
    assert.equal(quiet.watch.state().phase, 'idle');

    const answered = harness([false, true]);
    answered.watch.suspect();
    await answered.rounds(2);
    assert.equal(answered.watch.state().phase, 'idle');
});

await test('stopping drops the watch, and the screen with it', async () => {
    const { watch, seen, rounds } = harness(Array(5).fill(false));
    watch.arm();
    await rounds(2);
    assert.equal(watch.state().phase, 'away');
    watch.stop();
    assert.equal(watch.state().phase, 'idle');
    assert.equal(watch.state().since, null);
    assert.equal(watch.active(), false);
    await rounds(3);
    assert.equal(seen.recovered, 0);
});

await test('the wait between checks doubles while the panel is away, up to a cap, with jitter', () => {
    const low = () => 0;
    const high = () => 0.999999;
    const ceilings = [3_000, 6_000, 12_000, 24_000, BACKOFF_CAP_MS];
    ceilings.forEach((ceiling, misses) => {
        // From half the ceiling to the ceiling.
        assert.equal(backoffDelay(misses, low), ceiling / 2, `${misses} low`);
        assert.ok(backoffDelay(misses, high) <= ceiling, `${misses} high`);
        assert.ok(backoffDelay(misses, high) > ceiling - 5, `${misses} top`);
    });
    // Past the cap it stays there, however long the panel has been away.
    for (const misses of [5, 6, 50, 10_000]) {
        assert.equal(backoffDelay(misses, low), BACKOFF_CAP_MS / 2);
        assert.ok(backoffDelay(misses, high) <= BACKOFF_CAP_MS);
    }
    // Nonsense counts are not shorter or longer than the ends.
    assert.equal(backoffDelay(-4, low), POLL_MS / 2);
    assert.equal(backoffDelay(Number.NaN, low), POLL_MS / 2);
    // Real randomness stays inside the bounds, and is not all one value.
    const seen = new Set();
    for (let i = 0; i < 200; i++) {
        const wait = backoffDelay(3);
        assert.ok(wait >= 12_000 && wait <= 24_000, String(wait));
        seen.add(wait);
    }
    assert.ok(seen.size > 20, 'jitter spreads the checks');
});

await test('the reload waits a random time up to the jitter, so pages do not reload together', () => {
    assert.equal(
        reloadDelay(() => 0),
        0,
    );
    assert.equal(
        reloadDelay(() => 0.5),
        RELOAD_JITTER_MS / 2,
    );
    assert.ok(reloadDelay(() => 0.999999) < RELOAD_JITTER_MS);
    const seen = new Set();
    for (let i = 0; i < 200; i++) {
        const wait = reloadDelay();
        assert.ok(wait >= 0 && wait < RELOAD_JITTER_MS, String(wait));
        seen.add(wait);
    }
    assert.ok(seen.size > 50, 'reloads are spread out');
});

await test('while the panel is away the next check is later after each miss, and quick again on an answer', async () => {
    const { watch, rounds } = harness([
        false,
        false,
        false,
        false,
        false,
        true,
        false,
    ]);
    const half = (ceiling) => ceiling / 2;
    const low = () => 0;
    watch.arm();
    // Watching: the usual pace.
    assert.equal(watch.nextDelay(low), POLL_MS);
    await rounds(1);
    assert.equal(watch.nextDelay(low), POLL_MS);
    await rounds(1);
    assert.equal(watch.state().phase, 'away');
    assert.equal(watch.nextDelay(low), half(3_000));
    await rounds(1);
    assert.equal(watch.nextDelay(low), half(6_000));
    await rounds(1);
    assert.equal(watch.nextDelay(low), half(12_000));
    await rounds(1);
    assert.equal(watch.nextDelay(low), half(24_000));
    // One answer: confirm it soon.
    await rounds(1);
    assert.equal(watch.nextDelay(low), half(3_000));
    // The connection came back: ask again from the start.
    await rounds(1);
    watch.reset();
    assert.equal(watch.nextDelay(low), half(3_000));
});

await test('"Try again" reloads at once, the panel coming back reloads after the jitter', async () => {
    const manual = [];
    const clock = { at: 9_000_000 };
    let up = false;
    const watch = createPanelWatch({
        probe: async () => up,
        onRecovered: (now) => manual.push(now),
        now: () => clock.at,
    });
    watch.arm();
    for (let i = 0; i < 2; i++) {
        clock.at += 3_000;
        await watch.tick();
    }
    up = true;
    await watch.retry();
    assert.deepEqual(manual, [true]);

    const other = [];
    const second = createPanelWatch({
        probe: async () => up,
        onRecovered: (now) => other.push(now),
        now: () => clock.at,
    });
    up = false;
    second.arm();
    for (let i = 0; i < 2; i++) {
        clock.at += 3_000;
        await second.tick();
    }
    up = true;
    for (let i = 0; i < 2; i++) {
        clock.at += 3_000;
        await second.tick();
    }
    assert.deepEqual(other, [false]);
});

await test('a failed request after a watch ran out starts a fresh one, with the 15 second rule', async () => {
    // A restart was started and the laptop slept past the five minutes, so
    // the overdue ask hasn't run yet when a request fails on the way back up.
    const { watch, clock, seen, rounds } = harness([
        true,
        ...Array(30).fill(false),
    ]);
    watch.arm();
    await rounds(1);
    assert.equal(watch.state().phase, 'watching');
    clock.at += 4 * 60 * 60_000;
    watch.suspect();
    await rounds(2);

    // Two misses 3 s apart are not enough: it is not a restart someone started.
    assert.equal(watch.state().phase, 'watching');
    assert.equal(seen.states.includes('away'), false);
    assert.equal(seen.recovered, 0);

    // The panel really is away: after the 15 s of misses it says so.
    await rounds(Math.ceil(SUSPECT_AWAY_MS / 3_000));
    assert.equal(watch.state().phase, 'away');
});

await test('a failed request after a watch ran out, then answers, does not reload the page', async () => {
    const { watch, clock, seen, rounds } = harness([
        true,
        false,
        false,
        true,
        true,
        true,
    ]);
    watch.arm();
    await rounds(1);
    clock.at += 4 * 60 * 60_000;
    watch.suspect();
    await rounds(5);

    assert.equal(seen.states.includes('away'), false);
    assert.equal(seen.states.includes('back'), false);
    assert.equal(seen.recovered, 0, 'the page was not reloaded');
    assert.equal(watch.state().phase, 'idle');
});
