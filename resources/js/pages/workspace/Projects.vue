<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Check, Plus, Trash2 } from '@lucide/vue';
import { computed, onMounted, ref, watch } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashAvatar from '@/components/dash/DashAvatar.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import LogoStack from '@/components/dash/LogoStack.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ImportDialog from '@/components/imports/ImportDialog.vue';
import type { ImportPlatform, ImportSetup } from '@/components/imports/types';
import { ago, logoName, stackLabel } from '@/components/projects/format';
import ProjectIcon from '@/components/projects/ProjectIcon.vue';
import type { DashStatus, Summary } from '@/components/projects/types';
import SavedViewCreate from '@/components/saved-views/SavedViewCreate.vue';
import SavedViewTab from '@/components/saved-views/SavedViewTab.vue';
import TagChip from '@/components/tags/TagChip.vue';
import TagFilter from '@/components/tags/TagFilter.vue';
import TagPicker from '@/components/tags/TagPicker.vue';
import {
    matchesTags,
    sameTag,
    tagFilterFromUrl,
    tagFilterToUrl,
} from '@/components/tags/tags';
import type { Tag, TagMatch } from '@/components/tags/tags';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import { useSavedViews } from '@/composables/useSavedViews';
import type {
    SavedView,
    SavedViewSummaryRow,
} from '@/composables/useSavedViews';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import machineRoutes from '@/routes/workspace/machines';
import projectRoutes from '@/routes/workspace/projects';
import tagRoutes from '@/routes/workspace/tags';
import type { Workspace, WorkspaceAccess } from '@/types';

type EnvironmentRow = Summary & {
    id: number | null;
    name: string;
    preview: boolean;
};
type ProjectRow = {
    id: number;
    uid: string;
    name: string;
    icon: string | null;
    network: 'none' | 'pending' | 'up' | 'failed';
    createdAt: string | null;
    environments: EnvironmentRow[];
    tags: Tag[];
};
type Row = { project: ProjectRow; env: EnvironmentRow };
type SortKey = 'newest' | 'updated' | 'name' | 'status';
type ProjectView = {
    q: string | null;
    status: string[];
    machines: string[];
    sort: SortKey;
    env: string | null;
    tags: string[];
    match: TagMatch;
};

const props = defineProps<{
    workspace: Workspace;
    projects: ProjectRow[];
    tags: Tag[];
    savedViews: SavedView<ProjectView>[];
    activeView: number | null;
    importSetup?: ImportSetup | null;
}>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);
const canImport = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-settings') ??
        false,
);
const importing = ref(false);
const importMachine = ref<number | null>(null);
const importPlatform = ref<ImportPlatform | null>(null);

function openImport(
    machine: number | null = null,
    platform: ImportPlatform | null = null,
): void {
    importMachine.value = machine;
    importPlatform.value = platform;
    importing.value = true;
    router.reload({ only: ['importSetup'] });
}

const connectUrl = computed(
    () =>
        onWorkspace(
            machineRoutes.index(props.workspace.slug, {
                query: { connect: 1 },
            }),
        ).url,
);

function projectUrl(row: Row): string {
    const first = row.project.environments[0];

    return onWorkspace(
        projectRoutes.show(
            { workspace: props.workspace.slug, project: row.project.uid },
            row.env.id !== null && row.env.id !== first?.id
                ? { query: { env: row.env.id } }
                : undefined,
        ),
    ).url;
}

const tabs = computed(() => {
    const names: string[] = [];
    for (const project of props.projects) {
        for (const env of project.environments) {
            if (!env.preview && !names.includes(env.name)) names.push(env.name);
        }
    }

    return names;
});
const tab = ref<string | null>(null);
const query = ref('');
const statuses = ref<DashStatus[]>([]);
const machineFilter = ref<string[]>([]);
const sort = ref<SortKey>('newest');
const tagFilter = ref<number[]>([]);
const tagMatch = ref<TagMatch>('any');

