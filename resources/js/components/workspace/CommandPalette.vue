<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import {
    SolarPulse as Activity,
    SolarLayoutGrid as LayoutGrid,
    SolarServer as Server,
    SolarWorkflow as Workflow,
    SolarCreditCard as CreditCard,
    SolarLayers as Layers,
    SolarScrollText as ScrollText,
    SolarUser as User,
} from '@/lib/solarIcons';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import type { Component } from 'vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import ReIcon from '@/components/icons/ReIcon.vue';
import type { ReiconName } from '@/components/icons/reicons';
import { useSettingsNav } from '@/components/workspace/settingsNav';
import {
    navReicon,
    useGroupedNav,
} from '@/components/workspace/shell/groupedNav';
import WorkspaceIcon from '@/components/workspace/WorkspaceIcon.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { useUpgradeLink } from '@/composables/useUpgradeLink';
import { useWorkspaceSwitch } from '@/composables/useWorkspaceSwitch';
import { workspaceInitial, workspaceTileColor } from '@/lib/workspaceTile';
import { onWorkspace, workspaceAddress } from '@/lib/workspaceRoute';
import { home, search } from '@/routes/workspace';
import logsRoutes from '@/routes/workspace/logs';
import monitorsRoutes from '@/routes/workspace/monitors';
import settingsRoutes from '@/routes/workspace/settings';
import workflowsRoutes from '@/routes/workspace/workflows';
import { index as workspacesIndex } from '@/routes/workspaces';
import type { Workspace, WorkspaceSummary } from '@/types';

const GROUPS = [
    'Machines',
    'Services',
    'Monitors',
    'Workflows',
    'Actions',
    'Pages',
    'Settings',
    'Workspaces',
] as const;

type Group = (typeof GROUPS)[number];

type Command = {
    id: string;
    group: Group;
    label: string;
    hint?: string;
    icon?: Component;
    filledIcon?: FilledIconName;
    /** The filled Reicon the new dashboard draws instead. */
    reicon?: ReiconName;
    workspace?: WorkspaceSummary;
    run: () => void;
};

const { manageShortcut = true } = defineProps<{
    manageShortcut?: boolean;
}>();

const open = defineModel<boolean>('open', { default: false });

const page = usePage<{ workspace?: Workspace }>();
const { switchTo } = useWorkspaceSwitch();
const upgrade = useUpgradeLink();

const query = ref('');
const activeIndex = ref(0);
const listId = 'command-palette-list';

function visit(url: string): void {
    open.value = false;
    router.visit(url);
}

const nav = useGroupedNav();
const settingsNav = useSettingsNav();
const { isNew } = useDashboardDesign();

// Every page the sidebar has, then every settings page, each with its own icon.
const pages = computed<Command[]>(() => {
    const slug = page.props.workspace?.slug;

    if (!slug) {
        return [];
    }

    const entries: Command[] = [];
    const seen = new Set<string>();
    const add = (
        group: Group,
        key: string,
        label: string,
        url: string,
        icon: FilledIconName | Component | undefined,
        external = false,
    ): void => {
        if (url === '' || seen.has(url)) {
            return;
        }

        seen.add(url);
        entries.push({
            id: `page:${key}:${label}`,
            group,
            label,
            filledIcon: typeof icon === 'string' ? icon : undefined,
            icon: typeof icon === 'string' ? undefined : icon,
            reicon: navReicon(key),
            run: () => (external ? openExternal(url) : visit(url)),
        });
    };

    const { top, groups, more, tabs, setup, help } = nav.value;
    for (const leaf of [
        ...top,
        ...groups.flatMap((group) => group.items),
        ...more.filter((leaf) => leaf.key !== 'settings'),
        ...tabs,
        ...(setup ? [setup] : []),
        ...(help ? [help] : []),
    ]) {
        add('Pages', leaf.key, leaf.label, leaf.href, leaf.icon, leaf.external);
    }

    const roadmap = page.props.brand?.roadmap;

    if (roadmap) {
        add('Pages', 'roadmap', trans('Roadmap'), roadmap, 'list-checks', true);
    }

    if (upgrade.value) {
        add(
            'Pages',
            'workspace/Billing',
            upgrade.value.label,
            upgrade.value.href,
            CreditCard,
        );
    }

    for (const group of settingsNav.value) {
        for (const item of group.items) {
            add('Settings', item.key, item.label, item.href, item.icon);
        }
    }

    add(
        'Settings',
        'workspace/settings/Profile',
        trans('Profile'),
        onWorkspace(settingsRoutes.profile(slug)).url,
        User,
    );

    return entries;
});

