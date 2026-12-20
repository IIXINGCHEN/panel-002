import { router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import type { Ref } from 'vue';
import { ref } from 'vue';
import { isNetworkError } from '@/lib/errors';
import {
    createKeptError,
    createPanelWatch,
    hidesErrorPage,
    isAwayStatus,
    pingPanel,
    reloadWait,
    replyMayBeLost,
} from '@/lib/panelHealth';
import type { WatchState } from '@/lib/panelHealth';
import { createRestartDriver, installOnEdition } from '@/lib/restartDriver';
import { toast } from '@/lib/toast';
import { asksBeforeUnload, createUnsavedInput } from '@/lib/unsavedInput';

const state = ref<WatchState>({
    phase: 'idle',
    since: null,
    slow: false,
    retryFailed: false,
    checking: false,
});

// An error page kept from opening on the guess that the panel is away.
const keptError = createKeptError(() =>
    toast.error(
        trans('Couldn’t reach the panel. Check your connection and try again.'),
        { id: 'network' },
    ),
);

const input = createUnsavedInput();

/** Whether a reload now would throw away unsaved work on this page. */
export const holdsUnsavedInput = (): boolean =>
    input.has() || asksBeforeUnload(window);

const watch = createPanelWatch({
    probe: () => pingPanel(),
    keepPage: holdsUnsavedInput,
    onKept: () =>
        toast.info(trans('ServerOS is back'), {
            id: 'restart-kept',
            description: trans(
                'This page was not reloaded, so what you typed is still here.',
            ),
            duration: Infinity,
            action: {
                label: trans('Reload'),
                onClick: () => window.location.reload(),
            },
        }),
    offline: () => navigator.onLine === false,
    onChange: (next) => {
        state.value = next;
        keptError.phase(next.phase);
    },
    // The panel answers, so it never went away: the error that was kept back
    // still has to be said, now and not when the watch ends.
    onProbe: (answered) => keptError.answered(answered),
    // Pages that waited out the same restart don't all reload in the same
    // moment, which would hit the panel as it comes back. Someone who pressed
    // "Try again" is not made to wait.
    onRecovered: (manual) =>
        setTimeout(() => window.location.reload(), reloadWait(manual)),
});

// Whether the listeners are on, and what the page's own calls do, is the
// driver's (lib/restartDriver.ts). They are only on while a page with the
// restarting screen is mounted and the edition shows it: public status pages
// and embeds have no screen, so they ask nothing and keep Inertia's error
// dialog. Until then watchForRestart() and suspectRestart() do nothing.
const driver = createRestartDriver({
    watch,
    online: () => navigator.onLine !== false,
    listen: (hooks) => {
        const pagehide = (): void => hooks.leaving(true);
        const pageshow = (): void => hooks.leaving(false);
        window.addEventListener('pagehide', pagehide);
        window.addEventListener('pageshow', pageshow);
        const offline = (): void => hooks.offline();
        const online = (): void => hooks.online();
        window.addEventListener('offline', offline);
        window.addEventListener('online', online);
        // What the user types, so a reload never throws it away.
        const edited = (event: Event): void => {
            if (event.isTrusted) input.edited(event.target);
        };
        const edits = ['input', 'change', 'paste', 'drop'] as const;
        for (const type of edits) document.addEventListener(type, edited, true);
        input.showed(window.location.pathname);
        const offNavigate = router.on('navigate', (event) => {
            input.showed(
                new URL(event.detail.page.url, window.origin).pathname,
            );
        });
        const offNetwork = router.on('networkError', (event) => {
            if (isNetworkError(event.detail.error)) hooks.suspect();
        });
        const offHttp = router.on('httpException', (event) => {
            const { status } = event.detail.response;
            if (!isAwayStatus(status)) return;
            hooks.suspect();
            if (!hidesErrorPage(status) || !watch.active()) return;

            // A proxy's error page for a panel that's away would open in Inertia's
            // error dialog. The restarting screen takes its place, so it stays shut.
            keptError.keep();

            return false;
        });

        return () => {
            window.removeEventListener('pagehide', pagehide);
            window.removeEventListener('pageshow', pageshow);
            window.removeEventListener('offline', offline);
            window.removeEventListener('online', online);
            for (const type of edits) {
                document.removeEventListener(type, edited, true);
            }
            offNavigate();
            offNetwork();
            offHttp();
        };
    },
});

/** A restart was started from this page: if the panel goes away with it, say so. */
export const watchForRestart = (): void => driver.watchForRestart();

/**
 * A request failed like the panel was away (no answer, or a proxy's 502, 503,
 * 504 or 52x). Not a restart until the health route stops answering too, and
 * for a while.
 */
export const suspectRestart = (): void => driver.suspectRestart();

/**
 * The reply to a restart request may not have come, because the restart took
 * the panel with it. Not a restart until the health route stops answering too:
 * a real error reply (a 4xx, a 500) does nothing here. `status` is the reply's
 * HTTP status, or null when nothing came back.
 */
export function suspectLostReply(status: number | null): void {
    if (replyMayBeLost(status)) suspectRestart();
}

/**
 * Turns the listeners on, for a page that has the restarting screen, when the
 * page's shared props say the edition shows it (otherwise nothing is installed
 * and there is nothing to dispose). Call the function it returns when that page
 * goes away; the listeners come off with the last one.
 */
export function installPanelRestart(props: {
    selfHostedEdition?: unknown;
}): (() => void) | undefined {
    return installOnEdition(props, () => driver.install());
}

export function usePanelRestart(): {
    state: Readonly<Ref<WatchState>>;
    retry: () => Promise<void>;
} {
    return { state, retry: () => watch.retry() };
}