const statusOptions: { value: DashStatus; label: string }[] = [
    { value: 'live', label: 'Live' },
    { value: 'deploying', label: 'Deploying' },
    { value: 'pending', label: 'Pending' },
    { value: 'down', label: 'Down' },
    { value: 'stopped', label: 'Stopped' },
];
const sortOptions: { value: SortKey; label: string }[] = [
    { value: 'newest', label: 'Newest first' },
    { value: 'updated', label: 'Last deployed' },
    { value: 'name', label: 'Name' },
    { value: 'status', label: 'Status' },
];
const statusOrder: DashStatus[] = [
    'down',
    'deploying',
    'pending',
    'stopped',
    'live',
];

const views = useSavedViews<ProjectView>({
    page: 'projects',
    workspace: () => props.workspace.slug,
    views: () => props.savedViews,
    active: () => props.activeView,
    defaults: {
        q: null,
        status: [],
        machines: [],
        sort: 'newest',
        env: null,
        tags: [],
        match: 'any',
    },
    current: () => ({
        q: query.value.trim() || null,
        status: [...statuses.value],
        machines: [...machineFilter.value],
        sort: sort.value,
        env: tab.value,
        tags: tagFilter.value.map(String),
        match: tagMatch.value,
    }),
    apply: (filters) => {
        query.value = filters.q ?? '';
        statuses.value = statusOptions
            .map((option) => option.value)
            .filter((value) => filters.status.includes(value));
        machineFilter.value = [...filters.machines];
        sort.value = sortOptions.some((option) => option.value === filters.sort)
            ? filters.sort
            : 'newest';
        tab.value = filters.env;
        tagFilter.value = (filters.tags ?? [])
            .map(Number)
            .filter((id) => props.tags.some((tag) => tag.id === id));
        tagMatch.value = filters.match === 'all' ? 'all' : 'any';
    },
});

if (!views.active) {
    const fromUrl = tagFilterFromUrl(props.tags);
    tagFilter.value = fromUrl.tags;
    tagMatch.value = fromUrl.match;
}

watch([tagFilter, tagMatch, () => views.active], () =>
    tagFilterToUrl(views.active ? [] : tagFilter.value, tagMatch.value),
);

const tagCounts = computed<Record<number, number>>(() => {
    const counts: Record<number, number> = {};
    for (const project of props.projects) {
        for (const tag of project.tags) {
            counts[tag.id] = (counts[tag.id] ?? 0) + 1;
        }
    }

    return counts;
});

function pickTab(env: string | null): void {
    views.leave();
    tab.value = env;
}

const tabRows = computed<Row[]>(() =>
    props.projects.flatMap((project) => {
        const env =
            tab.value === null
                ? project.environments[0]
                : project.environments.find((e) => e.name === tab.value);

        return env ? [{ project, env }] : [];
    }),
);

const machineOptions = computed(() =>
    [
        ...new Set([
            ...tabRows.value.flatMap((r) =>
                r.env.machine ? [r.env.machine.name] : [],
            ),
            ...machineFilter.value,
        ]),
    ].sort(),
);

const rows = computed<Row[]>(() => {
    const needle = query.value.trim().toLowerCase();
    const shown = tabRows.value.filter(({ project, env }) => {
        if (
            needle &&
            ![
                project.name,
                env.domain,
                env.machine?.name,
                env.kind?.name,
                ...project.tags.map((tag) => tag.name),
            ]
                .filter(Boolean)
                .some((text) => String(text).toLowerCase().includes(needle))
        ) {
            return false;
        }
        if (
            statuses.value.length &&
            !(env.state && statuses.value.includes(env.state))
        ) {
            return false;
        }

        if (
            !matchesTags(
                project.tags.map((tag) => tag.id),
                tagFilter.value,
                tagMatch.value,
            )
        ) {
            return false;
        }

        return !(
            machineFilter.value.length &&
            !(env.machine && machineFilter.value.includes(env.machine.name))
        );
    });

    if (sort.value === 'newest') return shown;

    return [...shown].sort((a, b) => {
        if (sort.value === 'name') {
            return a.project.name.localeCompare(b.project.name);
        }
        if (sort.value === 'status') {
            return (
                statusOrder.indexOf(a.env.state ?? 'pending') -
                    statusOrder.indexOf(b.env.state ?? 'pending') ||
                a.project.name.localeCompare(b.project.name)
            );
        }

        return (
            new Date(b.env.at ?? b.project.createdAt ?? 0).getTime() -
            new Date(a.env.at ?? a.project.createdAt ?? 0).getTime()
        );
    });
});

