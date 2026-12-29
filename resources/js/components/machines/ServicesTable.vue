<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { Check, ChevronDown, Search } from '@lucide/vue';
import {
    SolarEye as Eye,
    SolarEyeOff as EyeOff,
    SolarFolderPlus as FolderPlus,
} from '@/lib/solarIcons';
import { computed, ref, watch } from 'vue';
import CpuBar from '@/components/machines/CpuBar.vue';
import {
    bytes,
    passes,
    processColumns,
    serviceColumns,
    statusGroup,
} from '@/components/machines/serviceFormat';
import type {
    OtherProcesses,
    Service,
    ServiceFilter,
    ServiceStat,
} from '@/components/machines/serviceFormat';
import ServiceGroupRow from '@/components/machines/ServiceGroupRow.vue';
import BuildingServiceRow from '@/components/machines/BuildingServiceRow.vue';
import type { BuildingService } from '@/components/machines/buildingServices';
import ServiceRow from '@/components/machines/ServiceRow.vue';
import SortHeader from '@/components/machines/SortHeader.vue';
import {
    groupValue,
    nextSort,
    serviceValue,
    sortRows,
} from '@/components/machines/serviceSort';
import type {
    ServiceSortKey,
    SortState,
} from '@/components/machines/serviceSort';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import GroupDialog from '@/components/workspace/GroupDialog.vue';
import ImageUploadField from '@/components/workspace/ImageUploadField.vue';
import type { GroupDialogItem } from '@/components/workspace/GroupDialog.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import serviceGroupsRoutes from '@/routes/workspace/service-groups';

export type { Service, ServiceStat } from '@/components/machines/serviceFormat';

export type ServiceGroup = {
    id: number;
    name: string;
    services: string[];
    iconUrl?: string | null;
};

const props = withDefaults(
    defineProps<{
        services: Service[];
        stats: Record<string, ServiceStat>;
        machineId: number;
        groups?: ServiceGroup[];
        canManage?: boolean;
        building?: BuildingService[];
        other?: OtherProcesses | null;
    }>(),
    { groups: () => [], canManage: false, building: () => [], other: null },
);
const page = usePage<{ workspace: { slug: string } }>();

const emit = defineEmits<{ 'open-log': [jobId: string] }>();

type StatusFilter = ServiceFilter;

const filter = ref<StatusFilter>('all');
const search = ref('');
const sort = ref<SortState>({ key: 'cpu', dir: 'desc' });

const showHidden = ref(false);
const hiddenCount = computed(
    () => props.services.filter((service) => service.hidden).length,
);
const services = computed(() =>
    showHidden.value
        ? props.services
        : props.services.filter((service) => !service.hidden),
);

watch(hiddenCount, (count) => {
    if (count === 0) showHidden.value = false;
});

const selected = ref<string[]>([]);
const selectedServices = computed(() =>
    props.services.filter((service) => selected.value.includes(service.key)),
);
const hiding = ref(false);

function toggleSelected(service: Service): void {
    selected.value = selected.value.includes(service.key)
        ? selected.value.filter((key) => key !== service.key)
        : [...selected.value, service.key];
}

function setHidden(hidden: boolean): void {
    const keys = selectedServices.value
        .filter((service) => !!service.hidden !== hidden)
        .map((service) => service.key);
    if (keys.length === 0) return;

    router.put(
        onWorkspace(
            machinesRoutes.services.hide({
                workspace: page.props.workspace.slug,
                machine: props.machineId,
            }),
        ).url,
        { services: keys, hidden },
        {
            preserveScroll: true,
            preserveState: true,
            onStart: () => (hiding.value = true),
            onFinish: () => (hiding.value = false),
            onSuccess: () => (selected.value = []),
        },
    );
}

function statFor(service: Service): ServiceStat | null {
    return props.stats[service.key] ?? null;
}

