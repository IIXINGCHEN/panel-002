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
import deployments from '@/routes/workspace/deployments';
import fixes from '@/routes/workspace/fixes';
import evidence from '@/routes/workspace/evidence';
import logs from '@/routes/workspace/logs';
import marketplace from '@/routes/workspace/marketplace';

// The new dashboard's sidebar. The pages people use every day are always in view: Home and
// Projects, then servers, deploys and what's watching them. Under them, Integrations and one
// Settings row: everything set up once (members, domains, billing, keys) has its own menu on the
// settings pages, so the sidebar stays short. It's the one sidebar on every page, so Settings
// doesn't swap it for another. It builds on the classic sidebar's list (workspaceNav.ts) and the
// settings list (settingsNav.ts), so extensions, the setup guide's count and the page that's on
// its way light up the same way everywhere.

export type NavLeaf = {
    key: string;
    label: string;
    icon: FilledIconName | Component;
    /** The filled Reicon the new sidebar draws, when the row has one. */
    reicon?: ReiconName;
    href: string;
    current: boolean;
    external?: boolean;
    badge?: number | null;
    /** Shows a "New" badge until the person first opens it. */
    fresh?: boolean;
};

export type NavGroupKey = 'servers' | 'deploy' | 'observe';

export type NavGroup = {
    key: NavGroupKey;
    label: string;
    items: NavLeaf[];
    current: boolean;
    /** Opens and closes; the others are always open. */
    collapsible: boolean;
};

export type GroupedNav = {
    top: NavLeaf[];
    groups: NavGroup[];
    /** Integrations and Settings, under the groups. Settings' own pages have their own menu. */
    more: NavLeaf[];
    setup: NavLeaf | null;
    help: NavLeaf | null;
};

/** One set of filled icons (Reicon) for every row, by the row's key. */
const REICONS: Record<string, ReiconName> = {
    home: 'home',
    settings: 'setting',
    projects: 'folder',
    machines: 'server',
    services: 'layers',
    updates: 'refresh',
    backups: 'archive',
    cloud: 'cloud',
    deployments: 'rocket',
    workflows: 'hierarchy',
    code: 'code',
    agents: 'magic-star',
    monitors: 'activity',
    logs: 'document-text',
    activity: 'history',
    evidence: 'shield-check',
    marketplace: 'element',
    fixes: 'magicpen',
    integrations: 'puzzle',
    partners: 'handshake',
    setup: 'task-square',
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
    const page = usePage<{ workspace?: { slug: string } }>();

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
            );
        }
        const activity = own('activity');
        if (activity) {
            activity.current = is(component, 'workspace/Activity');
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
        // (Partners) into Settings, anything else sits at the top with Home and Projects.
        const servers = (byKey.get('machines')?.children ?? [])
            .filter(
                (entry) =>
                    !['services', 'updates', 'backups'].includes(entry.key),
            )
            .map((entry) => child('machines', entry.key));
        const builtIn = new Set([
            'home',
            'projects',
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

        const groups: NavGroup[] = [
            {
                key: 'servers',
                label: trans('Servers'),
                items: present([
                    own('machines'),
                    child('machines', 'services'),
                    child('machines', 'updates'),
                    child('machines', 'backups'),
                    ...servers,
                ]),
                current: false,
                collapsible: false,
            },
            {
                key: 'deploy',
                label: trans('Deploy'),
                items: present([
                    deploymentsLeaf,
                    own('workflows'),
                    (() => {
                        // "Code" reads like source code; it's your setup written as files.
                        const code = child('developers', 'code');

                        return code
                            ? { ...code, label: trans('Config as code') }
                            : null;
                    })(),
                    child('developers', 'agents'),
                ]),
                current: false,
                collapsible: false,
            },
            {
                key: 'observe',
                label: trans('Observe'),
                items: present([
                    monitors,
                    logsLeaf,
                    activity,
                    evidenceLeaf,
                    fixesLeaf,
                ]),
                current: false,
                collapsible: false,
            },
        ];

        for (const group of groups) {
            group.items = group.items.map(lined);
            group.current = group.items.some((entry) => entry.current);
        }

        const setup = own('setup');

        return {
            top: present([
                own('home'),
                own('projects'),
                ...extensions
                    .filter((item) => item.section === 'menu')
                    .map(leaf),
            ]).map(lined),
            groups: groups.filter((group) => group.items.length > 0),
            more: present([
                own('integrations'),
                // Apps and automations to deploy or add here, and a place to share your own.
                {
                    key: 'marketplace',
                    label: trans('Marketplace'),
                    icon: 'layout-grid',
                    href: onWorkspace(marketplace.index(slug)).url,
                    current: is(component, 'workspace/Marketplace'),
                    fresh: true,
                },
                ...extensions
                    .filter((item) => item.section === 'other')
                    .map(leaf),
                {
                    key: 'settings',
                    label: trans('Settings'),
                    icon: 'settings-fill',
                    href:
                        workspaceSettings[0]?.href ??
                        own('settings')?.href ??
                        '',
                    current: [...workspaceSettings, ...accountSettings].some(
                        (entry) => entry.current,
                    ),
                },
            ]).map(lined),
            setup:
                setup && byKey.get('setup')?.section !== 'hidden'
                    ? lined(setup)
                    : null,
            help: (() => {
                const help = own('help');

                return help ? lined(help) : null;
            })(),
        };
    });
}

const OPEN_KEY = 'workspace-nav-open';

function readOpen(): string[] {
    try {
        const raw = window.localStorage.getItem(OPEN_KEY);
        const parsed: unknown = raw ? JSON.parse(raw) : null;

        return Array.isArray(parsed)
            ? parsed.filter(
                  (entry): entry is string => typeof entry === 'string',
              )
            : [];
    } catch {
        return [];
    }
}

const opened = ref<string[]>(typeof window === 'undefined' ? [] : readOpen());

function saveOpen(): void {
    try {
        window.localStorage.setItem(OPEN_KEY, JSON.stringify(opened.value));
    } catch {}
}

/** Settings starts shut and stays as you leave it, on this device; it opens when you're on one of its pages. */
export function useOpenGroups(nav: ComputedRef<GroupedNav>): {
    isOpen: (group: NavGroup) => boolean;
    toggle: (key: NavGroupKey) => void;
} {
    function toggle(key: NavGroupKey): void {
        opened.value = opened.value.includes(key)
            ? opened.value.filter((entry) => entry !== key)
            : [...opened.value, key];
        saveOpen();
    }

    watch(
        () =>
            nav.value.groups.find((group) => group.collapsible && group.current)
                ?.key,
        (key) => {
            if (key && !opened.value.includes(key)) {
                opened.value = [...opened.value, key];
                saveOpen();
            }
        },
        { immediate: true },
    );

    return {
        isOpen: (group: NavGroup) =>
            !group.collapsible || opened.value.includes(group.key),
        toggle,
    };
}
