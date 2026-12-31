import { computed, getCurrentInstance, onBeforeUnmount, shallowRef } from 'vue';
import type { ComputedRef } from 'vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import type { Guide } from '@/lib/guides';

export type DashCrumb = {
    label: string;
    href?: string;
    icon?: FilledIconName;
    logo?: string;
    image?: string | null;
    favicon?: string | null;
};

export type DashSidebarMode = 'app' | 'none' | 'custom';

export type DashShellEntry = {
    crumbs?: DashCrumb[] | null;
    sidebar?: DashSidebarMode;
    /** The guide to what's open, where it isn't the page's usual one: a tab, mostly. */
    guide?: Guide | null;
};

type Registration = { id: number; read: () => DashShellEntry };

const registrations = shallowRef<Registration[]>([]);
let nextId = 0;

export function registerDashShell(read: () => DashShellEntry): void {
    const id = ++nextId;

    registrations.value = [...registrations.value, { id, read }];

    if (getCurrentInstance()) {
        onBeforeUnmount(() => {
            registrations.value = registrations.value.filter(
                (entry) => entry.id !== id,
            );
        });
    }
}

export function useDashShell(): {
    crumbs: ComputedRef<DashCrumb[] | null>;
    sidebar: ComputedRef<DashSidebarMode | null>;
    guide: ComputedRef<Guide | null>;
} {
    const entries = computed(() =>
        registrations.value.map((entry) => entry.read()),
    );

    return {
        crumbs: computed(
            () =>
                entries.value.findLast((entry) => entry.crumbs != null)
                    ?.crumbs ?? null,
        ),
        sidebar: computed(
            () =>
                entries.value.findLast((entry) => entry.sidebar != null)
                    ?.sidebar ?? null,
        ),
        guide: computed(
            () =>
                entries.value.findLast((entry) => entry.guide != null)?.guide ??
                null,
        ),
    };
}