const tabs = computed(() =>
    (
        [
            ['all', trans('All')],
            ['managed', trans('Managed')],
            ['running', trans('Running')],
            ['stopped', trans('Stopped')],
            ['problems', trans('Problems')],
        ] as const
    ).map(([value, label]) => ({
        value,
        label,
        count: services.value.filter((s) => passes(s, value)).length,
    })),
);

const sortOptions: {
    value: ServiceSortKey;
    label: string;
    dir: 'asc' | 'desc';
}[] = [
    { value: 'cpu', label: trans('CPU usage'), dir: 'desc' },
    { value: 'memory', label: trans('Memory'), dir: 'desc' },
    { value: 'uptime', label: trans('Uptime'), dir: 'desc' },
    { value: 'name', label: trans('Name'), dir: 'asc' },
    { value: 'status', label: trans('Status'), dir: 'asc' },
    { value: 'ports', label: trans('Ports'), dir: 'asc' },
];

const sortLabel = computed(
    () => sortOptions.find((o) => o.value === sort.value.key)?.label ?? '',
);

/** Picking a column from the Sort menu starts it in its natural direction. */
function chooseSort(key: ServiceSortKey): void {
    const option = sortOptions.find((o) => o.value === key);
    sort.value = { key, dir: option?.dir ?? 'asc' };
}

/** Clicking a column header sorts by it, or flips the direction when it already is. */
function toggleSort(key: ServiceSortKey): void {
    sort.value = nextSort(sort.value, key);
}

/** The Sort menu's Ascending/Descending item: the opposite direction for the same column. */
function flipSort(): void {
    sort.value = {
        key: sort.value.key,
        dir: sort.value.dir === 'asc' ? 'desc' : 'asc',
    };
}

function sortDirOf(key: ServiceSortKey): 'asc' | 'desc' | null {
    return sort.value.key === key ? sort.value.dir : null;
}

/** The service's own name as its row shows it (label, then app, found, name). */
function shownName(service: Service): string {
    return service.label ?? service.app ?? service.found ?? service.name;
}

function sortedServices(list: Service[], now: number): Service[] {
    return sortRows(
        list,
        (service) =>
            serviceValue(
                { ...service, name: shownName(service) },
                statFor(service),
                sort.value.key,
                false,
                now,
            ),
        shownName,
        sort.value,
    );
}

function sortedGroups<T extends { name: string; services: Service[] }>(
    entries: T[],
    now: number,
): T[] {
    return sortRows(
        entries,
        (entry) =>
            sort.value.key === 'name'
                ? entry.name.toLocaleLowerCase()
                : groupValue(
                      entry.services,
                      entry.services.map(statFor),
                      sort.value.key,
                      false,
                      now,
                  ),
        (entry) => entry.name,
        sort.value,
    );
}

const needle = computed(() => search.value.trim().toLowerCase());

const showOther = ref(false);
const otherRows = computed(() =>
    (props.other?.top ?? []).filter(
        (group) =>
            !needle.value ||
            `${group.kernel ? trans('Kernel') : group.name} ${group.user}`
                .toLowerCase()
                .includes(needle.value),
    ),
);

watch(
    () => props.other === null,
    (gone) => {
        if (gone) showOther.value = false;
    },
);

function matches(service: Service): boolean {
    return (
        passes(service, filter.value) &&
        (!needle.value ||
            `${service.label ?? ''} ${service.app ?? ''} ${service.found ?? ''} ${service.name} ${service.manager} ${service.kind} ${service.ports.join(' ')}`
                .toLowerCase()
                .includes(needle.value))
    );
}

type Entry = {
    id: string;
    kind: 'group' | 'stack';
    name: string;
    group: ServiceGroup | null;
    services: Service[];
};

function memberKey(service: Service): string {
    return service.app ? `app:${service.app}` : service.key;
}

const byKey = computed(() => {
    const map = new Map<string, Service>();
    for (const service of services.value) {
        map.set(service.key, service);
        map.set(memberKey(service), service);
    }
    return map;
});

