import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import type { ReiconName } from '@/components/icons/reicons';
import { useGroupedNav } from '@/components/workspace/shell/groupedNav';
import type { NavLeaf } from '@/components/workspace/shell/groupedNav';

export type MobileTab = {
    key: string;
    label: string;
    reicon: ReiconName;
    /** Null for More, which opens the rest of the sidebar in a sheet. */
    href: string | null;
    current: boolean;
};

/** The pages that have a tab of their own. Everything else is under More. */
export const TAB_KEYS = ['home', 'machines', 'deployments', 'activity'];

// The phone layout's tab bar: the four pages people open most, then More for the rest. It reads
// the new sidebar's list (groupedNav.ts), so a page lights up its tab the way it lights up its row:
// a machine, its services, updates and backups light Machines.
export function useMobileTabs(): ComputedRef<MobileTab[]> {
    const nav = useGroupedNav();

    return computed(() => {
        const leaves: NavLeaf[] = [
            ...nav.value.top,
            ...nav.value.groups.flatMap((group) => group.items),
            ...nav.value.more,
        ];
        const leaf = (key: string): NavLeaf | undefined =>
            leaves.find((entry) => entry.key === key);
        const group = (key: string): boolean =>
            nav.value.groups.find((entry) => entry.key === key)?.current ??
            false;

        const tabs: MobileTab[] = [];
        const add = (
            key: string,
            reicon: ReiconName,
            current: (found: NavLeaf) => boolean,
        ): void => {
            const found = leaf(key);
            if (found) {
                tabs.push({
                    key,
                    label: found.label,
                    reicon,
                    href: found.href,
                    current: current(found),
                });
            }
        };

        add('home', 'home', (found) => found.current);
        add(
            'machines',
            'server',
            () => group('servers') || !!leaf('services')?.current,
        );
        add('deployments', 'rocket', (found) => found.current);
        add('activity', 'history', (found) => found.current);

        tabs.push({
            key: 'more',
            label: trans('More'),
            reicon: 'grid',
            href: null,
            current: !tabs.some((tab) => tab.current),
        });

        return tabs;
    });
}
