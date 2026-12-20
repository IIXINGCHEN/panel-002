import { router } from '@inertiajs/vue3';
import type { Appearance } from '@/types';

/** The mode saved on the signed-in person's account, if they've picked one there. */
export function savedAppearance(
    props: Record<string, unknown>,
): Appearance | null {
    const saved = (
        props.auth as { user?: { appearance?: unknown } } | undefined
    )?.user?.appearance;

    return isAppearance(saved) ? saved : null;
}

/**
 * The mode in storage, but only while it's the one this tab shows. Every tab of a
 * browser shares storage, so once another tab has saved a mode it matches the page
 * the server sends, and a tab still on the old mode would take that for no change.
 * With null, any saved mode is applied.
 */
export function storedWhileShown(
    stored: () => Appearance | null,
    shown: () => Appearance,
): Appearance | null {
    const mode = stored();

    return mode === shown() ? mode : null;
}

function isAppearance(value: unknown): value is Appearance {
    return value === 'light' || value === 'dark' || value === 'system';
}

/** Whose account the page shows, and how many times its mode had been saved then. */
function savedVersion(props: Record<string, unknown>): {
    user: string | null;
    version: number;
} {
    const user = (
        props.auth as
            | { user?: { id?: unknown; appearance_version?: unknown } | null }
            | undefined
    )?.user;
    const version = user?.appearance_version;

    return {
        user:
            typeof user?.id === 'number' || typeof user?.id === 'string'
                ? String(user.id)
                : null,
        version: typeof version === 'number' ? version : 0,
    };
}

type Newest = { version: number; mode: Appearance | null };

/** Where every tab of this browser keeps the newest save seen for each account. */
const NEWEST_KEY = 'appearance-newest';

function readNewest(): Record<string, Newest> {
    try {
        const stored: unknown = JSON.parse(
            localStorage.getItem(NEWEST_KEY) ?? '{}',
        );

        return stored && typeof stored === 'object'
            ? (stored as Record<string, Newest>)
            : {};
    } catch {
        // Blocked or unreadable storage: this tab goes by what it has seen itself.
        return {};
    }
}

function writeNewest(user: string, entry: Newest): void {
    try {
        localStorage.setItem(
            NEWEST_KEY,
            JSON.stringify({ ...readNewest(), [user]: entry }),
        );
    } catch {
        // Blocked or full: the tab's own memory still holds it.
    }
}

/**
 * Makes the function a tab calls with each page's props: it calls apply with the mode
 * saved on the account when that is newer than anything this browser has seen. A page
 * that came fresh from the server (fresh) is trusted whatever version it has, so an
 * account whose count went back down, from a restored backup say, isn't stuck on a
 * newer one stored here. History and prefetched pages are the ones that can be stale.
 */
export function savedAppearanceSync(
    current: () => Appearance | null,
    apply: (mode: Appearance) => void,
): (props: Record<string, unknown>, fresh?: boolean) => void {
    // The newest save seen for each account, with the mode it saved, so a page from
    // history or the prefetch cache can't bring an older mode back, and going back
    // to an account from an older page restores that account's own newest mode.
    // It lives in localStorage too, so another tab's newer save counts here as well;
    // this map is what the tab goes by when storage is blocked.
    const newest = new Map<string, Newest>();

    const newestFor = (user: string): Newest | undefined => {
        const own = newest.get(user);
        const shared = readNewest()[user];
        const valid =
            shared &&
            typeof shared.version === 'number' &&
            (shared.mode === null || isAppearance(shared.mode));

        return valid && (!own || shared.version > own.version) ? shared : own;
    };

    return (props, fresh = false) => {
        // Staff viewing as someone keep their own browser's mode, not the person's.
        if (props.viewingAs) {
            return;
        }

        // The version counts saves, so it tells them apart even within one second.
        const seen = savedVersion(props);

        if (seen.user === null) {
            return;
        }

        const user = seen.user;
        const known = newestFor(user);
        let saved: Appearance | null;

        if (known && seen.version < known.version && !fresh) {
            saved = known.mode;
        } else {
            saved = savedAppearance(props);
            const entry = { version: seen.version, mode: saved };
            newest.set(user, entry);

            // Compared with what is stored, not what this tab knows, so storage heals.
            const stored = readNewest()[user];

            if (stored?.version !== entry.version || stored.mode !== saved) {
                writeNewest(user, entry);
            }
        }

        if (saved && saved !== current()) {
            apply(saved);
        }
    };
}

/**
 * Calls apply with the mode saved on the account whenever a page brings one this
 * browser isn't using: on load, on every visit, and on partial reloads such as the
 * one Ask AI makes after set_appearance_mode, and when another tab saves a mode.
 * Another tab's save is already in storage, so it goes to show, which must not write
 * storage back: a write would send an event to the other tab, which could repeat
 * changes it has already moved past. Returns a function that stops it.
 */
export function followSavedAppearance(
    initial: Record<string, unknown>,
    current: () => Appearance | null,
    apply: (mode: Appearance) => void,
    show: (mode: Appearance) => void = apply,
): () => void {
    const sync = savedAppearanceSync(current, apply);

    // The first page came from the server, unless the browser brought it back from its cache.
    const navigation =
        typeof performance === 'undefined'
            ? undefined
            : (performance.getEntriesByType?.('navigation')[0] as
                  | PerformanceNavigationTiming
                  | undefined);

    sync(initial, navigation?.type !== 'back_forward');
    const stopNavigate = router.on('navigate', (event) =>
        sync(event.detail.page.props),
    );
    const stopSuccess = router.on('success', (event) =>
        sync(event.detail.page.props),
    );

    // Another tab of this browser saved a mode. Storage already holds it, so a page
    // compared against storage would never move this tab: show it instead. Events can
    // queue up while the tab is in the background, so this goes by what storage holds
    // now, not by the value the event carried, which a later save may have replaced.
    const onStorage = (event: StorageEvent) => {
        if (event.key !== 'appearance') {
            return;
        }

        let mode: string | null = null;

        try {
            mode = localStorage.getItem('appearance');
        } catch {
            // Blocked storage: there is nothing to follow.
        }

        if (isAppearance(mode)) {
            show(mode);
        }
    };
    window.addEventListener('storage', onStorage);

    return () => {
        stopNavigate();
        stopSuccess();
        window.removeEventListener('storage', onStorage);
    };
}