function openExternal(url: string): void {
    open.value = false;
    window.open(url, '_blank', 'noopener');
}

const workspaces = computed<Command[]>(() => {
    const current = page.props.workspace;

    const items: Command[] = page.props.workspaces.map((workspace) => ({
        id: `workspace:${workspace.id}`,
        group: 'Workspaces' as const,
        label: workspace.name,
        hint: workspaceAddress(workspace.url),
        workspace,
        run: () => {
            open.value = false;

            if (current && workspace.id === current.id) {
                router.visit(onWorkspace(home(current.slug)).url);
            } else if (current) {
                switchTo(workspace);
            } else {
                window.location.assign(workspace.switchUrl);
            }
        },
    }));

    items.push({
        id: 'workspace:all',
        group: 'Workspaces',
        label: trans('All workspaces'),
        icon: LayoutGrid,
        reicon: 'grid',
        run: () => {
            open.value = false;
            window.location.assign(
                new URL(workspacesIndex.url(), page.props.appUrl).href,
            );
        },
    });

    return items;
});

type Found = { label: string; hint: string | null; url: string };
const found = ref<Record<string, Found[]>>({});
let searchTimer: ReturnType<typeof setTimeout> | undefined;
let searchSeq = 0;

watch(query, (value) => {
    clearTimeout(searchTimer);
    const needle = value.trim();
    if (needle.length < 2 || !page.props.workspace) {
        found.value = {};

        return;
    }
    const slug = page.props.workspace.slug;
    searchTimer = setTimeout(async () => {
        const seq = ++searchSeq;
        try {
            const response = await fetch(
                onWorkspace(search(slug, { query: { q: needle } })).url,
                {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                },
            );
            if (response.ok && seq === searchSeq)
                found.value = await response.json();
        } catch {}
    }, 150);
});

const foundCommands = computed<Command[]>(() => {
    const icons: Record<string, Component> = {
        machines: Server,
        services: Layers,
        monitors: Activity,
        workflows: Workflow,
    };
    const reicons: Record<string, ReiconName> = {
        machines: 'server',
        services: 'layers',
        monitors: 'activity',
        workflows: 'hierarchy',
    };
    const groups: Record<string, Group> = {
        machines: 'Machines',
        services: 'Services',
        monitors: 'Monitors',
        workflows: 'Workflows',
    };

    return Object.entries(found.value).flatMap(([kind, items]) =>
        (items ?? []).map((item, i) => ({
            id: `${kind}:${i}:${item.url}`,
            group: groups[kind] ?? 'Pages',
            label: item.label,
            hint: item.hint ?? undefined,
            icon: icons[kind],
            reicon: reicons[kind],
            run: () => visit(item.url),
        })),
    );
});

const actions = computed<Command[]>(() => {
    if (!page.props.workspace) return [];
    const slug = page.props.workspace.slug;
    const needle = query.value.trim();
    const list: Command[] = [];
    if (needle.length >= 2) {
        list.push({
            id: 'action:logs',
            group: 'Actions',
            label: trans('Search logs for “:needle”', {
                needle: String(needle),
            }),
            icon: ScrollText,
            reicon: 'document-text',
            run: () =>
                visit(
                    onWorkspace(
                        logsRoutes.index(slug, { query: { q: needle } }),
                    ).url,
                ),
        });
    }
    list.push(
        {
            id: 'action:monitor',
            group: 'Actions',
            label: trans('New monitor'),
            icon: Plus,
            reicon: 'add-circle',
            run: () =>
                visit(
                    onWorkspace(
                        monitorsRoutes.index(slug, { query: { new: 1 } }),
                    ).url,
                ),
        },
        {
            id: 'action:workflow',
            group: 'Actions',
            label: trans('New workflow'),
            icon: Plus,
            reicon: 'add-circle',
            run: () =>
                visit(
                    onWorkspace(
                        workflowsRoutes.index(slug, { query: { new: 1 } }),
                    ).url,
                ),
        },
    );

    return list;
});

