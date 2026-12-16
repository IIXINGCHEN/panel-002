import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';
import type { ReiconName } from '@/components/icons/reicons';
import type { NavLeaf } from '@/components/workspace/shell/groupedNav';
import { adminIcon } from '@/lib/adminIcons';

// The admin's pages as the new dashboard's sidebar draws them: Home's pages first with no heading,
// then each group under its own heading, every page in sight at once. Packages add pages through
// Extensions::addAdminNavItem; a page this file doesn't know gets its own icon from adminIcons.

type AdminNavItem = {
    key: string;
    label: string;
    icon: string;
    href: string;
    components: string[];
    badge: string | null;
    external: boolean;
};

export type AdminNavGroup = { key: string; label: string; items: NavLeaf[] };

export type AdminNav = {
    top: NavLeaf[];
    groups: AdminNavGroup[];
    tools: NavLeaf[];
    /** Every page, with the heading it sits under, for search. */
    all: { leaf: NavLeaf; group: string | null }[];
};

const labels: Record<string, string> = {
    customers: 'Customers',
    growth: 'Growth',
    content: 'Content',
    platform: 'Platform',
};

const reicons: Record<string, ReiconName> = {
    overview: 'home',
    stats: 'descending-sorting',
    support: 'lifebuoy',
    anvil: 'task-square',
    people: 'people',
    workspaces: 'grid',
    machines: 'server',
    licenses: 'key',
    feedback: 'magic-star',
    documents: 'document-text',
    startups: 'rocket',
    enquiries: 'archive',
    outreach: 'sms',
    repos: 'code',
    sales: 'tag',
    partners: 'handshake',
    creators: 'puzzle',
    donations: 'gift',
    careers: 'user-add',
    survey: 'radio',
    changelog: 'history',
    blog: 'document',
    academy: 'element',
    docs: 'book-open',
    usage: 'activity',
    audit: 'shield-check',
    system: 'setting',
    signature: 'magicpen',
};

export function useAdminNav(): ComputedRef<AdminNav> {
    const page = usePage<{
        staff: { admin: boolean; sales: boolean } | null;
        adminNav: { key: string; items: AdminNavItem[] }[] | null;
    }>();

    function isCurrent(item: AdminNavItem): boolean {
        return item.components.some((pattern) =>
            pattern.endsWith('*')
                ? page.component.startsWith(pattern.slice(0, -1))
                : page.component === pattern,
        );
    }

    function toLeaf(item: AdminNavItem): NavLeaf {
        const badge = item.badge ? Number(page.props[item.badge] ?? 0) : 0;

        return {
            key: item.key,
            label: item.label,
            icon: adminIcon(item.icon),
            reicon: reicons[item.key],
            href: item.href,
            current: isCurrent(item),
            external: item.external,
            badge: badge > 0 ? badge : null,
        };
    }

    return computed(() => {
        const raw = page.props.adminNav ?? [];
        const tools = raw
            .filter((group) => group.key === 'tools')
            .flatMap((group) => group.items.map(toLeaf));
        const pages = raw.filter((group) => group.key !== 'tools');

        // Sales reps only see a few pages, so they get them as one list with no headings.
        if (page.props.staff?.admin === false) {
            const top = pages.flatMap((group) => group.items.map(toLeaf));

            return {
                top,
                groups: [],
                tools: [],
                all: top.map((leaf) => ({ leaf, group: null })),
            };
        }

        const top = pages
            .filter((group) => group.key === 'home')
            .flatMap((group) => group.items.map(toLeaf));
        const groups = pages
            .filter((group) => group.key !== 'home')
            .map((group) => ({
                key: group.key,
                label: labels[group.key] ?? group.key,
                items: group.items.map(toLeaf),
            }));

        return {
            top,
            groups,
            tools,
            all: [
                ...top.map((leaf) => ({ leaf, group: null })),
                ...groups.flatMap((group) =>
                    group.items.map((leaf) => ({ leaf, group: group.label })),
                ),
            ],
        };
    });
}

/** The page you're on, and the heading it sits under, for the panel's breadcrumb. */
export function useAdminCurrent(nav: ComputedRef<AdminNav>) {
    return computed(
        () => nav.value.all.find((entry) => entry.leaf.current) ?? null,
    );
}
