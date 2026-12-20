/**
 * Knowing when the panel itself is away, for the restarting screen.
 *
 * The panel can't tell which machine hosts it, so nothing here assumes one.
 * After a restart the page started, or a request that failed like the panel
 * was gone, the health route is asked every few seconds. Only
 * when it stops answering twice in a row is the panel called restarting, and
 * only when it answers twice in a row again is the page reloaded, unless that
 * would throw away what the user typed. Anything that isn't a plain OK counts as still away: a refused connection, a timeout,
 * a 5xx from the panel's proxy, or the 52x pages a tunnel serves.
 */

/**
 * The panel's health route, on whatever host the page is open on. Not Laravel's
 * /up, which a workspace named "up" would answer, and not /health, which a
 * custom domain's status page can be saved at. A path can't start with an
 * underscore, so nothing saved can take this one.
 */
export const HEALTH_PATH = '/_health';
export const POLL_MS = 3_000;
/**
 * While the panel is away, each ask that is missed makes the next one wait
 * twice as long, up to this. A panel coming back isn't hit by every open page
 * at the same pace, and a long outage isn't asked every few seconds.
 */
export const BACKOFF_CAP_MS = 30_000;
/** The page reloads after a random wait up to this, so open pages don't all arrive at once. */
export const RELOAD_JITTER_MS = 5_000;
export const TIMEOUT_MS = 4_000;
/** Answers in a row that mean the panel is back. */
export const BACK_AFTER = 2;
/** Misses in a row that mean the panel is away, not one request that failed. */
export const AWAY_AFTER = 2;
/**
 * A page whose own request failed has to see the panel away for this long
 * before the screen shows: a flaky connection or a wake from sleep misses a
 * few answers too, and the reload that follows would lose what's typed. A
 * restart the page started has no such wait.
 */
export const SUSPECT_AWAY_MS = 15_000;
/** After this long a hint and a way to check again appear. Polling goes on. */
export const SLOW_AFTER_MS = 10 * 60_000;
/** How long a restart someone started is watched for, in case it comes late. */
export const WATCH_MS = 5 * 60_000;
/**
 * How long a failed request is looked into for. Past it the watch ends, so a
 * panel that never answers doesn't keep it going: it is long enough for
 * SUSPECT_AWAY_MS of misses.
 */
export const SUSPECT_WATCH_MS = 60_000;
/** The clock jumped further than this between two looks: the device slept. */
export const SLEPT_MS = 20_000;
/**
 * After a sleep, or the network coming back, misses don't count for this long:
 * the Wi-Fi is still finding its way, and that says nothing about the panel.
 */
export const SETTLE_MS = 30_000;

/**
 * How long to wait before the next ask while the panel is away, after `misses`
 * asks in a row went unanswered: POLL_MS, doubled for each, up to
 * BACKOFF_CAP_MS, then a random point in its upper half. `random` returns a
 * number from 0 up to but not including 1.
 */
export function backoffDelay(
    misses: number,
    random: () => number = Math.random,
): number {
    const doublings = Number.isFinite(misses)
        ? Math.min(Math.max(Math.floor(misses), 0), 16)
        : 0;
    const ceiling = Math.min(BACKOFF_CAP_MS, POLL_MS * 2 ** doublings);

    return Math.round(ceiling / 2 + (random() * ceiling) / 2);
}

/** How long to wait before reloading once the panel is back: 0 up to RELOAD_JITTER_MS. */
export function reloadDelay(random: () => number = Math.random): number {
    return Math.floor(random() * RELOAD_JITTER_MS);
}

/** The wait before the reload: none for someone who pressed "Try again". */
export function reloadWait(
    manual: boolean,
    random: () => number = Math.random,
): number {
    return manual ? 0 : reloadDelay(random);
}

/** The statuses a proxy or tunnel answers with while the panel behind it is away. */
export function isAwayStatus(status: number): boolean {
    return (
        status === 502 ||
        status === 503 ||
        status === 504 ||
        (status >= 520 && status <= 530)
    );
}

/**
 * Whether the answer to a restart request (its HTTP status, or null when
 * nothing came back) says the restart may have happened anyway. A machine that
 * hosts the panel can go down before the reply gets out, so a lost connection
 * or a proxy's "away" page isn't proof the request failed. A real error reply
 * from the panel (a 4xx, a 500) is, and keeps showing its own error.
 */
export function replyMayBeLost(status: number | null): boolean {
    return status === null || isAwayStatus(status);
}

/**
 * The statuses only a proxy or tunnel in front of the panel sends, and that say
 * its upstream is down, so the error page behind them is the raw one the
 * restarting screen replaces. Not 504 or 524, a timeout a healthy panel can
 * also cause, nor 503, which can be the panel's own page.
 */
