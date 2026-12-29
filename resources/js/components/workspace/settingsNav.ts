import { trans } from 'laravel-vue-i18n';
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { Component, ComputedRef } from 'vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { extensionIcon } from '@/lib/extensionIcons';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import { home } from '@/routes/workspace';
import code from '@/routes/workspace/code';
import github from '@/routes/workspace/github';
import members from '@/routes/workspace/members';
import settings from '@/routes/workspace/settings';
import type { Workspace } from '@/types';

export type Section = {
    label: string;
    anchor: string;
    keywords?: string;
};

export type NavIcon = FilledIconName | Component;

export type NavItem = {
    key: string;
    label: string;
    description: string | null;
    icon: NavIcon;
    href: string;
    current: boolean;
    keywords: string;
    sections: Section[];
};

export type Result = {
    key: string;
    label: string;
    page: string | null;
    icon: NavIcon;
    href: string;
};

export type GroupKey = 'workspace' | 'machines' | 'developers' | 'account';

export type Group = {
    key: GroupKey;
    label: string;
    href: string;
    inSidebar: boolean;
    items: NavItem[];
};

type ExtensionSettingsItem = {
    key: string;
    label: string;
    description?: string;
    icon: string;
    path: string;
    group: string;
    component: string;
    keywords: string;
    sections: Section[];
};

/** A page an extension adds to the workspace, like Partners. */
type ExtensionPage = {
    key: string;
    label: string;
    icon: string;
    path: string;
    group: string;
    components: string[];
};

const EXTENSION_ICONS: Record<string, FilledIconName> = {
    billing: 'setup-fill',
    'credit-card': 'setup-fill',
    key: 'key-fill',
    lock: 'lock-fill',
    globe: 'globe-fill',
    database: 'database-fill',
    code: 'code-fill',
    users: 'user-fill',
};

function extensionNavIcon(name: string): NavIcon {
    return EXTENSION_ICONS[name] ?? extensionIcon(name);
}

export function useSettingsNav(): ComputedRef<Group[]> {
    const page = usePage<{
        workspace: Workspace;
        githubAppSetup?: boolean;
        extensions?: {
            nav: ExtensionPage[];
            settings: ExtensionSettingsItem[];
        } | null;
    }>();
    // The classic sidebar has its own row for Config as code.
    const { isNew } = useDashboardDesign();

    return computed<Group[]>(() =>
        withExtensions(
            ownGroups(
                page.props.workspace,
                page.component,
                page.props.githubAppSetup === true,
                isNew.value,
            ),
            page.props.extensions?.settings ?? [],
            isNew.value ? (page.props.extensions?.nav ?? []) : [],
            page.component,
        ).map((group, _, all) => {
            const onAccount = all.some(
                ({ key, items }) =>
                    key === 'account' && items.some((item) => item.current),
            );

            return {
                ...group,
                items: isNew.value ? inOrder(group.items) : group.items,
                // The classic menu adds your own settings only while you're on them; the new one
                // always has them, last.
                inSidebar: group.key !== 'account' || isNew.value || onAccount,
            };
        }),
    );
}

/** The new dashboard's order: what most people come for first. Pages not listed keep their place after these. */
const ORDER = [
    'workspace/settings/General',
    'workspace/settings/Members',
    'workspace/Billing',
    'workspace/settings/Domains',
    'workspace/settings/StatusPage',
    'workspace/settings/Theme',
    'workspace/settings/Mcp',
    'workspace/settings/Api',
    'code',
];

function inOrder(items: NavItem[]): NavItem[] {
    const place = (item: NavItem): number => {
        const index = ORDER.indexOf(item.key);

        return index === -1 ? ORDER.length : index;
    };

    return [...items].sort((a, b) => place(a) - place(b));
}

export function backHref(slug: string): string {
    return onWorkspace(home(slug)).url;
}

