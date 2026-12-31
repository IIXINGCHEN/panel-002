import { trans } from 'laravel-vue-i18n';
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import type { Component, ComputedRef } from 'vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import type { ReiconName } from '@/components/icons/reicons';
import { useSettingsNav } from '@/components/workspace/settingsNav';
import { useWorkspaceNav } from '@/components/workspace/workspaceNav';
import type { WorkspaceNavItem } from '@/components/workspace/workspaceNav';
import { onWorkspace } from '@/lib/workspaceRoute';
import dashboards from '@/routes/workspace/dashboards';
import deployments from '@/routes/workspace/deployments';
import fixes from '@/routes/workspace/fixes';
import evidence from '@/routes/workspace/evidence';
import logs from '@/routes/workspace/logs';
import traces from '@/routes/workspace/traces';

// The new dashboard's sidebar: one short list with the most used pages first. The phone layout and the command palette read the
// same pages in groups. Under them Workflows, Integrations and one Settings row (members,
// domains, billing, keys and config as code have their own menu on the settings pages). Fixes
// is a tab on Activity. So the sidebar stays short. It's the one sidebar on every page, so Settings
// doesn't swap it for another. It builds on the classic sidebar's list (workspaceNav.ts) and the
// settings list (settingsNav.ts), so extensions, the setup guide's count and the page that's on
// its way light up the same way everywhere.

export type NavLeaf = {
    key: string;
    label: string;
    icon: FilledIconName | Component;
    /** The filled Reicon the new dashboard draws, when the row has one. */
    reicon?: ReiconName;
    href: string;
    current: boolean;
    external?: boolean;
    badge?: number | null;
    /** A problem to see from any page, in red at the end of the row ("2 offline"). */
    alert?: string | null;
    /** Shows a "New" badge until the person first opens it. */
    fresh?: boolean;
    /** False for a page whose load does something, so it's never loaded before it's opened. */
    prefetch?: boolean;
};

/** A row of the sidebar, with the pages folded under it. */
export type NavRow = NavLeaf & { children: NavLeaf[] };

export type NavGroupKey = 'apps' | 'servers' | 'monitoring';

export type NavGroup = {
    key: NavGroupKey;
    label: string;
    items: NavLeaf[];
    current: boolean;
};

export type GroupedNav = {
    /** The sidebar's rows, in groups with a gap between them. */
    rows: NavRow[][];
    /** Sits at the foot of the sidebar, with Help. */
    settings: NavLeaf | null;
    top: NavLeaf[];
    groups: NavGroup[];
    /** Workflows, Integrations and Settings, under the groups. Settings' own pages have their own menu. */
    more: NavLeaf[];
    /** Pages reached from a tab on Activity: no row of their own, but the command palette lists them. */
    tabs: NavLeaf[];
    setup: NavLeaf | null;
    /** Connecting Claude, ChatGPT or Cursor: the AI and MCP settings page, one press away. */
    ai: NavLeaf | null;
    help: NavLeaf | null;
};

/** One set of filled icons (Reicon) for every row, by the row's key. */
const REICONS: Record<string, ReiconName> = {
    home: 'home',
    settings: 'setting',
    roadmap: 'signpost',
    projects: 'folder',
    machines: 'server',
    services: 'layers',
    updates: 'refresh',
    backups: 'archive',
    cloud: 'cloud',
    deployments: 'rocket',
    serverless: 'global',
    workflows: 'hierarchy',
    code: 'code',
    agents: 'magic-star',
    monitoring: 'chart',
    monitors: 'activity',
    dashboards: 'grid',
    logs: 'document-text',
    traces: 'descending-sorting',
    activity: 'history',
    evidence: 'shield-check',
    marketplace: 'element',
    fixes: 'magicpen',
    integrations: 'puzzle',
    partners: 'handshake',
    setup: 'task-square',
    ai: 'plug',
    help: 'lifebuoy',
    'workspace/Billing': 'card',
    'workspace/settings/General': 'setting',
    'workspace/settings/Members': 'people',
    'workspace/settings/Domains': 'global',
    'workspace/settings/StatusPage': 'radio',
    'workspace/settings/Theme': 'palette',
    'workspace/settings/MachinePolicies': 'shield-check',
    'workspace/settings/Tags': 'tag',
    'workspace/settings/LogStorage': 'database',
    'workspace/settings/Api': 'terminal-square',
    'workspace/settings/Mcp': 'sparkles',
    'workspace/settings/GitHubApp': 'branch-up',
    'workspace/settings/License': 'key',
    'workspace/settings/Profile': 'user',
    'workspace/settings/Appearance': 'moon',
    'workspace/settings/Security': 'lock',
};