export function hidesErrorPage(status: number): boolean {
    return status === 502 || (status >= 520 && status <= 530 && status !== 524);
}

/**
 * Where "Reload" goes: this page without its #fragment. With one, a link to the
 * same address only jumps to the fragment and the page isn't loaded again.
 */
export function reloadHref(href: string): string {
    return href.split('#')[0];
}

/**
 * One ask of the health route: true only for the panel's own `{"ok": true}`,
 * within the timeout. A 200 that isn't that, such as a proxy's sign-in or
 * maintenance page, is not the panel.
 */
export async function pingPanel(
    fetcher: typeof fetch = (...args) => fetch(...args),
    timeoutMs: number = TIMEOUT_MS,
    path: string = HEALTH_PATH,
): Promise<boolean> {
    const controller = new AbortController();
    const timer = setTimeout(() => controller.abort(), timeoutMs);
    try {
        const response = await fetcher(path, {
            cache: 'no-store',
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        });

        if (!response.ok) return false;

        const body: unknown = await response.json();

        return (
            typeof body === 'object' &&
            body !== null &&
            (body as { ok?: unknown }).ok === true
        );
    } catch {
        return false;
    } finally {
        clearTimeout(timer);
    }
}

export type WatchPhase = 'idle' | 'watching' | 'away' | 'back';

export type WatchState = {
    phase: WatchPhase;
    /** When the panel was first found away, in ms. */
    since: number | null;
    /** Away for a long while: show the hint and the button. */
    slow: boolean;
    /** The last "Try again" found the panel still away. */
    retryFailed: boolean;
    /** A "Try again" is being answered. */
    checking: boolean;
};

export type PanelWatch = {
    /** A restart was started: watch for the panel going away for a while. */
    arm(): void;
    /** A request failed like the panel was away: find out. */
    suspect(): void;
    /** One round of asking. The driver calls it after `nextDelay()` while `active()`. */
    tick(): Promise<void>;
    /** How long to wait before the next round: POLL_MS, or longer while the panel is away. */
    nextDelay(random?: () => number): number;
    /** Forget the misses so far: the connection went. */
    reset(): void;
    /** Look at the clock, every few seconds: a jump in it means the device slept. */
    beat(): void;
    /** The device woke, or the network came back: that is not a restart. */
    woke(): void;
    /** The page no longer shows the screen: drop the watch and what it counted. */
    stop(): void;
    /** The "Try again" button: ask now, and reload if the panel answers. */
    retry(): Promise<void>;
    active(): boolean;
    state(): WatchState;
};

type Options = {
    probe: () => Promise<boolean>;
    /** `manual` is true when someone pressed "Try again": reload at once. */
    onRecovered: (manual: boolean) => void;
    /** True when reloading would throw away what the user typed. */
    keepPage?: () => boolean;
    /** The panel is back and the page was left as it is, because of that. */
    onKept?: () => void;
    onChange?: (state: WatchState) => void;
    now?: () => number;
    /** True while the browser itself has no network: nothing is asked, nothing counts as a miss. */
    offline?: () => boolean;
    /** After each ask, once it's counted: whether the panel answered. */
    onProbe?: (answered: boolean) => void;
};