function withExtensions(
    own: Group[],
    extensions: ExtensionSettingsItem[],
    pages: ExtensionPage[],
    component: string,
): Group[] {
    return own.map((group) => ({
        ...group,
        items: [
            ...group.items,
            ...extensions
                .filter((extension) => extension.group === group.key)
                .map((extension) => ({
                    label: extension.label,
                    description: extension.description || null,
                    icon: extensionNavIcon(extension.icon),
                    href: workspacePath(extension.path),
                    key: extension.component,
                    current: component === extension.component,
                    keywords: extension.keywords,
                    sections: extension.sections,
                })),
            // In the new dashboard a workspace page like Partners is listed here, not in the sidebar.
            ...(group.key === 'workspace' ? pages : [])
                .filter(
                    (entry) =>
                        entry.group === 'workspace' && entry.key !== 'billing',
                )
                .map((entry) => ({
                    label: entry.label,
                    description: null,
                    icon: extensionNavIcon(entry.icon),
                    href: workspacePath(entry.path),
                    key: entry.key,
                    current: entry.components.includes(component),
                    keywords: '',
                    sections: [],
                })),
        ],
    }));
}

function ownGroups(
    workspace: Workspace,
    component: string,
    githubApp: boolean,
    paneled: boolean,
): Group[] {
    const slug = workspace.slug;
    const item = (
        label: string,
        icon: NavIcon,
        href: string,
        name: string,
        keywords: string,
        sections: Section[] = [],
        description: string | null = null,
    ): NavItem => ({
        label,
        description,
        icon,
        href,
        key: `workspace/settings/${name}`,
        current: component === `workspace/settings/${name}`,
        keywords,
        sections,
    });

    return [
        {
            key: 'workspace',
            label: trans('Workspace'),
            href: onWorkspace(settings.general(slug)).url,
            inSidebar: true,
            items: [
                item(
                    trans('General'),
                    'settings-fill',
                    onWorkspace(settings.general(slug)).url,
                    'General',
                    'name logo address',
                    [
                        {
                            label: trans('Alerts'),
                            anchor: 'alerts',
                            keywords:
                                'notifications email webhook slack discord telegram mute',
                        },
                        {
                            label: 'GitHub',
                            anchor: 'github',
                            keywords: 'git repositories repos deploy connect',
                        },
                        {
                            label: trans('Container registries'),
                            anchor: 'registries',
                            keywords: 'docker images ghcr private login',
                        },
                        {
                            label: trans('Danger zone'),
                            anchor: 'danger-zone',
                            keywords: 'delete workspace remove',
                        },
                    ],
                    trans('These apply to everyone in :name.', {
                        name: workspace.name,
                    }),
                ),
                item(
                    trans('Members'),
                    'user-fill',
                    onWorkspace(members.index(slug)).url,
                    'Members',
                    'team people users',
                    [
                        {
                            label: trans('Invite people'),
                            anchor: 'invite',
                            keywords: 'add teammate email',
                        },
                        {
                            label: trans('Pending invites'),
                            anchor: 'invites',
                            keywords: 'invitations',
                        },
                        {
                            label: trans('Roles'),
                            anchor: 'roles',
                            keywords: 'permissions admin owner access',
                        },
                    ],
                    trans('Who’s in :name, and what they can do.', {
                        name: workspace.name,
                    }),
                ),
                item(
                    trans('Domains'),
                    'globe-fill',
                    onWorkspace(settings.domains(slug)).url,
                    'Domains',
                    'custom domain dns cname ssl',
                ),
                item(
                    trans('Status page'),
                    'monitors-fill',
                    onWorkspace(settings.statusPage(slug)).url,
                    'StatusPage',
                    'public uptime incidents',
                ),
                item(
                    trans('Theme'),
                    'layers-fill',
                    onWorkspace(settings.theme(slug)).url,
                    'Theme',
                    'custom css colours colors brand look style template ai',
                ),
            ],
        },
        {
            key: 'machines',
            label: trans('Machines'),
            href: onWorkspace(settings.machinePolicies(slug)).url,
            inSidebar: true,
            items: [
                item(
                    trans('Machine policies'),
                    'machines-fill',
                    onWorkspace(settings.machinePolicies(slug)).url,
                    'MachinePolicies',
                    'daemon updates releases collect metrics defaults groups',
                ),
                item(
                    trans('Tags'),
                    'tag-fill',
                    onWorkspace(settings.tags(slug)).url,
                    'Tags',
                    'labels groups clients teams colors merge filter',
                ),
                item(
                    trans('Log storage'),
                    'database-fill',
                    onWorkspace(settings.logStorage(slug)).url,
                    'LogStorage',
                    'logs s3 bucket retention',
                ),
            ],
        },
        {
            key: 'developers',
            label: paneled ? trans('Connections') : trans('Developers'),
            href: onWorkspace(code.index(slug)).url,
            inSidebar: true,
            items: [
                item(
                    trans('API'),
                    'terminal-fill',
                    onWorkspace(settings.api(slug)).url,
                    'Api',
                    'api rest tokens',
                    [
                        {
                            label: trans('API keys'),
                            anchor: 'api-keys',
                            keywords: 'tokens',
                        },
                        {
                            label: trans('Recent requests'),
                            anchor: 'requests',
                        },
                    ],
                    trans('Use ServerOS from your own scripts and tools.'),
                ),
                item(
                    trans('AI and MCP'),
                    'sparkle-fill',
                    onWorkspace(settings.mcp(slug)).url,
                    'Mcp',
                    'claude chatgpt cursor assistant',
                    [
                        {
                            label: trans('Connect an AI app'),
                            anchor: 'connect',
                        },
                        {
                            label: trans('AI tool calls'),
                            anchor: 'tool-calls',
                            keywords: 'usage limit',
                        },
                        {
                            label: trans('Keys and connected apps'),
                            anchor: 'keys',
                            keywords: 'tokens',
                        },
                    ],
                    trans('Let your AI apps work with :name.', {
                        name: workspace.name,
                    }),
                ),
                ...(paneled
                    ? [
                          {
                              ...item(
                                  trans('Config as code'),
                                  'code-fill',
                                  onWorkspace(code.index(slug)).url,
                                  'Code',
                                  'yaml files git repository pull request',
                              ),
                              key: 'code',
                              current: component.startsWith('workspace/code/'),
                          },
                      ]
                    : []),
                ...(githubApp
                    ? [
                          item(
                              trans('GitHub App'),
                              'branch-fill',
                              onWorkspace(github.app(slug)).url,
                              'GitHubApp',
                              'github app repositories webhooks deploy keys',
                          ),
                      ]
                    : []),
            ],
        },
        {
            key: 'account',
            label: trans('Your account'),
            href: onWorkspace(settings.profile(slug)).url,
            inSidebar: true,
            items: [
                item(
                    trans('Profile'),
                    'user-fill',
                    onWorkspace(settings.profile(slug)).url,
                    'Profile',
                    'name avatar picture',
                    [
                        {
                            label: trans('Support report'),
                            anchor: 'support-report',
                            keywords:
                                'help ticket export diagnostics logs debug contact',
                        },
                        {
                            label: trans('Your emails from this workspace'),
                            anchor: 'emails',
                            keywords: 'notifications digest unsubscribe',
                        },
                    ],
                    paneled
                        ? trans(
                              'Your name, picture and emails, in every workspace.',
                          )
                        : trans(
                              'Only you see these. They follow you to every workspace.',
                          ),
                ),
                item(
                    trans('Appearance'),
                    'layout-grid',
                    onWorkspace(settings.appearance(slug)).url,
                    'Appearance',
                    'theme dark light mode',
                ),
                item(
                    trans('Security'),
                    'lock-fill',
                    onWorkspace(settings.security(slug)).url,
                    'Security',
                    'login sign in',
                    [
                        {
                            label: trans('Workspace security'),
                            anchor: 'workspace-security',
                            keywords: 'require two-factor 2fa',
                        },
                        {
                            label: trans('Password'),
                            anchor: 'password',
                        },
                        {
                            label: trans('Connected accounts'),
                            anchor: 'connected-accounts',
                            keywords: 'google github sign in',
                        },
                        {
                            label: trans('Two-factor authentication'),
                            anchor: 'two-factor',
                            keywords: '2fa authenticator otp recovery codes',
                        },
                        {
                            label: trans('Passkeys'),
                            anchor: 'passkeys',
                            keywords: 'touch id face id security key',
                        },
                        {
                            label: trans('Signed-in devices'),
                            anchor: 'devices',
                            keywords: 'sessions sign out',
                        },
                        {
                            label: trans('Recent security activity'),
                            anchor: 'security-activity',
                            keywords: 'log history',
                        },
                    ],
                ),
            ],
        },
    ];
}