const results = computed(() => {
    const needle = query.value.trim().toLowerCase();
    const matches = (command: Command) =>
        needle === '' ||
        command.label.toLowerCase().includes(needle) ||
        (command.hint?.toLowerCase().includes(needle) ?? false);

    const all = [
        ...foundCommands.value,
        ...actions.value.filter((c) => c.id === 'action:logs' || matches(c)),
        ...pages.value.filter(matches),
        ...workspaces.value.filter(matches),
    ];

    return GROUPS.flatMap((group) => all.filter((c) => c.group === group));
});

const grouped = computed(() =>
    GROUPS.map((group) => ({
        group,
        items: results.value
            .map((command, index) => ({ command, index }))
            .filter(({ command }) => command.group === group),
    })).filter(({ items }) => items.length > 0),
);

watch(query, () => (activeIndex.value = 0));

watch(open, (isOpen) => {
    if (isOpen) {
        query.value = '';
        activeIndex.value = 0;
    }
});

function scrollActiveIntoView(): void {
    void nextTick(() =>
        document
            .getElementById(`command-${activeIndex.value}`)
            ?.scrollIntoView({ block: 'nearest' }),
    );
}

function onInputKeydown(event: KeyboardEvent): void {
    const count = results.value.length;

    if (event.key === 'ArrowDown' && count > 0) {
        event.preventDefault();
        activeIndex.value = (activeIndex.value + 1) % count;
        scrollActiveIntoView();
    } else if (event.key === 'ArrowUp' && count > 0) {
        event.preventDefault();
        activeIndex.value = (activeIndex.value - 1 + count) % count;
        scrollActiveIntoView();
    } else if (event.key === 'Enter') {
        event.preventDefault();
        results.value[activeIndex.value]?.run();
    }
}

function onWindowKeydown(event: KeyboardEvent): void {
    if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
        event.preventDefault();
        open.value = !open.value;
    }
}

const kbd =
    'flex h-[18px] min-w-[18px] items-center justify-center rounded-[5px] border-[0.5px] border-edge-control bg-surface-badge px-[5px] font-ui-mono text-[10.5px]/3.5 text-fg-tertiary dark:border-white/12 dark:bg-white/[0.06]';