const filtering = computed(
    () => statuses.value.length + machineFilter.value.length,
);

function toggle<T>(list: T[], value: T): T[] {
    return list.includes(value)
        ? list.filter((v) => v !== value)
        : [...list, value];
}

const picked = ref<Record<string, boolean>>({});
const pickedUids = computed(() =>
    Object.entries(picked.value)
        .filter(([uid, on]) => on && props.projects.some((p) => p.uid === uid))
        .map(([uid]) => uid),
);
const allPicked = computed({
    get: () =>
        rows.value.length > 0 &&
        rows.value.every((r) => picked.value[r.project.uid]),
    set: (on: boolean) => {
        picked.value = on
            ? Object.fromEntries(rows.value.map((r) => [r.project.uid, true]))
            : {};
    },
});
const somePicked = computed(
    () => pickedUids.value.length > 0 && !allPicked.value,
);

watch(
    () => props.projects,
    () => {
        picked.value = Object.fromEntries(
            Object.entries(picked.value).filter(([uid]) =>
                props.projects.some((p) => p.uid === uid),
            ),
        );
    },
);

const creating = ref(false);
const name = ref('');
const saving = ref(false);

onMounted(() => {
    const query = new URLSearchParams(window.location.search);
    if (query.has('new') && canManage.value) {
        creating.value = true;
    }
    const from = query.get('import');
    if ((from === 'dokploy' || from === 'coolify') && canImport.value) {
        openImport(Number(query.get('machine')) || null, from);
    }
});

function create(): void {
    if (!name.value.trim()) return;
    saving.value = true;
    router.post(
        onWorkspace(projectRoutes.store(props.workspace.slug)).url,
        { name: name.value },
        {
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('Couldn’t create it.'),
                ),
            onFinish: () => (saving.value = false),
        },
    );
}

const removing = ref(false);
const removingBusy = ref(false);

function removePicked(): void {
    const queue = [...pickedUids.value];
    removingBusy.value = true;
    const next = (): void => {
        const uid = queue.shift();
        if (!uid) {
            removingBusy.value = false;
            removing.value = false;
            picked.value = {};

            return;
        }
        router.delete(
            onWorkspace(
                projectRoutes.destroy({
                    workspace: props.workspace.slug,
                    project: uid,
                }),
            ).url,
            {
                preserveScroll: true,
                onError: (errors) => {
                    queue.length = 0;
                    toast.error(
                        Object.values(errors)[0] ?? trans('That didn’t work.'),
                    );
                },
                onFinish: next,
            },
        );
    };
    next();
}

const tagging = ref(false);
const taggingBusy = ref(false);
const tagsToAdd = ref<string[]>([]);
const tagsToRemove = ref<number[]>([]);

const pickedProjects = computed(() =>
    props.projects.filter((project) => pickedUids.value.includes(project.uid)),
);
const pickedTags = computed(() => {
    const seen = new Map<number, Tag>();
    for (const project of pickedProjects.value) {
        for (const tag of project.tags) seen.set(tag.id, tag);
    }

    return [...seen.values()].sort((a, b) => a.name.localeCompare(b.name));
});

function openTagging(): void {
    tagsToAdd.value = [];
    tagsToRemove.value = [];
    tagging.value = true;
}

function applyTags(): void {
    const add = tagsToAdd.value;
    const remove = tagsToRemove.value.filter(
        (id) => !add.some((name) => sameTag(name, tagName(id))),
    );
    if (!add.length && !remove.length) {
        tagging.value = false;

        return;
    }
    taggingBusy.value = true;
    router.post(
        onWorkspace(tagRoutes.assign(props.workspace.slug)).url,
        {
            type: 'project',
            ids: pickedProjects.value.map((project) => project.id),
            add,
            remove,
        },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => (tagging.value = false),
            onError: (errors) =>
                toast.error(
                    Object.values(errors)[0] ?? trans('That didn’t work.'),
                ),
            onFinish: () => (taggingBusy.value = false),
        },
    );
}