export function createPanelWatch({
    probe,
    onRecovered,
    keepPage = () => false,
    onKept = () => {},
    onChange = () => {},
    now = Date.now,
    offline = () => false,
    onProbe = () => {},
}: Options): PanelWatch {
    let phase: WatchPhase = 'idle';
    let since: number | null = null;
    let watchUntil = 0;
    let misses = 0;
    let firstMiss = 0;
    let strict = false;
    let lastAsk = 0;
    let answers = 0;
    let awayMisses = 0;
    let retryFailed = false;
    let checking = false;
    let busy = false;
    let lastBeat = 0;
    let settleUntil = 0;
    let slept = false;

    function state(): WatchState {
        return {
            phase,
            since,
            slow:
                phase === 'away' &&
                since !== null &&
                now() - since >= SLOW_AFTER_MS,
            retryFailed,
            checking,
        };
    }

    function changed(): void {
        onChange(state());
    }

    function start(until: number, careful: boolean): void {
        // A watch that ran out is over, even if no ask has noticed yet: a new
        // one starts from scratch, with the rules of what started it.
        if (expired()) phase = 'idle';
        watchUntil = Math.max(watchUntil, until);
        if (phase === 'idle') {
            phase = 'watching';
            misses = 0;
            answers = 0;
            strict = careful;
            changed();
        } else if (phase === 'watching' && !careful) {
            strict = false;
        }
    }

    function recovered(manual: boolean): void {
        // Never a reload over unsaved input: the screen goes, the page stays.
        if (keepPage()) {
            watchUntil = 0;
            since = null;
            end();
            onKept();

            return;
        }
        phase = 'back';
        changed();
        onRecovered(manual);
    }

    function end(): void {
        phase = 'idle';
        misses = 0;
        changed();
    }

    // A watch is for a while. A page left asleep past it asks again later with
    // nothing to say about a restart: whatever it hears then, it is not one.
    function expired(): boolean {
        return phase === 'watching' && now() >= watchUntil;
    }

    function woke(): void {
        slept = true;
        settleUntil = now() + SETTLE_MS;
        misses = 0;
        awayMisses = 0;
    }

    // An answer, or a restart the panel accepted: the connection works.
    function connected(): void {
        slept = false;
        settleUntil = 0;
    }

    function record(answered: boolean): void {
        if (answered) connected();
        if (expired()) {
            end();

            return;
        }
        if (phase === 'watching') {
            if (answered) {
                misses = 0;
                // A failed request alone is over once the panel answers.
                if (strict) end();

                return;
            }
            if (now() < settleUntil) return;
            if (misses === 0) firstMiss = now();
            misses++;
            if (
                misses >= AWAY_AFTER &&
                now() - firstMiss >= (strict || slept ? SUSPECT_AWAY_MS : 0)
            ) {
                phase = 'away';
                since = firstMiss;
                answers = 0;
                awayMisses = 0;
                changed();
            }

            return;
        }

        if (phase === 'away') {
            answers = answered ? answers + 1 : 0;
            awayMisses = answered ? 0 : awayMisses + 1;
            if (answers >= BACK_AFTER) {
                recovered(false);

                return;
            }
            changed();
        }
    }

    return {
        arm() {
            connected();
            start(now() + WATCH_MS, false);
        },
        suspect: () => start(now() + SUSPECT_WATCH_MS, true),
        reset() {
            misses = 0;
            awayMisses = 0;
        },
        beat() {
            const at = now();
            if (lastBeat !== 0 && at - lastBeat > SLEPT_MS) woke();
            lastBeat = at;
        },
        woke,
        stop() {
            lastBeat = 0;
            connected();
            watchUntil = 0;
            answers = 0;
            awayMisses = 0;
            retryFailed = false;
            checking = false;
            since = null;
            if (phase !== 'idle') end();
        },
        nextDelay: (random = Math.random) =>
            phase === 'away' ? backoffDelay(awayMisses, random) : POLL_MS,
        async tick() {
            if (busy || (phase !== 'watching' && phase !== 'away')) return;
            if (expired()) {
                end();

                return;
            }
            if (offline()) return;
            // Asked again much later than it should have been: the device was
            // asleep, and what it missed then says nothing about the panel.
            if (lastAsk !== 0 && now() - lastAsk > POLL_MS * 3) misses = 0;
            lastAsk = now();
            busy = true;
            try {
                const answered = await probe();
                // An ask that took this long was out while the device slept.
                if (now() - lastAsk > SLEPT_MS) woke();
                // Before it's counted: counting can end the watch, and whoever
                // listens should hear this answer while it still counts.
                onProbe(answered);
                record(answered);
            } finally {
                busy = false;
            }
        },
        async retry() {
            if (phase !== 'away' || checking) return;
            checking = true;
            retryFailed = false;
            changed();
            const answered = await probe();
            checking = false;
            if (answered && phase === 'away') {
                recovered(true);

                return;
            }
            retryFailed = !answered;
            changed();
        },
        active: () => phase === 'watching' || phase === 'away',
        state,
    };
}

/**
 * An error page kept from opening on the guess that the panel is away. If the
 * panel answers the health route first, the error is said after all (`say`),
 * once. If it turns out to be away or back, the restarting screen has taken
 * the error's place and there is nothing to say.
 */
export function createKeptError(say: () => void): {
    keep(): void;
    kept(): boolean;
    answered(answered: boolean): void;
    phase(phase: WatchPhase): void;
} {
    let kept = false;

    return {
        keep: () => (kept = true),
        kept: () => kept,
        answered(answered) {
            if (!answered || !kept) return;
            kept = false;
            say();
        },
        phase(phase) {
            if (phase === 'away' || phase === 'back') kept = false;
        },
    };
}

/** How long the panel has been away, as 0:42 or 12:05 (or 1:02:03). */
export function formatElapsed(ms: number): string {
    const total = Math.max(0, Math.floor(ms / 1000));
    const hours = Math.floor(total / 3600);
    const minutes = Math.floor((total % 3600) / 60);
    const seconds = String(total % 60).padStart(2, '0');

    return hours > 0
        ? `${hours}:${String(minutes).padStart(2, '0')}:${seconds}`
        : `${minutes}:${seconds}`;
}