onMounted(() => {
    if (manageShortcut) {
        window.addEventListener('keydown', onWindowKeydown);
    }
});
onBeforeUnmount(() => {
    if (manageShortcut) {
        window.removeEventListener('keydown', onWindowKeydown);
    }
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="ds-modal top-[18%] translate-y-0 gap-0 overflow-hidden p-0 font-ui text-fg-primary sm:max-w-[600px]"
            :show-close-button="false"
        >
            <DialogTitle class="sr-only">{{ $t('Search') }}</DialogTitle>
            <DialogDescription class="sr-only">
                {{ ' ' + $t('Jump to a page or switch workspace.') + ' ' }}
            </DialogDescription>

            <label
                class="flex h-[52px] items-center gap-3 border-b-[0.5px] border-edge-row px-4"
            >
                <ReIcon
                    name="search-outline"
                    :size="17"
                    class="shrink-0 text-fg-muted"
                />
                <span class="sr-only">{{
                    $t('Search pages and workspaces')
                }}</span>
                <input
                    v-model="query"
                    v-focus
                    type="text"
                    role="combobox"
                    aria-expanded="true"
                    :aria-controls="listId"
                    :aria-activedescendant="
                        results.length ? `command-${activeIndex}` : undefined
                    "
                    autocomplete="off"
                    spellcheck="false"
                    :placeholder="$t('Search pages and workspaces…')"
                    class="h-full min-w-0 grow bg-transparent text-[14.5px] tracking-[-0.01em] text-fg-primary outline-none placeholder:text-fg-faint"
                    @keydown="onInputKeydown"
                />
            </label>

            <div
                :id="listId"
                role="listbox"
                :aria-label="$t('Results')"
                class="ds-thin-scroll max-h-[min(420px,56vh)] scroll-py-2 overflow-y-auto p-2"
            >
                <p
                    v-if="results.length === 0"
                    class="px-3 py-10 text-center text-[13px]/5 text-fg-muted"
                >
                    {{ ' ' + $t('Nothing matches “:query”.', { query }) + ' ' }}
                </p>

                <div
                    v-for="(section, sectionIndex) in grouped"
                    :key="section.group"
                    :class="{ 'mt-2': sectionIndex > 0 }"
                >
                    <p
                        class="px-2.5 pt-1.5 pb-1 text-[11.5px]/4 font-medium text-fg-muted"
                        aria-hidden="true"
                    >
                        {{ $t(section.group) }}
                    </p>
                    <div
                        v-for="{ command, index } in section.items"
                        :id="`command-${index}`"
                        :key="command.id"
                        role="option"
                        :aria-selected="index === activeIndex"
                        class="group/cmd flex h-9 cursor-pointer items-center gap-3 rounded-[8px] px-2.5 text-[13.5px]/5 tracking-[-0.005em]"
                        :class="
                            index === activeIndex
                                ? 'bg-black/[0.055] text-fg-primary dark:bg-white/[0.075]'
                                : 'text-fg-secondary'
                        "
                        @mousemove="activeIndex = index"
                        @click="command.run()"
                    >
                        <span
                            class="flex size-4 shrink-0 items-center justify-center"
                            :class="
                                index === activeIndex
                                    ? 'text-fg-primary'
                                    : 'text-fg-muted'
                            "
                            aria-hidden="true"
                        >
                            <span
                                v-if="command.workspace"
                                class="flex size-4 items-center justify-center overflow-hidden rounded-[4px] text-[9px]/none font-semibold"
                                :class="
                                    workspaceTileColor(command.workspace.id)
                                "
                            >
                                <WorkspaceIcon
                                    v-if="isNew"
                                    :workspace="command.workspace"
                                />
                                <template v-else
                                    ><img
                                        v-if="command.workspace.logoUrl"
                                        :src="command.workspace.logoUrl"
                                        alt=""
                                        class="size-full object-cover"
                                    />
                                    <template v-else>{{
                                        workspaceInitial(command.workspace.name)
                                    }}</template></template
                                >
                            </span>
                            <ReIcon
                                v-else-if="
                                    command.reicon &&
                                    (isNew ||
                                        !(command.filledIcon || command.icon))
                                "
                                :name="command.reicon"
                                :size="16"
                            />
                            <FilledIcon
                                v-else-if="command.filledIcon"
                                :name="command.filledIcon"
                                :size="16"
                            />
                            <component
                                :is="command.icon"
                                v-else-if="command.icon"
                                class="size-4"
                                :stroke-width="1.6"
                            />
                        </span>
                        <span class="min-w-0 truncate">{{
                            command.label
                        }}</span>
                        <span
                            v-if="command.hint"
                            class="ml-auto min-w-0 shrink truncate pl-3 text-[12px]/4 text-fg-muted"
                        >
                            {{ command.hint }}
                        </span>
                    </div>
                </div>
            </div>

            <div
                class="flex h-10 items-center gap-4 border-t-[0.5px] border-edge-row px-4 text-[11.5px]/4 text-fg-muted pointer-coarse:hidden"
                aria-hidden="true"
            >
                <span class="flex items-center gap-1.5">
                    <kbd :class="kbd">↑</kbd><kbd :class="kbd">↓</kbd>
                    {{ $t('Move') }}
                </span>
                <span class="flex items-center gap-1.5">
                    <kbd :class="kbd">↵</kbd>
                    {{ $t('Open') }}
                </span>
                <span class="ml-auto flex items-center gap-1.5">
                    <kbd :class="kbd">Esc</kbd>
                    {{ $t('Close') }}
                </span>
            </div>
        </DialogContent>
    </Dialog>
</template>