function tagName(id: number): string {
    return props.tags.find((tag) => tag.id === id)?.name ?? '';
}

function stackText(env: EnvironmentRow): string {
    const labels = env.stack.map(stackLabel);
    const unique = [...new Set(labels)];
    if (unique.length <= 2) return unique.join(', ');

    return trans(':items +:more', {
        items: unique.slice(0, 2).join(', '),
        more: String(unique.length - 2),
    });
}

function stackLogos(env: EnvironmentRow): string[] {
    return env.stack.map((item) =>
        logoName(
            null,
            item.template,
            item.image,
            `${item.label ?? ''} ${item.name}`.trim(),
        ),
    );
}

function projectLogo(row: Row): string {
    const env =
        row.env.kind || row.env.image ? row.env : row.project.environments[0];

    return logoName(env?.kind ?? null, null, env?.image ?? null);
}

function either(items: string[], many: string): string {
    if (items.length > 2) return many;
    if (items.length === 2) {
        return trans(':first or :second', {
            first: items[0],
            second: items[1],
        });
    }

    return items[0] ?? '';
}

const pickedStatuses = computed(() =>
    statusOptions
        .filter((option) => statuses.value.includes(option.value))
        .map((option) => trans(option.label)),
);
const sortLabel = computed(() =>
    trans(
        sortOptions.find((option) => option.value === sort.value)?.label ??
            'Newest first',
    ),
);

const pickedTagNames = computed(() =>
    props.tags
        .filter((tag) => tagFilter.value.includes(tag.id))
        .map((tag) => tag.name),
);

const viewName = computed(() => {
    const parts: string[] = [];
    if (pickedStatuses.value.length) {
        parts.push(
            either(
                pickedStatuses.value.map((label, i) =>
                    i === 0 ? label : label.toLowerCase(),
                ),
                trans(':count statuses', {
                    count: String(pickedStatuses.value.length),
                }),
            ),
        );
    }
    if (pickedTagNames.value.length) {
        const names = pickedTagNames.value;
        parts.push(
            names.length > 2
                ? trans('tagged with :count tags', {
                      count: String(names.length),
                  })
                : names.length === 2 && tagMatch.value === 'all'
                  ? trans('tagged :first and :second', {
                        first: names[0],
                        second: names[1],
                    })
                  : trans('tagged :tags', { tags: either(names, '') }),
        );
    }
    if (machineFilter.value.length) {
        const machines = [...machineFilter.value].sort();
        parts.push(
            machines.length > 2
                ? trans('on :count machines', {
                      count: String(machines.length),
                  })
                : trans('on :machine', { machine: either(machines, '') }),
        );
    }
    if (tab.value) parts.push(trans('in :env', { env: tab.value }));
    const needle = query.value.trim();
    if (needle) {
        parts.push(
            trans('matching “:text”', {
                text: needle.length > 20 ? `${needle.slice(0, 20)}…` : needle,
            }),
        );
    }
    if (!parts.length && sort.value !== 'newest') {
        parts.push(
            trans('Sorted by :sort', { sort: sortLabel.value.toLowerCase() }),
        );
    }
    const name = parts.join(' ');

    return name
        ? (name.charAt(0).toUpperCase() + name.slice(1)).slice(0, 60)
        : trans('New view');
});

const viewSummary = computed<SavedViewSummaryRow[]>(() => {
    const needle = query.value.trim();

    return [
        {
            icon: 'branch-fill',
            label: trans('Environment'),
            value: tab.value ?? trans('All'),
        },
        {
            icon: 'search-fill',
            label: trans('Search'),
            value: needle ? `“${needle}”` : trans('None'),
            empty: !needle,
        },
        {
            icon: 'monitors-fill',
            label: trans('Status'),
            value: pickedStatuses.value.join(', ') || trans('Any'),
            empty: !pickedStatuses.value.length,
        },
        {
            icon: 'tag-fill',
            label: trans('Tags'),
            value: pickedTagNames.value.length
                ? pickedTagNames.value.length > 1 && tagMatch.value === 'all'
                    ? trans('All of :tags', {
                          tags: pickedTagNames.value.join(', '),
                      })
                    : pickedTagNames.value.join(', ')
                : trans('Any'),
            empty: !pickedTagNames.value.length,
        },
        {
            icon: 'machines-fill',
            label: trans('Machine'),
            value: [...machineFilter.value].sort().join(', ') || trans('Any'),
            empty: !machineFilter.value.length,
        },
        { icon: 'sort-fill', label: trans('Sort'), value: sortLabel.value },
    ];
});

