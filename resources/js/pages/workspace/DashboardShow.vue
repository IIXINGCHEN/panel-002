<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ChevronDown,
    Copy,
    Ellipsis,
    Maximize,
    Minimize,
    Pencil,
    Plus,
    RefreshCw,
    StickyNote,
    Trash2,
} from '@lucide/vue';
import { useElementSize, useFullscreen } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    provide,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import AskMurphy from '@/components/assistant/AskMurphy.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import ChartEditor from '@/components/explore/ChartEditor.vue';
import ConfirmDialog from '@/components/explore/ConfirmDialog.vue';
import DashboardFilters from '@/components/explore/DashboardFilters.vue';
import DashTile from '@/components/explore/DashTile.vue';
import type {
    Condition,
    Said,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import { given, hoverKey, save, watchable } from '@/components/explore/explore';
import NoteEditor from '@/components/explore/NoteEditor.vue';
import RangePicker from '@/components/explore/RangePicker.vue';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';
import type { Workspace } from '@/types';

type Dashboard = {
    id: number;
    name: string;
    description: string | null;
    looksBack: string;
    refresh: number;
    filters: Condition[];
    tiles: Tile[];
    version: number;
    updatedAt: string | null;
};

const props = defineProps<{
    workspace: Workspace;
    dashboard: Dashboard;
    /** What its first charts said last time, by their id. */
    lately: Record<string, Said>;
    sources: SourceInfo[];
    canManage: boolean;
    ai: boolean;
}>();

const GAP = 12;
const ROW = 68;

const path = workspacePath(`/monitors/dashboards/${props.dashboard.id}`);
const address = new URL(window.location.href).searchParams;

function readFilters(text: string | null): Condition[] | null {
    if (!text) return null;
    try {
        const list = JSON.parse(text) as unknown;

        return Array.isArray(list)
            ? list
                  .filter((one) => Array.isArray(one) && one.length === 3)
                  .map(
                      ([field, op, value]) =>
                          ({ field, op, value }) as Condition,
                  )
            : null;
    } catch {
        return null;
    }
}

/** As it was last saved: what Cancel goes back to. */
const saved = ref<Dashboard>(props.dashboard);
const name = ref(saved.value.name);
const description = ref(saved.value.description ?? '');
const tiles = ref<Tile[]>(saved.value.tiles);
const refresh = ref(saved.value.refresh);
const filters = ref<Condition[]>(
    readFilters(address.get('filters')) ?? saved.value.filters,
);
const from = Number(address.get('from'));
const to = Number(address.get('to'));
const when = ref<When>(
    from > 0 && to > from
        ? { from, to }
        : { range: address.get('range') || saved.value.looksBack },
);
const zoomedFrom = ref<When[]>([]);

const editing = ref(false);
const saving = ref(false);
const removing = ref(false);
const busy = ref(false);
const tick = ref(0);
const hovered = ref<number | null>(null);
provide(hoverKey, hovered);

const grid = useTemplateRef<HTMLElement>('grid');
const { width } = useElementSize(grid);
/** The whole document, with the dashboard laid over it: menus and dialogs open on the body, and full screen shows nothing outside the element it's given. */
const full = useFullscreen(undefined, { autoExit: true });

/** Twelve across where there's room, then two halves, then one under the other. */
const columns = computed(() =>
    width.value === 0 || width.value >= 900 ? 12 : width.value >= 560 ? 6 : 2,
);
const cell = computed(() => ({
    w: (width.value + GAP) / 12,
    h: ROW + GAP,
}));

function across(tile: Tile): number {
    if (columns.value === 12) return tile.w;
    if (columns.value === 6) return tile.w <= 4 ? 3 : 6;

    return tile.chart === 'number' ? 1 : 2;
}

const used = computed(() => {
    const keys = new Set(tiles.value.map((one) => one.query?.source));
    const list = props.sources.filter((one) => keys.has(one.key));

    return list.length ? list : props.sources;
});
/** As far back as the source that keeps the longest goes. */
const days = computed(() => Math.max(...used.value.map((one) => one.days)));

const state = computed(() =>
    JSON.stringify([
        name.value.trim(),
        description.value.trim(),
        'range' in when.value ? when.value.range : saved.value.looksBack,
        refresh.value,
        given(filters.value),
        tiles.value,
    ]),
);
const before = computed(() =>
    JSON.stringify([
        saved.value.name,
        saved.value.description ?? '',
        saved.value.looksBack,
        saved.value.refresh,
        saved.value.filters,
        saved.value.tiles,
    ]),
);
const changed = computed(() => editing.value && state.value !== before.value);

function reset(): void {
    name.value = saved.value.name;
    description.value = saved.value.description ?? '';
    tiles.value = saved.value.tiles;
    refresh.value = saved.value.refresh;
    filters.value = saved.value.filters;
    when.value = { range: saved.value.looksBack };
    zoomedFrom.value = [];
}

/** A newer one that came in while this one was being changed. */
let newer: Dashboard | null = null;

// Murphy, or someone else, saved it while it was open here.
watch(
    () => props.dashboard,
    (next) => {
        if (next.version === saved.value.version) return;
        if (changed.value) {
            toast.error(
                trans(
                    'This dashboard was just changed by someone else. Your changes can’t be saved over it: cancel to see it as it is now.',
                ),
            );
            newer = next;

            return;
        }
        // What they were looking at stays, unless it was only what it opened with.
        const own = {
            when:
                'range' in when.value &&
                when.value.range === saved.value.looksBack
                    ? null
                    : when.value,
            filters:
                JSON.stringify(given(filters.value)) ===
                JSON.stringify(saved.value.filters)
                    ? null
                    : filters.value,
        };
        saved.value = next;
        reset();
        if (own.when) when.value = own.when;
        if (own.filters) filters.value = own.filters;
    },
);

function edit(): void {
    if (editing.value) return;
    // What they were only looking at isn't what everyone should get.
    reset();
    editing.value = true;
}

function cancel(): void {
    saved.value = newer ?? saved.value;
    newer = null;
    reset();
    editing.value = false;
}

async function keep(): Promise<void> {
    if (name.value.trim() === '') return;
    saving.value = true;
    try {
        const { dashboard } = await save<{ dashboard: Dashboard }>(
            'PUT',
            path,
            {
                version: saved.value.version,
                name: name.value.trim(),
                description: description.value.trim() || null,
                looks_back:
                    'range' in when.value
                        ? when.value.range
                        : saved.value.looksBack,
                refresh: refresh.value,
                filters: given(filters.value),
                tiles: tiles.value,
            },
        );
        saved.value = dashboard;
        reset();
        editing.value = false;
        toast.success(trans('Saved.'));
    } catch (e) {
        toast.error(
            e instanceof Error && e.message
                ? e.message
                : trans('That didn’t save. Try again.'),
        );
    } finally {
        saving.value = false;
    }
}

// Charts and notes.

const chartOpen = ref(false);
const noteOpen = ref(false);
const changing = ref<Tile | null>(null);

const newId = (): string =>
    Math.random().toString(36).slice(2, 8) + Date.now().toString(36);

function add(kind: 'chart' | 'note'): void {
    edit();
    changing.value = null;
    if (kind === 'chart') chartOpen.value = true;
    else noteOpen.value = true;
}

function change(id: string): void {
    edit();
    changing.value = tiles.value.find((one) => one.id === id) ?? null;
    if (!changing.value) return;
    if (changing.value.kind === 'note') noteOpen.value = true;
    else chartOpen.value = true;
}

function done(next: Omit<Tile, 'id'>): void {
    const id = changing.value?.id;
    tiles.value = id
        ? tiles.value.map((one) => (one.id === id ? { ...next, id } : one))
        : [...tiles.value, { ...next, id: newId() }];
}

function copy(tile: Tile): void {
    const at = tiles.value.findIndex((one) => one.id === tile.id);
    tiles.value = [
        ...tiles.value.slice(0, at + 1),
        { ...tile, id: newId() },
        ...tiles.value.slice(at + 1),
    ];
}

function drop(tile: Tile): void {
    const was = tiles.value;
    tiles.value = tiles.value.filter((one) => one.id !== tile.id);
    toast.success(trans('Removed. It’s gone once you save.'), {
        action: { label: trans('Undo'), onClick: () => (tiles.value = was) },
    });
}

function moveTo(id: string, to: number): void {
    const at = tiles.value.findIndex((one) => one.id === id);
    if (at === -1 || to < 0 || to >= tiles.value.length || at === to) return;
    const list = [...tiles.value];
    const [one] = list.splice(at, 1);
    list.splice(to, 0, one);
    tiles.value = list;
}

function shift(tile: Tile, by: number): void {
    moveTo(tile.id, tiles.value.findIndex((one) => one.id === tile.id) + by);
}

function size(tile: Tile, next: { w: number; h: number }): void {
    tiles.value = tiles.value.map((one) =>
        one.id === tile.id ? { ...one, ...next } : one,
    );
}

/** The one being dragged, and where the pointer is. */
const held = ref<{ id: string; title: string; x: number; y: number } | null>(
    null,
);
let letGo: (() => void) | undefined;

function grab(tile: Tile, event: PointerEvent): void {
    if (event.button !== 0) return;
    event.preventDefault();
    (event.currentTarget as HTMLElement | null)?.focus();
    held.value = {
        id: tile.id,
        title: tile.title || trans('note'),
        x: event.clientX,
        y: event.clientY,
    };
    let passed: string | null = null;
    let last = 0;

    const move = (e: PointerEvent): void => {
        if (!held.value) return;
        held.value = { ...held.value, x: e.clientX, y: e.clientY };
        const under = document
            .elementsFromPoint(e.clientX, e.clientY)
            .map((one) => one.closest<HTMLElement>('[data-tile]'))
            .find((one) => one)?.dataset.tile;
        if (!under || under === tile.id) {
            passed = null;

            return;
        }
        // Two charts of different sizes would otherwise swap back and forth under a still pointer.
        if (under === passed || e.timeStamp - last < 120) return;
        passed = under;
        last = e.timeStamp;
        moveTo(
            tile.id,
            tiles.value.findIndex((one) => one.id === under),
        );
    };
    const stop = (): void => {
        held.value = null;
        letGo?.();
        letGo = undefined;
    };
    window.addEventListener('pointermove', move);
    window.addEventListener('pointerup', stop);
    window.addEventListener('pointercancel', stop);
    letGo = () => {
        window.removeEventListener('pointermove', move);
        window.removeEventListener('pointerup', stop);
        window.removeEventListener('pointercancel', stop);
    };
}

// Looking closer: a drag across one chart sets the time on all of them.

function zoom(start: number, end: number): void {
    zoomedFrom.value.push(when.value);
    when.value = { from: start, to: end };
}

function back(): void {
    when.value = zoomedFrom.value.pop() ?? { range: saved.value.looksBack };
}

function setWhen(next: When): void {
    zoomedFrom.value = [];
    when.value = next;
}

/** A click on a group in one chart filters the whole page by it. */
function pick(tile: Tile, names: (string | null)[]): void {
    const by = tile.query?.by ?? [];
    filters.value = [
        ...filters.value.filter((one) => !by.includes(one.field)),
        ...by.map((field, i) => ({
            field,
            op: '==' as const,
            value: names[i] ?? '',
        })),
    ];
}

// The address keeps what you're looking at, so it can be sent to someone.
watch([when, filters, editing], () => {
    if (editing.value) return;
    const params = new URLSearchParams();
    if ('from' in when.value) {
        params.set('from', String(when.value.from));
        params.set('to', String(when.value.to));
    } else if (when.value.range !== saved.value.looksBack) {
        params.set('range', when.value.range);
    }
    const list = given(filters.value);
    if (JSON.stringify(list) !== JSON.stringify(saved.value.filters)) {
        params.set(
            'filters',
            JSON.stringify(list.map((one) => [one.field, one.op, one.value])),
        );
    }
    router.replace({
        url: path + (params.size ? `?${params}` : ''),
        preserveState: true,
        preserveScroll: true,
    });
});

const every = computed(() => [
    { value: 0, label: trans('Off') },
    { value: 30, label: trans('Every 30 seconds') },
    { value: 60, label: trans('Every minute') },
    { value: 300, label: trans('Every 5 minutes') },
]);
let timer: ReturnType<typeof setInterval> | undefined;
watch(
    refresh,
    (seconds) => {
        clearInterval(timer);
        if (seconds > 0) {
            timer = setInterval(() => {
                // A time that's over doesn't change.
                if (!editing.value && 'range' in when.value) tick.value++;
            }, seconds * 1000);
        }
    },
    { immediate: true },
);

const alerting = ref(false);
const draft = ref<AlertDraft | null>(null);

function alertOn(tile: Tile): void {
    if (!tile.query) return;
    draft.value = {
        name: tile.title.slice(0, 80),
        // What the page is filtered by is part of what they're looking at.
        query: watchable({
            ...tile.query,
            where: [
                ...tile.query.where,
                ...given(filters.value).filter((one) =>
                    props.sources
                        .find((source) => source.key === tile.query?.source)
                        ?.fields.some((field) => field.key === one.field),
                ),
            ],
        }),
        looksBack: '15m',
        side: 'above',
        limit: null,
        every: 60,
    };
    alerting.value = true;
}

function copyAll(): void {
    router.post(`${path}/duplicate`);
}

function remove(): void {
    busy.value = true;
    router.delete(path, {
        onFinish: () => {
            busy.value = false;
            removing.value = false;
        },
    });
}

function guard(event: BeforeUnloadEvent): void {
    if (changed.value) event.preventDefault();
}

let stopWatching: (() => void) | undefined;

onMounted(() => {
    if (props.canManage && address.has('edit')) editing.value = true;
    window.addEventListener('beforeunload', guard);
    stopWatching = router.on('before', (event) => {
        const { visit } = event.detail;
        if (!changed.value || visit.prefetch || visit.method !== 'get') return;
        if (
            !window.confirm(
                trans('Leave without saving? Your changes will be lost.'),
            )
        ) {
            event.preventDefault();
        }
    });
});
onBeforeUnmount(() => {
    clearInterval(timer);
    letGo?.();
    stopWatching?.();
    window.removeEventListener('beforeunload', guard);
});

const fieldClass =
    'h-8 min-w-0 rounded-[8px] border-[0.5px] border-edge-field bg-surface-well px-2.5 text-[13px]/5 text-fg-primary outline-none placeholder:text-fg-muted focus-visible:border-edge-checkbox-hover';
</script>

<template>
    <Head :title="saved.name" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: workspacePath('/monitors') },
            {
                label: $t('Dashboards'),
                href: workspacePath('/monitors/dashboards'),
            },
            { label: saved.name },
        ]"
    >
        <template #actions>
            <template v-if="editing">
                <DashButton
                    :label="$t('Cancel')"
                    :disabled="saving"
                    @click="cancel"
                />
                <DashButton
                    variant="primary"
                    :label="$t('Save')"
                    :loading="saving"
                    :disabled="!changed || name.trim() === ''"
                    @click="keep"
                />
            </template>
            <template v-else>
                <AskMurphy
                    v-if="ai && tiles.length"
                    :label="$t('Explain')"
                    :prompt="
                        $t(
                            'Go through this dashboard for me: what does it say right now, what stands out, and why?',
                        )
                    "
                    class="max-sm:hidden!"
                />
                <DashButton
                    v-if="full.isSupported.value"
                    :icon="Maximize"
                    :title="$t('Full screen')"
                    :aria-label="$t('Full screen')"
                    class="max-sm:hidden!"
                    @click="full.enter()"
                />
                <DropdownMenu v-if="canManage">
                    <DropdownMenuTrigger as-child>
                        <DashButton
                            :icon="Ellipsis"
                            :aria-label="
                                $t('More for :name', { name: saved.name })
                            "
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-44">
                        <DropdownMenuItem @select="add('note')">
                            <StickyNote />{{ $t('Add a note') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem @select="copyAll">
                            <Copy />{{ $t('Copy dashboard') }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            @select="removing = true"
                        >
                            <Trash2 />{{ $t('Delete dashboard') }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
                <DashButton
                    v-if="canManage"
                    :icon="Pencil"
                    :label="$t('Edit')"
                    class="max-sm:hidden!"
                    @click="edit"
                />
                <DashButton
                    v-if="canManage"
                    variant="primary"
                    :icon="Plus"
                    :label="$t('Add chart')"
                    @click="add('chart')"
                />
            </template>
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <MonitorTabs active="dashboards" />

        <div
            class="flex flex-1 flex-col gap-3 px-5 pt-3.5 pb-8"
            :class="
                full.isFullscreen.value
                    ? 'fixed inset-0 z-40 overflow-y-auto bg-(--dash-bg-main)'
                    : ''
            "
        >
            <div
                v-if="editing"
                class="flex flex-wrap items-center gap-2 rounded-[12px] border-[0.5px] border-edge-tray bg-surface-tray p-2"
            >
                <input
                    v-model="name"
                    maxlength="80"
                    :aria-label="$t('Name')"
                    :placeholder="$t('Name')"
                    :class="fieldClass"
                    class="w-56 font-medium max-sm:w-full"
                />
                <input
                    v-model="description"
                    maxlength="200"
                    :aria-label="$t('What it’s for')"
                    :placeholder="$t('What it’s for')"
                    :class="fieldClass"
                    class="flex-1 max-sm:w-full max-sm:flex-none"
                />
                <DashButton
                    :icon="StickyNote"
                    :label="$t('Add note')"
                    @click="add('note')"
                />
                <DashButton
                    :icon="Plus"
                    :label="$t('Add chart')"
                    @click="add('chart')"
                />
            </div>
            <div
                v-else-if="full.isFullscreen.value || saved.description"
                class="flex min-w-0 flex-col"
            >
                <h1
                    v-if="full.isFullscreen.value"
                    class="truncate text-[17px]/6 font-medium tracking-[-0.015em] text-fg-primary"
                >
                    {{ saved.name }}
                </h1>
                <p
                    v-if="saved.description"
                    class="text-[13px]/5 text-pretty text-fg-tertiary"
                >
                    {{ saved.description }}
                </p>
            </div>

            <div class="flex flex-wrap items-center gap-2">
                <DashboardFilters v-model="filters" :sources="used" />
                <span class="flex-1" />
                <RangePicker
                    :model-value="when"
                    :days="days"
                    @update:model-value="setWhen"
                    @back="back"
                />
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="flex h-[31px] cursor-pointer items-center gap-1.5 rounded-[8px] border-[0.5px] border-edge-control bg-surface-control pr-2 pl-2.5 text-[12.5px]/4 font-medium text-fg-secondary hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            :aria-label="$t('Refresh')"
                        >
                            <RefreshCw
                                class="size-3.5 text-fg-muted"
                                :stroke-width="1.8"
                            />
                            <span class="max-sm:hidden">{{
                                every.find((one) => one.value === refresh)
                                    ?.label
                            }}</span>
                            <ChevronDown
                                class="size-3 text-fg-muted"
                                :stroke-width="2"
                            />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-44">
                        <DropdownMenuItem @select="tick++">
                            <RefreshCw />{{ $t('Refresh now') }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuRadioGroup
                            :model-value="String(refresh)"
                            @update:model-value="refresh = Number($event)"
                        >
                            <DropdownMenuRadioItem
                                v-for="one in every"
                                :key="one.value"
                                :value="String(one.value)"
                                >{{ one.label }}</DropdownMenuRadioItem
                            >
                        </DropdownMenuRadioGroup>
                    </DropdownMenuContent>
                </DropdownMenu>
                <DashButton
                    v-if="full.isFullscreen.value"
                    :icon="Minimize"
                    :title="$t('Leave full screen')"
                    :aria-label="$t('Leave full screen')"
                    @click="full.exit()"
                />
            </div>
            <p v-if="editing" class="text-[12px]/4 text-fg-muted">
                {{
                    $t(
                        'Drag a chart by its handle to move it, and by its corner to resize it. The time, filters and refresh you leave here are what everyone starts with.',
                    )
                }}
            </p>

            <EmptyNote
                v-if="tiles.length === 0"
                :title="
                    canManage
                        ? $t(
                              'No charts on this dashboard. Add one here, or build it in Explore and send it over.',
                          )
                        : $t('No charts on this dashboard.')
                "
            >
                <DashButton
                    v-if="canManage"
                    variant="primary"
                    :icon="Plus"
                    :label="$t('Add chart')"
                    @click="add('chart')"
                />
            </EmptyNote>
            <div ref="grid" @pointerleave="hovered = null">
                <TransitionGroup
                    tag="div"
                    class="grid"
                    :class="held ? 'cursor-grabbing select-none' : ''"
                    :style="{
                        gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`,
                        gridAutoRows: `${ROW}px`,
                        gridAutoFlow: 'row dense',
                        gap: `${GAP}px`,
                    }"
                    move-class="motion-safe:transition-transform motion-safe:duration-200 motion-safe:ease-out"
                >
                    <DashTile
                        v-for="(tile, i) in tiles"
                        :key="tile.id"
                        :first="i < 6"
                        :before="lately[tile.id]"
                        :data-tile="tile.id"
                        :style="{
                            gridColumn: `span ${across(tile)}`,
                            gridRow: `span ${tile.h}`,
                        }"
                        :tile="tile"
                        :when="when"
                        :filters="filters"
                        :sources="sources"
                        :tick="tick"
                        :editing="editing"
                        :manage="canManage"
                        :ai="ai"
                        :held="held?.id === tile.id"
                        :cell="cell"
                        @grab="grab(tile, $event)"
                        @move="shift(tile, $event)"
                        @size="size(tile, $event)"
                        @edit="change(tile.id)"
                        @copy="copy(tile)"
                        @remove="drop(tile)"
                        @alert="alertOn(tile)"
                        @zoom="zoom"
                        @pick="pick(tile, $event)"
                    />
                </TransitionGroup>
            </div>
        </div>
    </div>

    <div
        v-if="held"
        class="pointer-events-none fixed top-0 left-0 z-50 max-w-64 truncate rounded-[8px] border-[0.5px] border-edge-control bg-surface-control px-3 py-1.5 text-[13px]/5 font-medium text-fg-primary shadow-lg"
        :style="{
            transform: `translate(${held.x + 12}px, ${held.y + 10}px)`,
        }"
        aria-hidden="true"
    >
        {{ held.title }}
    </div>

    <ChartEditor
        v-model:open="chartOpen"
        :sources="sources"
        :tile="changing"
        :when="when"
        @done="done"
    />
    <NoteEditor v-model:open="noteOpen" :tile="changing" @done="done" />
    <AlertDialog
        v-if="draft"
        v-model:open="alerting"
        :sources="sources"
        :draft="draft"
    />
    <ConfirmDialog
        v-model:open="removing"
        :title="$t('Delete :name?', { name: saved.name })"
        :detail="
            $t('It’s deleted for everyone in this workspace. The data stays.')
        "
        :action="$t('Delete')"
        :busy="busy"
        @confirm="remove"
    />
</template>