/** The Reicon for a row or settings page, by its key, for lists outside the sidebar (the command palette). */
export function navReicon(key: string): ReiconName | undefined {
    return REICONS[key];
}

const lined = (leaf: NavLeaf): NavLeaf => ({
    ...leaf,
    reicon: REICONS[leaf.key],
});

const CHILD_ICONS: Record<string, FilledIconName> = {
    services: 'layers-fill',
    updates: 'update-fill',
    backups: 'archive',
    code: 'code-fill',
    agents: 'sparkles',
};

const is = (component: string, ...names: string[]): boolean =>
    names.includes(component);

export function useGroupedNav(): ComputedRef<GroupedNav> {
    const items = useWorkspaceNav();
    const settingsGroups = useSettingsNav();
    const page = usePage<{
        workspace?: { slug: string };
        rail?: { machines: { state: string }[]; more: number } | null;
    }>();

    return computed(() => {
        const slug = page.props.workspace?.slug ?? '';
        const component = page.component;
        const byKey = new Map(items.value.map((item) => [item.key, item]));

        const leaf = (item: WorkspaceNavItem): NavLeaf => ({
            key: item.key,
            label: item.label,
            icon: item.icon,
            href: item.href,
            current: item.current,
            external: item.external,
            badge: item.badge,
        });
        const own = (key: string): NavLeaf | null => {
            const found = byKey.get(key);

            return found ? leaf(found) : null;
        };
        const child = (parent: string, key: string): NavLeaf | null => {
            const found = byKey
                .get(parent)
                ?.children?.find((entry) => entry.key === key);

            return found
                ? {
                      key: found.key,
                      label: found.label,
                      icon: CHILD_ICONS[found.key] ?? 'file-fill',
                      href: found.href,
                      current: found.current,
                  }
                : null;
        };
        const present = (list: (NavLeaf | null | undefined)[]): NavLeaf[] =>
            list.filter((entry): entry is NavLeaf => !!entry);

        // Pages the classic sidebar folds into another entry get a row of their own here.
        const monitors = own('monitors');
        if (monitors) {
            monitors.current = is(
                component,
                'workspace/Monitors',
                'workspace/MonitorShow',
                'workspace/ChartAlerts',
                'workspace/ChartAlertShow',
            );
        }
        const activity = own('activity');
        if (activity) {
            activity.current = is(
                component,
                'workspace/Activity',
                'workspace/Fixes',
            );
        }
        // Evidence for an audit: for the people who can change the workspace's settings.
        const access = (
            page.props as { workspaceAccess?: { permissions: string[] } | null }
        ).workspaceAccess;
        const evidenceLeaf: NavLeaf | null = access?.permissions.includes(
            'manage-settings',
        )
            ? {
                  key: 'evidence',
                  label: trans('Evidence'),
                  icon: 'lock-fill',
                  href: onWorkspace(evidence.index(slug)).url,
                  current: is(component, 'workspace/Evidence'),
              }
            : null;
        const logsLeaf: NavLeaf = {
            key: 'logs',
            label: trans('Logs'),
            icon: 'file-fill',
            href: onWorkspace(logs.index(slug)).url,
            current: is(component, 'workspace/Logs'),
        };
        const dashboardsLeaf: NavLeaf = {
            key: 'dashboards',
            label: trans('Dashboards'),
            icon: 'layout-grid',
            href: onWorkspace(dashboards.index(slug)).url,
            current: is(
                component,
                'workspace/Dashboards',
                'workspace/DashboardShow',
                'workspace/Explore',
            ),
        };
        const tracesLeaf: NavLeaf = {
            key: 'traces',
            label: trans('Traces'),
            icon: 'layers-fill',
            href: onWorkspace(traces.index(slug)).url,
            current: is(
                component,
                'workspace/Traces',
                'workspace/TraceShow',
                'workspace/Telemetry',
            ),
        };
        const fixesLeaf: NavLeaf = {
            key: 'fixes',
            label: trans('Fixes'),
            icon: 'sparkle-fill',
            href: onWorkspace(fixes.index(slug)).url,
            current: is(component, 'workspace/Fixes'),
        };
        const deploymentsLeaf: NavLeaf = {
            key: 'deployments',
            label: trans('Deployments'),
            icon: 'upload-fill',
            href: onWorkspace(deployments.index(slug)).url,
            current: is(component, 'workspace/Deployments'),
        };

        // Every settings page, extensions' included (Billing, License); your own (Profile,
        // Appearance, Security) apart, as the account menu has them.
        const workspaceSettings: NavLeaf[] = [];
        const accountSettings: NavLeaf[] = [];
        for (const group of settingsGroups.value) {
            for (const item of group.items) {
                (group.key === 'account'
                    ? accountSettings
                    : workspaceSettings
                ).push({
                    key: item.key,
                    label: item.label,
                    icon: item.icon,
                    href: item.href,
                    current: item.current,
                });
            }
        }

        // Extensions' own pages: server pages (Cloud) go with the machines, workspace pages
        // (Partners) into Settings (settingsNav.ts), anything else sits at the top with Home.
        const servers = (byKey.get('machines')?.children ?? [])
            .filter(
                (entry) =>
                    !['services', 'updates', 'backups'].includes(entry.key),
            )
            .map((entry) => child('machines', entry.key));
        const builtIn = new Set([
            'home',
            'projects',
            'marketplace',
            'serverless',
            'machines',
            'monitors',
            'workflows',
            'activity',
            'integrations',
            'setup',
            'developers',
            'help',
            'settings',
            'logs',
            'fixes',
            'members',
            'billing',
        ]);
        const extensions = items.value.filter((item) => !builtIn.has(item.key));

        // Machines that are down show on the Machines row, so they're seen from every page.
        const machines = own('machines');
        const offline = (page.props.rail?.machines ?? []).filter(
            (machine) => machine.state === 'offline',
        ).length;
        if (machines && offline > 0) {
            machines.alert = trans(':count offline', {
                count: String(offline),
            });
        }

        const marketplaceFound = own('marketplace');
        const marketplaceLeaf = marketplaceFound
            ? { ...marketplaceFound, fresh: true }
            : null;

        const serverless =
            byKey.get('serverless')?.section === 'menu'
                ? own('serverless')
                : null;

        const groups: NavGroup[] = [
            {
                key: 'apps',
                label: trans('Apps'),
                items: present([
                    own('projects'),
                    child('machines', 'services'),
                    deploymentsLeaf,
                    serverless,
                    marketplaceLeaf,
                ]),
                current: false,
            },
            {
                key: 'servers',
                label: trans('Servers'),
                items: present([
                    machines,
                    child('machines', 'updates'),
                    child('machines', 'backups'),
                    ...servers,
                ]),
                current: false,
            },
            {
                key: 'monitoring',
                label: trans('Monitoring'),
                items: present([
                    monitors,
                    dashboardsLeaf,
                    logsLeaf,
                    tracesLeaf,
                    activity,
                    evidenceLeaf,
                ]),
                current: false,
            },
        ];

        for (const group of groups) {
            group.items = group.items.map(lined);
            group.current = group.items.some((entry) => entry.current);
        }

        const setup = own('setup');

        // It has its own row, so on that page the row lights up and Settings doesn't.
        const aiPage = workspaceSettings.find(
            (entry) => entry.key === 'workspace/settings/Mcp',
        );
        const ai: NavLeaf | null = aiPage
            ? {
                  ...aiPage,
                  key: 'ai',
                  label: trans('Connect an AI app'),
                  href: `${aiPage.href}#connect`,
              }
            : null;

        const top = present([
            own('home'),
            ...extensions.filter((item) => item.section === 'menu').map(leaf),
        ]).map(lined);
        const more = present([
            own('workflows'),
            own('integrations'),
            child('developers', 'agents'),
            {
                key: 'settings',
                label: trans('Settings'),
                icon: 'settings-fill',
                href: workspaceSettings[0]?.href ?? own('settings')?.href ?? '',
                current: [...workspaceSettings, ...accountSettings].some(
                    (entry) => entry.current && entry !== aiPage,
                ),
            },
        ]).map(lined);

        // The sidebar's list: Home, then the servers, the apps on them, and what runs by itself,
        // with a gap between. Groups, and the pages in each, go by how many workspaces used them
        // (counted December 2026 on the ones that came back).
        const row = (leaf: NavLeaf, children: NavLeaf[] = []): NavRow => ({
            ...leaf,
            children,
        });
        const pages = groups.flatMap((group) => group.items);
        const pick = (...keys: string[]): NavLeaf[] =>
            present(keys.map((key) => pages.find((leaf) => leaf.key === key)));
        const watching = pick(
            'monitors',
            'dashboards',
            'logs',
            'traces',
            'activity',
            'evidence',
        );
        const rows: NavRow[][] = [
            top.map((leaf) => row(leaf)),
            [
                ...pick('machines', 'updates', 'backups'),
                ...present(servers).map(lined),
            ].map((leaf) => row(leaf)),
            pick(
                'services',
                'deployments',
                'serverless',
                'projects',
                'marketplace',
            ).map((leaf) => row(leaf)),
            [
                ...(watching.length > 0
                    ? [
                          row(
                              lined({
                                  key: 'monitoring',
                                  label: trans('Monitoring'),
                                  icon: 'monitors-fill',
                                  href: watching[0].href,
                                  current: false,
                              }),
                              watching,
                          ),
                      ]
                    : []),
                ...more
                    .filter((leaf) => leaf.key !== 'settings')
                    .map((leaf) => row(leaf)),
            ],
        ].filter((group) => group.length > 0);

        return {
            rows,
            settings: more.find((leaf) => leaf.key === 'settings') ?? null,
            top,
            groups: groups.filter((group) => group.items.length > 0),
            more,
            tabs: present([fixesLeaf]).map(lined),
            setup:
                setup && byKey.get('setup')?.section !== 'hidden'
                    ? lined(setup)
                    : null,
            ai: ai ? lined(ai) : null,
            help: (() => {
                const help = own('help');

                return help ? lined(help) : null;
            })(),
        };
    });
}