const countLabel = computed(() => {
    const count = rows.value.length;

    return count === 1
        ? trans('1 project')
        : trans(':count projects', { count: String(count) });
});
</script>

<template>
    <Head :title="$t('Projects')" />

    <DashHeader :crumbs="[{ label: $t('Projects') }]">
        <template v-if="canManage || canImport" #actions>
            <DashButton
                v-if="canImport"
                icon="download"
                :label="$t('Import projects')"
                @click="openImport()"
            />
            <DashButton
                v-if="canManage"
                icon="plug"
                :label="$t('Connect machine')"
                :href="connectUrl"
            />
            <DashButton
                v-if="canManage"
                variant="primary"
                :icon="Plus"
                :label="$t('New project')"
                @click="creating = true"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <DashTabs>
            <DashTab
                :label="$t('All projects')"
                icon="table-fill"
                :active="!views.active && tab === null"
                @click="pickTab(null)"
            />
            <DashTab
                v-for="env in tabs"
                :key="env"
                :label="env"
                icon="branch-fill"
                :active="!views.active && tab === env"
                @click="pickTab(env)"
            />
            <SavedViewTab
                v-for="view in views.views"
                :key="view.id"
                :view="view"
                :views="views"
            />
            <template #after>
                <SavedViewCreate
                    :views="views"
                    :name="viewName"
                    :summary="viewSummary"
                />
            </template>
        </DashTabs>

        <div
            v-if="projects.length"
            class="flex min-h-14 shrink-0 flex-wrap items-center gap-2 px-5 py-3"
        >
            <SearchWell
                v-model="query"
                class="w-full max-w-[300px] max-sm:max-w-none"
                :placeholder="$t('Search by name, domain…')"
            />
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <ToolbarButton
                        icon="filter-fill"
                        :active="filtering > 0"
                        :label="
                            filtering
                                ? $t('Filter · :count', {
                                      count: String(filtering),
                                  })
                                : $t('Filter')
                        "
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-52 font-ui"
                    align="start"
                >
                    <DropdownMenuLabel
                        class="text-xs font-normal text-fg-muted"
                        >{{ $t('Status') }}</DropdownMenuLabel
                    >
                    <DropdownMenuItem
                        v-for="option in statusOptions"
                        :key="option.value"
                        role="menuitemcheckbox"
                        :aria-checked="statuses.includes(option.value)"
                        @select.prevent="
                            statuses = toggle(statuses, option.value)
                        "
                    >
                        <Check
                            class="size-4"
                            :class="
                                statuses.includes(option.value)
                                    ? 'opacity-100'
                                    : 'opacity-0'
                            "
                        />
                        {{ $t(option.label) }}
                    </DropdownMenuItem>
                    <template v-if="machineOptions.length">
                        <DropdownMenuSeparator />
                        <DropdownMenuLabel
                            class="text-xs font-normal text-fg-muted"
                            >{{ $t('Machine') }}</DropdownMenuLabel
                        >
                        <DropdownMenuItem
                            v-for="machine in machineOptions"
                            :key="machine"
                            role="menuitemcheckbox"
                            :aria-checked="machineFilter.includes(machine)"
                            @select.prevent="
                                machineFilter = toggle(machineFilter, machine)
                            "
                        >
                            <Check
                                class="size-4"
                                :class="
                                    machineFilter.includes(machine)
                                        ? 'opacity-100'
                                        : 'opacity-0'
                                "
                            />
                            {{ machine }}
                        </DropdownMenuItem>
                    </template>
                    <template v-if="filtering">
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            @select="
                                () => {
                                    statuses = [];
                                    machineFilter = [];
                                }
                            "
                        >
                            {{ $t('Clear filters') }}
                        </DropdownMenuItem>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
            <TagFilter
                v-if="tags.length"
                v-model="tagFilter"
                v-model:match="tagMatch"
                :tags="tags"
                :counts="tagCounts"
            />
            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <ToolbarButton
                        icon="sort-fill"
                        :active="sort !== 'newest'"
                        :label="$t('Sort by')"
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-44 font-ui"
                    align="start"
                >
                    <DropdownMenuItem
                        v-for="option in sortOptions"
                        :key="option.value"
                        role="menuitemradio"
                        :aria-checked="sort === option.value"
                        @select="sort = option.value"
                    >
                        <Check
                            class="size-4"
                            :class="
                                sort === option.value
                                    ? 'opacity-100'
                                    : 'opacity-0'
                            "
                        />
                        {{ $t(option.label) }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <span class="grow" />
            <template v-if="pickedUids.length && canManage">
                <span class="text-[12px]/4 whitespace-nowrap text-fg-muted">{{
                    pickedUids.length === 1
                        ? $t('1 selected')
                        : $t(':count selected', {
                              count: String(pickedUids.length),
                          })
                }}</span>
                <DashButton
                    size="sm"
                    icon="tag-fill"
                    :label="$t('Tag')"
                    @click="openTagging"
                />
                <DashButton
                    size="sm"
                    :icon="Trash2"
                    :label="$t('Delete')"
                    @click="removing = true"
                />
            </template>
            <span
                v-else
                class="hidden text-[12px]/4 whitespace-nowrap text-fg-muted sm:block"
                >{{ countLabel }}</span
            >
        </div>

        <div
            v-if="!projects.length"
            class="flex grow flex-col items-center justify-center border-t-[0.5px] border-edge-tabs px-6 pt-10 pb-16 text-center"
        >
            <EmptyArt kind="project-graph" />
            <h2
                class="mt-6 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{ $t('Put an app and its services together') }}
            </h2>
            <p class="mt-1 max-w-md text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    $t(
                        'Add an app you’ve deployed, then a database, a cache or storage. They can sit on different machines and still reach each other privately.',
                    )
                }}
            </p>
            <DashButton
                v-if="canManage"
                class="mt-5"
                :icon="Plus"
                :label="$t('New project')"
                @click="creating = true"
            />
        </div>

        <div v-else class="border-t-[0.5px] border-edge-tabs">
            <DashTable>
                <template #head>
                    <DashTh icon="projects-fill" :width="224" first>
                        <template v-if="canManage" #lead>
                            <DashCheckbox
                                v-model="allPicked"
                                :indeterminate="somePicked"
                                :label="$t('Select all')"
                            />
                        </template>
                        {{ $t('Project') }}
                        <template v-if="canManage" #trail>
                            <button
                                type="button"
                                class="flex cursor-pointer text-fg-muted transition-colors hover:text-fg-secondary"
                                :aria-label="$t('New project')"
                                @click="creating = true"
                            >
                                <FilledIcon name="plus-fill" />
                            </button>
                        </template>
                    </DashTh>
                    <DashTh icon="tag-fill" :width="184">{{
                        $t('Tags')
                    }}</DashTh>
                    <DashTh icon="layers-fill" :width="216">{{
                        $t('Stack')
                    }}</DashTh>
                    <DashTh icon="machines-fill" :width="176">{{
                        $t('Machine')
                    }}</DashTh>
                    <DashTh icon="globe-fill" :width="168">{{
                        $t('Domain')
                    }}</DashTh>
                    <DashTh icon="monitors-fill" :width="132">{{
                        $t('Status')
                    }}</DashTh>
                    <DashTh icon="user-fill" :width="160">{{
                        $t('Deployed by')
                    }}</DashTh>
                    <DashTh icon="activity-fill" fill>{{
                        $t('Updated')
                    }}</DashTh>
                </template>

                <DashTr
                    v-for="row in rows"
                    :key="`${row.project.uid}-${row.env.id}`"
                    clickable
                    :selected="!!picked[row.project.uid]"
                    @click="router.visit(projectUrl(row))"
                >
                    <DashTd first>
                        <template v-if="canManage" #lead>
                            <span class="flex" @click.stop>
                                <DashCheckbox
                                    v-model="picked[row.project.uid]"
                                    :label="
                                        $t('Select :name', {
                                            name: row.project.name,
                                        })
                                    "
                                />
                            </span>
                        </template>
                        <span class="flex min-w-0 items-center gap-2">
                            <ProjectIcon
                                :name="projectLogo(row)"
                                :chosen="row.env.icon"
                                :favicon="row.project.icon"
                            />
                            <a
                                :href="projectUrl(row)"
                                class="truncate font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                @click.prevent
                                >{{ row.project.name }}</a
                            >
                        </span>
                    </DashTd>
                    <DashTd>
                        <span
                            v-if="row.project.tags.length"
                            class="flex min-w-0 items-center gap-1 overflow-hidden"
                            :title="
                                row.project.tags
                                    .map((tag) => tag.name)
                                    .join(', ')
                            "
                        >
                            <TagChip
                                v-for="tag in row.project.tags.slice(0, 2)"
                                :key="tag.id"
                                :name="tag.name"
                                :color="tag.color"
                                size="sm"
                            />
                            <span
                                v-if="row.project.tags.length > 2"
                                class="shrink-0 text-[11.5px]/4 text-fg-muted tabular-nums"
                                >+{{ row.project.tags.length - 2 }}</span
                            >
                        </span>
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <template v-if="row.env.stack.length">
                            <LogoStack
                                :names="stackLogos(row.env)"
                                :icons="row.env.stack.map((item) => item.icon)"
                                :titles="
                                    row.env.stack.map(
                                        (item) => item.label || item.name,
                                    )
                                "
                            />
                            <span
                                class="truncate font-medium tracking-[-0.01em]"
                                >{{ stackText(row.env) }}</span
                            >
                        </template>
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <template v-if="row.env.machine">
                            <BrandLogo
                                :name="row.env.machine.provider"
                                :fallback="false"
                            />
                            <span
                                class="truncate font-medium tracking-[-0.01em]"
                                >{{ row.env.machine.name }}</span
                            >
                            <span
                                v-if="row.env.machine.provider"
                                class="truncate text-[12px]/4 tracking-[-0.005em] text-fg-tertiary"
                                >{{ row.env.machine.provider }}</span
                            >
                        </template>
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <span v-if="row.env.domain" class="truncate">{{
                            row.env.domain
                        }}</span>
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <StatusBadge
                            v-if="row.env.state"
                            :status="row.env.state"
                        />
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <template v-if="row.env.by">
                            <DashAvatar
                                :src="row.env.by.avatar"
                                :name="row.env.by.name"
                            />
                            <span
                                class="truncate font-medium tracking-[-0.01em]"
                                >{{ row.env.by.name }}</span
                            >
                        </template>
                        <span v-else class="text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <span class="text-fg-muted">{{
                            ago(row.env.at ?? row.project.createdAt)
                        }}</span>
                    </DashTd>
                </DashTr>

                <tr v-if="!rows.length">
                    <td colspan="8" class="px-5 py-10 text-center">
                        <p class="text-[13px]/5 text-fg-tertiary">
                            {{
                                tab && !tabRows.length
                                    ? $t('No project has :name yet.', {
                                          name: tab,
                                      })
                                    : $t('No projects match.')
                            }}
                        </p>
                    </td>
                </tr>
            </DashTable>
        </div>

        <ImportDialog
            v-if="canImport"
            v-model:open="importing"
            :workspace-slug="workspace.slug"
            :setup="importSetup ?? null"
            :machine="importMachine"
            :platform="importPlatform"
        />

        <Dialog v-model:open="creating">
            <DialogContent
                class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
            >
                <form class="flex flex-col gap-4 p-5" @submit.prevent="create">
                    <div class="flex flex-col gap-1">
                        <DialogTitle class="text-base/6 font-semibold">{{
                            $t('New project')
                        }}</DialogTitle>
                        <DialogDescription
                            class="text-[13px]/5 text-(--ds-text-muted)"
                        >
                            {{
                                $t(
                                    'Name it after the app, like Shop or Shop staging. You add what’s in it next.',
                                )
                            }}
                        </DialogDescription>
                    </div>
                    <Input
                        v-model="name"
                        maxlength="80"
                        required
                        autofocus
                        :placeholder="$t('Shop')"
                        :aria-label="$t('Project name')"
                    />
                    <div class="flex justify-end gap-2">
                        <DashButton
                            :label="$t('Cancel')"
                            @click="creating = false"
                        />
                        <DashButton
                            type="submit"
                            variant="primary"
                            :label="$t('Create project')"
                            :disabled="saving || !name.trim()"
                        />
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="tagging">
            <DialogContent
                class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
            >
                <form
                    class="flex flex-col gap-4 p-5"
                    @submit.prevent="applyTags"
                >
                    <div class="flex flex-col gap-1">
                        <DialogTitle class="text-base/6 font-semibold">{{
                            pickedUids.length === 1
                                ? $t('Tag 1 project')
                                : $t('Tag :count projects', {
                                      count: String(pickedUids.length),
                                  })
                        }}</DialogTitle>
                        <DialogDescription
                            class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                        >
                            {{
                                $t(
                                    'Add tags to all of them, or take tags off. Their other tags stay.',
                                )
                            }}
                        </DialogDescription>
                    </div>
                    <div class="flex flex-col gap-1.5">
                        <span
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('Add') }}</span
                        >
                        <TagPicker v-model="tagsToAdd" :tags="tags" />
                    </div>
                    <div v-if="pickedTags.length" class="flex flex-col gap-1.5">
                        <span
                            class="text-[13px]/5 font-medium text-(--ds-text-muted)"
                            >{{ $t('On them now') }}</span
                        >
                        <div class="flex flex-wrap items-center gap-1.5">
                            <TagChip
                                v-for="tag in pickedTags.filter(
                                    (tag) => !tagsToRemove.includes(tag.id),
                                )"
                                :key="tag.id"
                                :name="tag.name"
                                :color="tag.color"
                                removable
                                @remove="
                                    tagsToRemove = [...tagsToRemove, tag.id]
                                "
                            />
                        </div>
                        <p
                            v-if="tagsToRemove.length"
                            class="flex flex-wrap items-center gap-1.5 text-[12.5px]/5 text-(--ds-text-muted)"
                        >
                            {{ $t('Taking off:') }}
                            <span
                                v-for="id in tagsToRemove"
                                :key="id"
                                class="line-through"
                                >{{ tagName(id) }}</span
                            >
                            <button
                                type="button"
                                class="cursor-pointer underline-offset-2 hover:text-(--ds-text) hover:underline"
                                @click="tagsToRemove = []"
                            >
                                {{ $t('Undo') }}
                            </button>
                        </p>
                    </div>
                    <div class="flex justify-end gap-2">
                        <DashButton
                            :label="$t('Cancel')"
                            @click="tagging = false"
                        />
                        <DashButton
                            type="submit"
                            variant="primary"
                            :label="$t('Save tags')"
                            :loading="taggingBusy"
                            :disabled="
                                !tagsToAdd.length && !tagsToRemove.length
                            "
                        />
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="removing">
            <DialogContent
                class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
            >
                <div class="flex flex-col gap-4 p-5">
                    <div class="flex flex-col gap-1">
                        <DialogTitle class="text-base/6 font-semibold">{{
                            pickedUids.length === 1
                                ? $t('Delete 1 project?')
                                : $t('Delete :count projects?', {
                                      count: String(pickedUids.length),
                                  })
                        }}</DialogTitle>
                        <DialogDescription
                            class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                        >
                            {{
                                $t(
                                    'Everything in them keeps running, and apps keep the settings they were given. Their private networks are taken down, so apps on other machines lose the way to reach those services.',
                                )
                            }}
                        </DialogDescription>
                    </div>
                    <div class="flex justify-end gap-2">
                        <DashButton
                            :label="$t('Cancel')"
                            @click="removing = false"
                        />
                        <DashButton
                            variant="danger"
                            :label="$t('Delete')"
                            :loading="removingBusy"
                            @click="removePicked"
                        />
                    </div>
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
