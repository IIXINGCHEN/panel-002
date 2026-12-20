/**
 * What turns the restart watch on and keeps it going, apart from the browser:
 * the listeners are injected, so this can be tried without a page. Nothing here
 * imports from `@/`.
 *
 * Until `install()` is called, and after the last disposer, the driver does
 * nothing: no ask is scheduled and no watch starts. A page installs it only
 * where the restarting screen is mounted and the edition shows it.
 */
import type { PanelWatch } from './panelHealth';

/** How often the watch looks at the clock, to notice that the device slept. */
export const BEAT_MS = 5_000;

/** What the listeners tell the driver. */
export type RestartHooks = {
    /** The page is on its way out (true), or came back from the cache (false). */
    leaving: (on: boolean) => void;
    /** The browser lost its network. */
    offline: () => void;
    /** The browser has its network back. */
    online: () => void;
    /** A request failed like the panel was away. */
    suspect: () => void;
};

type Options = {
    watch: PanelWatch;
    /** Puts the listeners on, and returns what takes them off. */
    listen: (hooks: RestartHooks) => () => void;
    /** Whether the browser has a network. */
    online?: () => boolean;
    setTimer?: (run: () => void, ms: number) => ReturnType<typeof setTimeout>;
    clearTimer?: (timer: ReturnType<typeof setTimeout>) => void;
    /** Runs `run` every `ms` while installed, and returns what stops it. */
    every?: (run: () => void, ms: number) => () => void;
};

export type RestartDriver = {
    /** Turns the listeners on; call the result when the page goes away. */
    install: () => () => void;
    installed: () => boolean;
    /** A restart was started from this page. */
    watchForRestart: () => void;
    /** A request failed like the panel was away. */
    suspectRestart: () => void;
};

/** Whether the page's shared props say this edition shows the restarting screen. */
export function editionAllows(props: { selfHostedEdition?: unknown }): boolean {
    return props.selfHostedEdition === true;
}

/** Installs only when `enabled`; otherwise there is nothing to dispose. */
export function installIf(
    enabled: boolean,
    install: () => () => void,
): (() => void) | undefined {
    return enabled ? install() : undefined;
}

/** Installs for an edition that shows the screen, from the page's shared props. */
export function installOnEdition(
    props: { selfHostedEdition?: unknown },
    install: () => () => void,
): (() => void) | undefined {
    return installIf(editionAllows(props), install);
}

/** The screen is only up where its listeners are on. */
export function screenShown(installed: boolean, phase: string): boolean {
    return installed && (phase === 'away' || phase === 'back');
}

export function createRestartDriver({
    watch,
    listen,
    online = () => true,
    setTimer = (run, ms) => setTimeout(run, ms),
    clearTimer = (timer) => clearTimeout(timer),
    every = (run, ms) => {
        const beat = setInterval(run, ms);

        return () => clearInterval(beat);
    },
}: Options): RestartDriver {
    let timer: ReturnType<typeof setTimeout> | undefined;
    let leaving = false;
    let users = 0;
    let on = false;
    let remove: (() => void) | undefined;
    let stopBeat: (() => void) | undefined;

    // Without delay: the watch says, and waits longer the longer the panel is away.
    function schedule(delay?: number): void {
        if (!on || !watch.active() || timer !== undefined) return;
        timer = setTimer(() => {
            timer = undefined;
            watch.beat();
            void watch.tick().then(() => schedule());
        }, delay ?? watch.nextDelay());
    }

    function suspectRestart(): void {
        if (!on || leaving || !online()) return;
        // First: the request may have failed because the device just woke.
        watch.beat();
        watch.suspect();
        // Ask soon: the screen shouldn't wait on the usual pace to find the panel away.
        schedule(300);
    }

    function stopTimer(): void {
        if (timer !== undefined) clearTimer(timer);
        timer = undefined;
    }

    const hooks: RestartHooks = {
        leaving: (isLeaving) => {
            leaving = isLeaving;
        },
        // No network here is no news about the panel: drop what was counted,
        // and ask again a moment after it's back.
        offline: () => {
            stopTimer();
            watch.reset();
        },
        online: () => {
            watch.woke();
            schedule(1_000);
        },
        suspect: suspectRestart,
    };

    return {
        install() {
            users++;
            if (users === 1) {
                on = true;
                remove = listen(hooks);
                watch.beat();
                stopBeat = every(() => watch.beat(), BEAT_MS);
            }
            let done = false;

            return () => {
                if (done) return;
                done = true;
                users--;
                if (users > 0) return;
                on = false;
                remove?.();
                remove = undefined;
                stopBeat?.();
                stopBeat = undefined;
                stopTimer();
                watch.stop();
            };
        },
        installed: () => on,
        watchForRestart() {
            if (!on) return;
            watch.beat();
            watch.arm();
            schedule();
        },
        suspectRestart,
    };
}