const OPEN_KEY = 'workspace-nav-rows';

function readOpen(): Record<string, boolean> {
    try {
        const parsed: unknown = JSON.parse(
            window.localStorage.getItem(OPEN_KEY) ?? 'null',
        );

        return parsed && typeof parsed === 'object' && !Array.isArray(parsed)
            ? (parsed as Record<string, boolean>)
            : {};
    } catch {
        return {};
    }
}

const chosen = ref<Record<string, boolean>>(
    typeof window === 'undefined' ? {} : readOpen(),
);

/**
 * Which rows show the pages under them. One you opened or closed stays that way on this device;
 * otherwise it's open while you're on it or one of its pages.
 */
export function useOpenRows(nav: ComputedRef<GroupedNav>): {
    isOpen: (row: NavRow) => boolean;
    toggle: (row: NavRow) => void;
} {
    const inside = (row: NavRow): boolean =>
        row.children.length > 0 &&
        (row.current || row.children.some((leaf) => leaf.current));
    const isOpen = (row: NavRow): boolean =>
        row.children.length > 0 && (chosen.value[row.key] ?? inside(row));

    function save(next: Record<string, boolean>): void {
        chosen.value = next;
        try {
            window.localStorage.setItem(OPEN_KEY, JSON.stringify(next));
        } catch {}
    }

    // Going to a page inside a closed row opens it, so the page you're on is always in view.
    watch(
        () => nav.value.rows.flat().find(inside)?.key,
        (key) => {
            if (key && chosen.value[key] === false) {
                const rest = { ...chosen.value };
                delete rest[key];
                save(rest);
            }
        },
        { immediate: true },
    );

    return {
        isOpen,
        toggle: (row) => save({ ...chosen.value, [row.key]: !isOpen(row) }),
    };
}