const grouping = computed(() => {
    const entries: Omit<Entry, 'services'>[] = [];
    const members = new Map<string, Service[]>();
    const taken = new Set<string>();

    for (const group of props.groups) {
        const id = `g:${group.id}`;
        const inside = group.services
            .map((key) => byKey.value.get(key))
            .filter((service): service is Service => !!service);

        inside.forEach((service) => taken.add(service.key));
        entries.push({ id, kind: 'group', name: group.name, group });
        members.set(id, inside);
    }

    const stacks = new Map<string, Service[]>();
    for (const service of services.value) {
        const project = service.details?.compose_project;
        if (project && !taken.has(service.key)) {
            stacks.set(project, [...(stacks.get(project) ?? []), service]);
        }
    }
    for (const [project, inside] of stacks) {
        if (inside.length < 2) continue;

        const id = `s:${project}`;
        inside.forEach((service) => taken.add(service.key));
        entries.push({
            id,
            kind: 'stack',
            name: project.replace(/^serveros-/, ''),
            group: null,
        });
        members.set(id, inside);
    }

    return { entries, members, taken };
});

const groupRows = computed<Entry[]>(() => {
    const { entries, members } = grouping.value;
    const now = Date.now() / 1000;

    return sortedGroups(
        entries
            .map((entry) => {
                const all = members.get(entry.id) ?? [];
                const nameHit =
                    !!needle.value &&
                    entry.name.toLowerCase().includes(needle.value);

                return {
                    ...entry,
                    services: sortedServices(
                        nameHit
                            ? all.filter((s) => passes(s, filter.value))
                            : all.filter(matches),
                        now,
                    ),
                };
            })
            .filter(
                (entry) =>
                    entry.services.length > 0 ||
                    (entry.kind === 'group' &&
                        !needle.value &&
                        filter.value === 'all'),
            ),
        now,
    );
});

const loose = computed(() =>
    sortedServices(
        services.value
            .filter((service) => !grouping.value.taken.has(service.key))
            .filter(matches),
        Date.now() / 1000,
    ),
);

const empty = computed(
    () =>
        groupRows.value.length === 0 &&
        loose.value.length === 0 &&
        props.building.length === 0,
);

const storageKey = computed(() => `serveros:open-groups:${props.machineId}`);

function readOpen(): Set<string> {
    try {
        return new Set(
            JSON.parse(localStorage.getItem(storageKey.value) ?? '[]'),
        );
    } catch {
        return new Set();
    }
}

const open = ref<Set<string>>(
    typeof window === 'undefined' ? new Set() : readOpen(),
);

watch(open, (value) => {
    try {
        localStorage.setItem(storageKey.value, JSON.stringify([...value]));
    } catch {}
});

function isOpen(entry: Entry): boolean {
    return (
        open.value.has(entry.id) ||
        (!!needle.value && entry.services.length > 0)
    );
}

function toggle(entry: Entry): void {
    const next = new Set(open.value);

    if (next.has(entry.id)) {
        next.delete(entry.id);
    } else {
        next.add(entry.id);
    }

    open.value = next;
}

const dialogOpen = ref(false);
const editing = ref<ServiceGroup | null>(null);
const editingNow = computed(
    () =>
        props.groups.find((group) => group.id === editing.value?.id) ??
        editing.value,
);
const initialName = ref('');
const initialSelected = ref<string[]>([]);
const saving = ref(false);
const errors = ref<Record<string, string>>({});

const dialogItems = computed<GroupDialogItem<string>[]>(() => {
    const inGroup = new Map<string, string>();
    for (const group of props.groups) {
        if (group.id === editing.value?.id) continue;
        group.services.forEach((key) => {
            const service = byKey.value.get(key);
            inGroup.set(service ? memberKey(service) : key, group.name);
        });
    }

    return [...props.services]
        .sort((a, b) => a.name.localeCompare(b.name))
        .map((service) => ({
            id: memberKey(service),
            label:
                service.label ?? service.app ?? service.found ?? service.name,
            detail: `${[service.manager, service.kind].filter(Boolean).join(' · ')}${service.ports.length ? ` · ${service.ports.map((p) => `:${p}`).join(' ')}` : ''}`,
            groupName: inGroup.get(memberKey(service)) ?? null,
        }));
});

