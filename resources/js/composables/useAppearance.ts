import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import type { ComputedRef, Ref } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import { followSavedAppearance, storedWhileShown } from '@/lib/savedAppearance';
import { toast } from '@/lib/toast';
import { update } from '@/routes/appearance-mode';
import type { Appearance, ResolvedAppearance } from '@/types';

export type { Appearance, ResolvedAppearance };

export type UseAppearanceReturn = {
    appearance: Ref<Appearance>;
    resolvedAppearance: ComputedRef<ResolvedAppearance>;
    updateAppearance: (value: Appearance) => void;
};

export function updateTheme(value: Appearance): void {
    if (typeof window === 'undefined') {
        return;
    }

    // A workspace theme can be made for one mode only (--theme-appearance).
    const forced = document.documentElement.dataset.themeAppearance;
    if (forced === 'dark' || forced === 'light') {
        document.documentElement.classList.toggle('dark', forced === 'dark');
        return;
    }

    if (value === 'system') {
        const mediaQueryList = window.matchMedia(
            '(prefers-color-scheme: dark)',
        );
        const systemTheme = mediaQueryList.matches ? 'dark' : 'light';

        document.documentElement.classList.toggle(
            'dark',
            systemTheme === 'dark',
        );
    } else {
        document.documentElement.classList.toggle('dark', value === 'dark');
    }
}

const setCookie = (name: string, value: string, days = 365) => {
    if (typeof document === 'undefined') {
        return;
    }

    const maxAge = days * 24 * 60 * 60;

    document.cookie = `${name}=${value};path=/;max-age=${maxAge};SameSite=Lax`;
};

const mediaQuery = () => {
    if (typeof window === 'undefined') {
        return null;
    }

    return window.matchMedia('(prefers-color-scheme: dark)');
};

export const getStoredAppearance = () => {
    if (typeof window === 'undefined') {
        return null;
    }

    return localStorage.getItem('appearance') as Appearance | null;
};

const prefersDark = (): boolean => {
    if (typeof window === 'undefined') {
        return false;
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches;
};

const handleSystemThemeChange = () => {
    const currentAppearance = getStoredAppearance();

    updateTheme(currentAppearance || 'system');
};

export function initializeTheme(): void {
    if (typeof window === 'undefined') {
        return;
    }

    const savedAppearance = getStoredAppearance();
    updateTheme(savedAppearance || 'system');

    mediaQuery()?.addEventListener('change', handleSystemThemeChange);
}

const appearance = ref<Appearance>('system');

/** Saves of the mode still on their way to the server. */
let saving = 0;

/** Shows a mode in this tab without saving it: another tab already did. */
function showAppearance(value: Appearance): void {
    appearance.value = value;

    updateTheme(value);
}

function applyAppearance(value: Appearance): void {
    showAppearance(value);

    localStorage.setItem('appearance', value);

    setCookie('appearance', value);
}

/** Keeps the mode in step with the one saved on the account, so a change from Ask AI or another device shows without a reload. */
export function initializeSavedAppearance(
    initial: Record<string, unknown>,
): void {
    if (typeof window === 'undefined') {
        return;
    }

    // The tab shows what storage held when it opened, and from then on what it applied.
    appearance.value = getStoredAppearance() ?? appearance.value;

    // Compared with the mode this tab shows, not storage alone, which another tab may
    // have changed since: a tab that missed that change catches up on its next page.
    const current = () =>
        storedWhileShown(getStoredAppearance, () => appearance.value);

    // Keep what the person just picked until it has saved.
    followSavedAppearance(
        initial,
        current,
        (mode) => {
            if (saving === 0) {
                applyAppearance(mode);
            }
        },
        // A mode another tab saved is in storage and the cookie already; writing
        // storage again would send that tab an event for every change it queued.
        (mode) => {
            if (saving === 0) {
                showAppearance(mode);
            }
        },
    );
}

export function useAppearance(): UseAppearanceReturn {
    const page = usePage();

    const resolvedAppearance = computed<ResolvedAppearance>(() => {
        if (appearance.value === 'system') {
            return prefersDark() ? 'dark' : 'light';
        }

        return appearance.value;
    });

    function updateAppearance(value: Appearance) {
        applyAppearance(value);

        // Staff viewing as someone change only their own browser, never the person's saved mode.
        if (!page.props.auth?.user || page.props.viewingAs) {
            return;
        }

        saving++;
        router.put(
            update.url(),
            { mode: value },
            {
                only: ['auth'],
                preserveScroll: true,
                preserveState: true,
                onError: () =>
                    toast.error(trans('Couldn’t save that. Try again.')),
                onFinish: () => saving--,
            },
        );
    }

    return {
        appearance,
        resolvedAppearance,
        updateAppearance,
    };
}

export function useIsDark(): Ref<boolean> {
    const isDark = ref(false);
    let observer: MutationObserver | null = null;

    onMounted(() => {
        const root = document.documentElement;
        isDark.value = root.classList.contains('dark');
        observer = new MutationObserver(() => {
            isDark.value = root.classList.contains('dark');
        });
        observer.observe(root, {
            attributes: true,
            attributeFilter: ['class'],
        });
    });

    onBeforeUnmount(() => observer?.disconnect());

    return isDark;
}