function startNew(name = '', keys: string[] = []): void {
    editing.value = null;
    initialName.value = name;
    initialSelected.value = keys;
    errors.value = {};
    dialogOpen.value = true;
}

function startEdit(group: ServiceGroup): void {
    editing.value = group;
    initialName.value = group.name;
    initialSelected.value = group.services.map((key) => {
        const service = byKey.value.get(key);
        return service ? memberKey(service) : key;
    });
    errors.value = {};
    dialogOpen.value = true;
}

function groupArgs(group: number) {
    return {
        workspace: page.props.workspace.slug,
        machine: props.machineId,
        group,
    };
}

function groupIconUrl(group: number): string {
    return onWorkspace(serviceGroupsRoutes.icon.update(groupArgs(group))).url;
}

function save({ name, ids }: { name: string; ids: string[] }): void {
    const group = editing.value;
    const payload = { name, services: ids };
    const options = {
        preserveScroll: true,
        preserveState: true,
        onStart: () => (saving.value = true),
        onFinish: () => (saving.value = false),
        onError: (bag: Record<string, string>) => (errors.value = bag),
        onSuccess: () => {
            dialogOpen.value = false;
            if (!group) {
                const created = props.groups.find(
                    (g) => g.name === name && !open.value.has(`g:${g.id}`),
                );
                if (created) {
                    open.value = new Set(open.value).add(`g:${created.id}`);
                }
            }
        },
    };

    if (group) {
        router.put(
            onWorkspace(serviceGroupsRoutes.update(groupArgs(group.id))).url,
            payload,
            options,
        );
    } else {
        router.post(
            onWorkspace(
                serviceGroupsRoutes.store({
                    workspace: page.props.workspace.slug,
                    machine: props.machineId,
                }),
            ).url,
            payload,
            options,
        );
    }
}

function remove(group: ServiceGroup): void {
    router.delete(
        onWorkspace(serviceGroupsRoutes.destroy(groupArgs(group.id))).url,
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => (dialogOpen.value = false),
        },
    );
}

function keepStack(entry: Entry): void {
    startNew(
        entry.name,
        grouping.value.members.get(entry.id)?.map(memberKey) ?? [],
    );
}

defineExpose({ startNew });
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <div class="max-w-full overflow-x-auto">
                <div
                    class="ds-segments"
                    role="group"
                    :aria-label="$t('Filter by status')"
                >
                    <button
                        v-for="option in tabs"
                        :key="option.value"
                        type="button"
                        class="cursor-pointer gap-1.5"
                        :aria-pressed="!showOther && filter === option.value"
                        @click="
                            filter = option.value;
                            showOther = false;
                        "
                    >
                        {{ option.label }}
                        <span
                            class="text-xs/4 tabular-nums"
                            :class="
                                !showOther && filter === option.value
                                    ? 'text-(--ds-text-muted)'
                                    : 'text-(--ds-text-faint)'
                            "
                        >
                            {{ option.count }}
                        </span>
                    </button>
                    <button
                        v-if="other"
                        type="button"
                        class="cursor-pointer gap-1.5"
                        :aria-pressed="showOther"
                        :title="
                            $t(
                                'Not services: started from a login session, cron or the kernel',
                            )
                        "
                        @click="showOther = true"
                    >
                        {{ $t('Other processes') }}
                        <span
                            class="text-xs/4 tabular-nums"
                            :class="
                                showOther
                                    ? 'text-(--ds-text-muted)'
                                    : 'text-(--ds-text-faint)'
                            "
                        >
                            {{ other.top.length }}
                        </span>
                    </button>
                </div>
            </div>

            <div class="ml-auto flex flex-wrap items-center gap-2">
                <label
                    class="ds-raised-button w-full cursor-text focus-within:outline-2 focus-within:outline-offset-2 focus-within:outline-(--ds-ring) sm:w-60"
                >
                    <Search
                        class="size-3.5 shrink-0 text-(--ds-text-muted)"
                        :stroke-width="1.6"
                    />
                    <span class="sr-only">{{
                        showOther
                            ? $t('Search processes')
                            : $t('Search services')
                    }}</span>
                    <input
                        v-model="search"
                        type="search"
                        :placeholder="
                            showOther
                                ? $t('Search processes')
                                : $t('Search services')
                        "
                        class="h-full min-w-0 grow bg-transparent text-[13px]/4 text-(--ds-text) outline-none placeholder:text-(--ds-text-faint) [&::-webkit-search-cancel-button]:hidden"
                    />
                </label>

                <template v-if="!showOther && canManage && selected.length">
                    <button
                        v-if="selectedServices.some((s) => !s.hidden)"
                        type="button"
                        class="ds-raised-button cursor-pointer text-[13px]!"
                        :disabled="hiding"
                        @click="setHidden(true)"
                    >
                        <EyeOff
                            class="size-3.5 text-(--ds-text-muted)"
                            :stroke-width="1.75"
                        />
                        {{ $t('Hide') }}
                        <span class="font-medium tabular-nums">{{
                            selectedServices.filter((s) => !s.hidden).length
                        }}</span>
                    </button>
                    <button
                        v-if="selectedServices.some((s) => s.hidden)"
                        type="button"
                        class="ds-raised-button cursor-pointer text-[13px]!"
                        :disabled="hiding"
                        @click="setHidden(false)"
                    >
                        <Eye
                            class="size-3.5 text-(--ds-text-muted)"
                            :stroke-width="1.75"
                        />
                        {{ $t('Unhide') }}
                        <span class="font-medium tabular-nums">{{
                            selectedServices.filter((s) => s.hidden).length
                        }}</span>
                    </button>
                    <button
                        type="button"
                        class="ds-raised-button cursor-pointer text-[13px]!"
                        @click="selected = []"
                    >
                        {{ ' ' + $t('Clear') + ' ' }}
                    </button>
                </template>

                <button
                    v-if="!showOther && hiddenCount > 0"
                    type="button"
                    class="ds-raised-button cursor-pointer text-[13px]!"
                    :aria-pressed="showHidden"
                    @click="showHidden = !showHidden"
                >
                    <component
                        :is="showHidden ? EyeOff : Eye"
                        class="size-3.5 text-(--ds-text-muted)"
                        :stroke-width="1.75"
                    />
                    {{
                        showHidden ? $t('Leave out hidden') : $t('Show hidden')
                    }}
                    <span class="text-(--ds-text-muted) tabular-nums">{{
                        hiddenCount
                    }}</span>
                </button>

                <button
                    v-if="!showOther && canManage"
                    type="button"
                    class="ds-raised-button cursor-pointer text-[13px]!"
                    @click="startNew()"
                >
                    <FolderPlus
                        class="size-3.5 text-(--ds-text-muted)"
                        :stroke-width="1.75"
                    />
                    {{ $t('New group') + ' ' }}
                </button>

                <DropdownMenu v-if="!showOther">
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="ds-raised-button cursor-pointer text-[13px]!"
                        >
                            <span class="text-(--ds-text-muted)">{{
                                $t('Sort')
                            }}</span>
                            <span class="font-medium">{{ sortLabel }}</span>
                            <ChevronDown
                                class="size-2.5 text-(--ds-text-muted)"
                                :stroke-width="2"
                            />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        class="ds-modal min-w-40 font-ui"
                        align="end"
                    >
                        <DropdownMenuItem
                            v-for="option in sortOptions"
                            :key="option.value"
                            @select="chooseSort(option.value)"
                        >
                            {{ option.label }}
                            <Check
                                v-if="sort.key === option.value"
                                class="ml-auto size-3.5"
                            />
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem @select="flipSort()">
                            {{
                                sort.dir === 'asc'
                                    ? $t('Descending')
                                    : $t('Ascending')
                            }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>

        <div
            v-if="showOther && other"
            class="ds-tile overflow-x-auto"
            role="table"
            :aria-label="$t('Other processes')"
        >
            <div
                class="ds-tile-head hidden h-9.5 border-b border-(--ds-divider) px-4 text-xs/4 font-medium text-(--ds-text-muted) md:grid"
                :class="processColumns"
                role="row"
            >
                <span role="columnheader">{{ $t('Process') }}</span>
                <span role="columnheader">{{ $t('User') }}</span>
                <span role="columnheader">{{ $t('CPU') }}</span>
                <span role="columnheader">{{ $t('Memory') }}</span>
                <span role="columnheader">{{ $t('Processes') }}</span>
            </div>

            <div
                v-for="group in otherRows"
                :key="`${group.user}-${group.name}-${group.kernel}`"
                class="border-b border-(--ds-divider) px-4 py-2.5 text-[13px]/4"
                :class="processColumns"
                role="row"
            >
                <span class="flex min-w-0 flex-col gap-0.5" role="cell">
                    <span v-if="group.kernel" class="truncate font-medium">{{
                        $t('Kernel')
                    }}</span>
                    <span
                        v-else
                        class="truncate font-ui-mono text-[12.5px]/4 font-medium"
                        :title="group.name"
                        >{{ group.name }}</span
                    >
                    <span
                        class="truncate text-xs text-(--ds-text-muted) md:hidden"
                        >{{ group.user }} · {{ bytes(group.memUsed) }}</span
                    >
                </span>
                <span
                    class="hidden truncate text-(--ds-text-secondary) md:block"
                    role="cell"
                    >{{ group.user || '—' }}</span
                >
                <span class="flex min-w-0 items-center gap-2" role="cell">
                    <CpuBar
                        :cpu="Math.round(group.cpu)"
                        themed
                        class="min-w-0 grow"
                    />
                </span>
                <span class="hidden tabular-nums md:block" role="cell">{{
                    group.kernel ? '—' : bytes(group.memUsed)
                }}</span>
                <span class="hidden tabular-nums md:block" role="cell">{{
                    group.processes
                }}</span>
            </div>

            <p
                v-if="otherRows.length === 0"
                class="border-b border-(--ds-divider) px-4 py-8 text-center text-[13px]/5 text-(--ds-text-muted)"
            >
                {{
                    other.top.length
                        ? $t('No processes match this search.')
                        : $t(
                              'Nothing outside your services is using much right now.',
                          )
                }}
            </p>

            <p
                class="flex flex-wrap items-center gap-x-4 gap-y-1 px-4 py-2.5 text-xs/4 text-(--ds-text-muted)"
            >
                <span>{{
                    $t(
                        'Not services: started from a login session, cron or the kernel',
                    )
                }}</span>
                <span class="ml-auto tabular-nums">{{
                    $t(':cpu% CPU and :memory in total', {
                        cpu: String(Math.round(other.cpu)),
                        memory: bytes(other.memUsed),
                    })
                }}</span>
            </p>
        </div>

        <div
            v-else
            class="ds-tile overflow-x-auto"
            role="table"
            :aria-label="$t('Services')"
        >
            <div
                class="ds-tile-head hidden h-9.5 border-b border-(--ds-divider) px-4 text-xs/4 font-medium text-(--ds-text-muted) md:grid"
                :class="serviceColumns"
                role="row"
            >
                <SortHeader
                    :label="$t('Service')"
                    :dir="sortDirOf('name')"
                    @sort="toggleSort('name')"
                />
                <SortHeader
                    :label="$t('Status')"
                    :dir="sortDirOf('status')"
                    @sort="toggleSort('status')"
                />
                <SortHeader
                    :label="$t('CPU')"
                    :dir="sortDirOf('cpu')"
                    @sort="toggleSort('cpu')"
                />
                <SortHeader
                    :label="$t('Memory')"
                    :dir="sortDirOf('memory')"
                    @sort="toggleSort('memory')"
                />
                <SortHeader
                    :label="$t('Uptime')"
                    :dir="sortDirOf('uptime')"
                    @sort="toggleSort('uptime')"
                />
                <SortHeader
                    :label="$t('Ports')"
                    :dir="sortDirOf('ports')"
                    @sort="toggleSort('ports')"
                />
                <span role="columnheader"
                    ><span class="sr-only">{{ $t('Details') }}</span></span
                >
            </div>

            <div
                v-for="entry in building"
                :key="`building-${entry.jobId}`"
                class="border-b border-(--ds-divider) last:border-b-0"
                role="rowgroup"
            >
                <BuildingServiceRow
                    :entry="entry"
                    :can-manage="canManage"
                    @open="emit('open-log', entry.jobId)"
                />
            </div>

            <div
                v-for="entry in groupRows"
                :key="entry.id"
                class="border-b border-(--ds-divider) last:border-b-0"
                role="rowgroup"
            >
                <ServiceGroupRow
                    :name="entry.name"
                    :kind="entry.kind"
                    :services="entry.services"
                    :stats="stats"
                    :expanded="isOpen(entry)"
                    :can-manage="canManage"
                    :icon-url="entry.group?.iconUrl"
                    @toggle="toggle(entry)"
                    @edit="entry.group && startEdit(entry.group)"
                    @delete="entry.group && remove(entry.group)"
                    @keep="keepStack(entry)"
                />
                <div
                    v-if="isOpen(entry)"
                    :id="`group-${entry.kind}-${entry.name.replace(/\W+/g, '-')}`"
                    class="border-t border-(--ds-divider) bg-(--ds-subtle)/40"
                >
                    <ServiceRow
                        v-for="service in entry.services"
                        :key="service.key"
                        :service="service"
                        :stat="statFor(service)"
                        :machine-id="machineId"
                        :selectable="canManage"
                        :selected="selected.includes(service.key)"
                        nested
                        @toggle="toggleSelected(service)"
                        class="border-b border-(--ds-divider) last:border-b-0"
                    />
                    <p
                        v-if="entry.services.length === 0"
                        class="py-3 pr-4 pl-11 text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            ' ' +
                            $t(
                                'Nothing in this group is running on the machine right now.',
                            )
                        }}
                        <button
                            v-if="canManage && entry.group"
                            type="button"
                            class="cursor-pointer font-medium text-(--ds-blue) hover:underline hover:underline-offset-4"
                            @click="startEdit(entry.group)"
                        >
                            {{ ' ' + $t('Edit group') + ' ' }}
                        </button>
                    </p>
                </div>
            </div>

            <div
                v-for="service in loose"
                :key="service.key"
                class="border-b border-(--ds-divider) last:border-b-0"
                role="rowgroup"
            >
                <ServiceRow
                    :service="service"
                    :stat="statFor(service)"
                    :machine-id="machineId"
                    :selectable="canManage"
                    :selected="selected.includes(service.key)"
                    @toggle="toggleSelected(service)"
                />
            </div>

            <p
                v-if="empty"
                class="px-4 py-8 text-center text-[13px]/5 text-(--ds-text-muted)"
            >
                {{ ' ' + $t('No services match these filters.') + ' ' }}
            </p>
        </div>

        <GroupDialog
            v-model:open="dialogOpen"
            noun="service"
            :items="dialogItems"
            :editing="!!editing"
            :initial-name="initialName"
            :initial-selected="initialSelected"
            :processing="saving"
            :errors="errors"
            @save="save"
            @delete="editing && remove(editing)"
        >
            <template v-if="editingNow" #extra>
                <ImageUploadField
                    field="icon"
                    max-size="2 MB"
                    :label="$t('Icon')"
                    :image-url="editingNow.iconUrl ?? null"
                    :fallback="editingNow.name.charAt(0).toUpperCase()"
                    :upload-url="groupIconUrl(editingNow.id)"
                    :remove-url="groupIconUrl(editingNow.id)"
                />
            </template>
        </GroupDialog>
    </div>
</template>
