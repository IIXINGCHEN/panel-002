<script setup lang="ts">
import { Head, router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Bell, Ellipsis } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import ConfirmDialog from '@/components/explore/ConfirmDialog.vue';
import type {
    Condition,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import { show } from '@/components/explore/explore';
import TileGrid from '@/components/explore/TileGrid.vue';
import { useAnswer } from '@/components/explore/useAnswer';
import { useDark } from '@/components/explore/useDark';
import type {
    Chart,
    Counted,
    Filters,
    Groups,
    LogGroup,
    LogLine,
    Named,
    Overview,
} from '@/components/logs/lines';
import {
    appColors,
    asQuery,
    clockOf,
    COLORS,
    counted,
    EVERYTHING,
    whenOf,
} from '@/components/logs/lines';
import LogGroups from '@/components/logs/LogGroups.vue';
import LogList from '@/components/logs/LogList.vue';
import LogOverview from '@/components/logs/LogOverview.vue';
import type { LogSource } from '@/components/logs/LogSources.vue';
import LogSources from '@/components/logs/LogSources.vue';
import { useLogDeletion } from '@/components/logs/useLogDeletion';
import { useLogLines } from '@/components/logs/useLogLines';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { SelectMenu } from '@/components/ui/select';
import ConnectMachineButton from '@/components/workspace/ConnectMachineButton.vue';
import { useSelfHosted } from '@/composables/useSelfHosted';
import { showChosen } from '@/lib/showChosen';
import { onWorkspace } from '@/lib/workspaceRoute';
import agentsRoutes from '@/routes/workspace/agents';
import logsRoutes from '@/routes/workspace/logs';
import monitorsRoutes from '@/routes/workspace/monitors';
import type { Workspace } from '@/types';

type View = 'lines' | 'groups' | 'charts';

const props = defineProps<{
    workspace: Workspace;
    machines: { id: number; name: string }[];
    services: { machineId: number; name: string; label: string; app: string }[];
    filters: Filters;
    view: View;
    lines: LogLine[];
    hasOlder: boolean;
    /** Where a text or level search stopped, when it did before the oldest line: older lines go on from here. */
    searchedTo?: number | null;
    retentionDays: number;
    canDelete: boolean;
    canManage: boolean;
    ai: boolean;
    shipping: boolean;
    /** After the page: undefined until it's here, and null when it can't be had. */
    overview?: Overview | null;
    groups?: Groups | null;
    charts: Tile[];
    sources: SourceInfo[];
    dashboards: { id: number; name: string }[];
    quota: {
        limit: number;
        kept: number;
        dropped: number;
        fullAt: string | null;
        resetsAt: string;
    };
    logStore: {
        external: boolean;
        status: 'ok' | 'unreachable';
        error: string | null;
    };
}>();

const USUAL = '24h';
const CHART_EVERY = 30_000;
/** The furthest back a search inside the lines can be counted for the chart. */
const INSIDE = 25 * 3600;

const selfHosted = useSelfHosted();
const dark = useDark();
const agentsPage = usePage<{ agentsPreview?: boolean }>();

const search = ref(props.filters.q ?? '');
const live = ref(true);
const loading = ref(false);
const tick = ref(0);
/** What to go back to from a stretch of a chart. */
const zoomedFrom = ref<When[]>([]);
/** The lines picked for deleting, while they're being picked. */
const picked = ref<Set<number> | null>(null);

function kept(key: string): boolean {
    try {
        return window.localStorage.getItem(key) === 'on';
    } catch {
        return false;
    }
}
function keep(key: string, on: boolean): void {
    try {
        window.localStorage.setItem(key, on ? 'on' : 'off');
    } catch {
        // Private mode: it resets next time.
    }
}
const wrap = ref(kept('logs-wrap'));
const folded = ref(kept('logs-chart-folded'));
watch(wrap, (on) => keep('logs-wrap', on));
watch(folded, (on) => keep('logs-chart-folded', on));

const list = useTemplateRef<InstanceType<typeof LogList>>('list');
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');
const viewRow = useTemplateRef('viewRow');

const monitorsHref = computed(
    () => onWorkspace(monitorsRoutes.index(props.workspace.slug)).url,
);
const fixWithAgentHref = computed(
    () =>
        onWorkspace(
            agentsRoutes.index(props.workspace.slug, {
                query: {
                    from: `logs:${props.filters.machine}${props.filters.service ? ':' + props.filters.service : ''}`,
                },
            }),
        ).url,
);

const when = computed(() => whenOf(props.filters));
const past = computed(() => props.filters.from !== null);
const everything = computed(() => props.filters.range === null && !past.value);
/** The same time as the charts take it: they only know lengths of time. */
const chartWhen = computed<When>(() =>
    everything.value
        ? { range: `${Math.min(90, props.retentionDays)}d` }
        : when.value,
);
const following = computed(
    () =>
        live.value &&
        !past.value &&
        props.view === 'lines' &&
        picked.value === null,
);

const known = computed(() => {
    const apps = props.services.map((one) => one.app);
    // With too many for a colour each, the busiest get one, and until that's known none do.
    const colors = appColors(
        new Set(apps).size <= COLORS
            ? apps
            : props.overview === undefined
              ? []
              : [
                    ...(props.overview?.services ?? []).map((one) => one.app),
                    ...apps,
                ],
        dark.value,
    );

    return new Map<string, Named>(
        props.services.map((one) => [
            one.name,
            {
                label: one.label,
                app: one.app,
                color: colors.get(one.app) ?? 'var(--dash-fg-faint)',
            },
        ]),
    );
});
// Before a chart is drawn, so it's in the same colours whichever view comes first.
watch(known, () => {}, { immediate: true });
const machineNames = computed(
    () => new Map(props.machines.map((one) => [one.id, one.name])),
);
const serviceLabel = (name: string): string =>
    known.value.get(name)?.label ?? name;

const title = computed(() => {
    const service =
        props.filters.service === null
            ? null
            : serviceLabel(props.filters.service);
    const machine =
        props.filters.machine === null
            ? null
            : (machineNames.value.get(props.filters.machine) ?? null);
    if (service && machine) {
        return trans(':service on :machine', { service, machine });
    }

    return service ?? machine ?? trans('Every service');
});

const conditions = computed<Condition[]>(() => [
    ...(props.filters.service === null
        ? []
        : [
              {
                  field: 'app',
                  op: '==' as const,
                  value:
                      known.value.get(props.filters.service)?.app ??
                      props.filters.service,
              },
          ]),
    ...(props.filters.machine === null
        ? []
        : [
              {
                  field: 'machine',
                  op: '==' as const,
                  value: machineNames.value.get(props.filters.machine) ?? '',
              },
          ]),
]);
const levels = computed<Condition[]>(() =>
    props.filters.level === null
        ? []
        : [
              {
                  field: 'level',
                  op: '==',
                  value:
                      props.filters.level === 'error'
                          ? 'error'
                          : ['error', 'warn'],
              },
          ],
);

const log = useLogLines(
    () => ({
        lines: props.lines,
        hasOlder: props.hasOlder,
        searchedTo: props.searchedTo,
    }),
    () => asQuery(props.filters),
    following,
    computed(() =>
        list.value
            ? {
                  scroller: list.value.scroller,
                  stuck: list.value.stuck,
                  toBottom: list.value.toBottom,
              }
            : null,
    ),
);

/** What the counts and the groups that are here were asked for. */
const overviewKey = (filters: Filters): string =>
    JSON.stringify([filters.machine, filters.service, whenOf(filters)]);
const groupsKey = (filters: Filters): string => JSON.stringify(filters);
const overviewFor = ref(overviewKey(props.filters));
const groupsFor = ref(
    props.view === 'groups' ? groupsKey(props.filters) : null,
);
const groups = computed(() =>
    groupsFor.value === groupsKey(props.filters) ? props.groups : undefined,
);

/** Whether a search can be counted over time: it reads every line, so not over days. */
const countable = computed(() => {
    const { from, to, range } = props.filters;

    return from !== null && to !== null
        ? to - from <= INSIDE
        : ['15m', '1h', '6h', '24h'].includes(range ?? '');
});
const found = useAnswer(() =>
    props.filters.q === null || !countable.value
        ? null
        : {
              query: {
                  source: 'logs',
                  show: ['count()'],
                  where: [
                      ...conditions.value,
                      {
                          field: 'message',
                          op: 'contains',
                          value: props.filters.q,
                      },
                  ],
                  by: ['level'],
                  order: 'desc',
                  limit: 8,
              },
              ...chartWhen.value,
              compare: true,
          },
);
const searched = computed<Chart | null>(() => {
    const answer = found.said.value?.answer;
    if (!answer || props.filters.q === null || !countable.value) return null;
    const of = (level: string): number[] => {
        const group = answer.groups.find((one) => one.names[0] === level);

        return answer.at.map((_, i) => group?.points[0]?.[i] ?? 0);
    };

    return {
        at: answer.at,
        step: answer.step,
        to: answer.to,
        levels: {
            error: of('error'),
            warn: of('warn'),
            info: of('info'),
            debug: of('debug'),
        },
    };
});
const chart = computed<Chart | null>(
    () => searched.value ?? props.overview ?? null,
);
const before = computed<Counted | null>(() => {
    if (searched.value) {
        const lines = found.said.value?.answer.before?.[0];

        return lines == null ? null : { lines, warn: 0, error: 0 };
    }

    return props.filters.q === null ? (props.overview?.before ?? null) : null;
});
const waiting = computed(
    () =>
        overviewFor.value !== overviewKey(props.filters) || found.loading.value,
);
const chartNote = computed(() =>
    props.filters.q !== null && !searched.value && !found.loading.value
        ? trans(
              'These are all the lines, not only the ones with “:text”. Over 24 hours or less, the chart follows the search.',
              { text: props.filters.q },
          )
        : null,
);
const busiest = computed(() => {
    const overview = props.overview;
    if (!overview || searched.value) return null;
    const share = (all: Counted[]): number =>
        all[0].lines /
        Math.max(
            1,
            all.reduce((sum, one) => sum + one.lines, 0),
        );
    if (props.filters.service === null && overview.services.length > 1) {
        return {
            label: trans('Busiest service'),
            name: overview.services[0].label,
            share: share(overview.services),
        };
    }
    if (props.filters.machine === null && overview.machines.length > 1) {
        return {
            label: trans('Busiest machine'),
            name: machineNames.value.get(overview.machines[0].id) ?? '',
            share: share(overview.machines),
        };
    }

    return null;
});

const serviceRows = computed<LogSource[]>(() =>
    (props.overview?.services ?? []).map((one) => ({
        ...one,
        key: one.name,
        title: one.name,
        color: known.value.get(one.name)?.color,
    })),
);
const machineRows = computed<LogSource[]>(() =>
    (props.overview?.machines ?? []).map((one) => ({
        ...one,
        key: one.id,
        label: machineNames.value.get(one.id) ?? '',
    })),
);
const EVERY = '';
const serviceOptions = computed(() => {
    const options = serviceRows.value.map((one) => ({
        value: String(one.key),
        label: one.label,
    }));
    const now = props.filters.service;
    if (now !== null && !options.some((one) => one.value === now)) {
        options.push({ value: now, label: serviceLabel(now) });
    }

    return [{ value: EVERY, label: trans('Every service') }, ...options];
});
const machineOptions = computed(() => [
    { value: EVERY, label: trans('Every machine') },
    ...props.machines.map((one) => ({
        value: String(one.id),
        label: one.name,
    })),
]);

const views = computed<{ value: View; label: string }[]>(() => [
    { value: 'lines', label: trans('Lines') },
    { value: 'groups', label: trans('Grouped') },
    { value: 'charts', label: trans('Charts') },
]);
const levelPills = computed(() => {
    const all = chart.value ? counted(chart.value) : null;
    const count = (n: number | undefined): string | undefined =>
        n ? show(n, 'count') : undefined;

    return [
        { value: '', label: trans('All') },
        {
            value: 'warn',
            label: trans('Warnings and errors'),
            count: count(all ? all.warn + all.error : undefined),
        },
        { value: 'error', label: trans('Errors'), count: count(all?.error) },
    ];
});

const filtered = computed(
    () =>
        props.filters.machine !== null ||
        props.filters.service !== null ||
        props.filters.level !== null ||
        props.filters.q !== null,
);

let later: { cancel: () => void } | undefined;

/** The lines first, then what's counted, so a busy workspace isn't waiting for sums. */
function look(next: Partial<Filters & { view: View }>): void {
    const { view = props.view, ...changes } = next;
    const filters: Filters = { ...props.filters, ...changes };
    later?.cancel();
    picked.value = null;
    router.get(
        onWorkspace(logsRoutes.index(props.workspace.slug)).url,
        { ...asQuery(filters), ...(view === 'lines' ? {} : { view }) },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            only: [
                'filters',
                'view',
                'lines',
                'hasOlder',
                'searchedTo',
                'charts',
            ],
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
            onSuccess: () => count(),
        },
    );
}

function count(again = false): void {
    const only = [
        ...(again || overviewFor.value !== overviewKey(props.filters)
            ? ['overview']
            : []),
        ...(props.view === 'groups' &&
        groupsFor.value !== groupsKey(props.filters)
            ? ['groups']
            : []),
    ];
    if (only.length === 0) return;
    const [overview, group] = [
        overviewKey(props.filters),
        groupsKey(props.filters),
    ];
    router.reload({
        only,
        onCancelToken: (token) => (later = token),
        onSuccess: () => {
            if (only.includes('overview')) overviewFor.value = overview;
            if (only.includes('groups')) groupsFor.value = group;
        },
    });
}

function setWhen(next: When): void {
    look(
        'from' in next
            ? { range: null, from: next.from, to: next.to }
            : {
                  range: next.range === EVERYTHING ? null : next.range,
                  from: null,
                  to: null,
              },
    );
}

function pickWhen(next: When): void {
    zoomedFrom.value = [];
    setWhen(next);
}

function zoom(from: number, to: number): void {
    zoomedFrom.value.push(when.value);
    setWhen({ from, to });
}

function back(): void {
    setWhen(zoomedFrom.value.pop() ?? { range: USUAL });
}

function clear(): void {
    search.value = '';
    look({ machine: null, service: null, level: null, q: null });
}

/** The lines behind a group: its service, its level and the longest thing they all say. */
function open(group: LogGroup): void {
    search.value = group.find ?? '';
    look({
        view: 'lines',
        service: group.service,
        level:
            group.level === 'error' || group.level === 'warn'
                ? group.level
                : props.filters.level,
        q: group.find,
    });
}

/** A click on something in a chart shows just that. */
function pick(tile: Tile, names: (string | null)[]): void {
    const of = (field: string): string | null =>
        names[tile.query?.by.indexOf(field) ?? -1] ?? null;
    const app = of('app');
    const service =
        app === null
            ? undefined
            : props.services.find((one) => one.app === app)?.name;
    const machine = props.machines.find(
        (one) => one.name === of('machine'),
    )?.id;
    const level = of('level');
    look({
        ...(service === undefined ? {} : { service }),
        ...(machine === undefined ? {} : { machine }),
        ...(level === 'error' || level === 'warn' ? { level } : {}),
    });
}

let typing: ReturnType<typeof setTimeout> | undefined;
watch(search, (value) => {
    clearTimeout(typing);
    const q = value.trim() === '' ? null : value.trim();
    if (q === props.filters.q) return;
    typing = setTimeout(() => look({ q }), 300);
});

const deletion = useLogDeletion(
    () => asQuery(props.filters),
    (ids) => {
        if (ids.length) log.drop(new Set(ids));
        picked.value = null;
        router.reload({
            only: ['lines', 'hasOlder', 'searchedTo', 'overview'],
        });
    },
);
const deletable = computed(
    () => !everything.value || props.filters.service !== null,
);

function startPicking(): void {
    if (log.around.value) void log.back();
    picked.value = new Set();
}

const draft = ref<AlertDraft | null>(null);
const alerting = ref(false);

function addAlert(): void {
    draft.value = {
        name: trans(
            props.filters.q !== null
                ? ':name: “:text”'
                : props.filters.level === 'warn'
                  ? ':name: warnings and errors'
                  : ':name: errors',
            { name: title.value, text: props.filters.q ?? '' },
        ).slice(0, 80),
        query: {
            source: 'logs',
            show: ['count()'],
            where: [
                ...conditions.value,
                ...(levels.value.length || props.filters.q !== null
                    ? levels.value
                    : [
                          {
                              field: 'level',
                              op: '==' as const,
                              value: 'error',
                          },
                      ]),
                ...(props.filters.q === null
                    ? []
                    : [
                          {
                              field: 'message',
                              op: 'contains' as const,
                              value: props.filters.q,
                          },
                      ]),
            ],
            by: [],
            order: 'desc',
            limit: 10,
        },
        looksBack: '15m',
        side: 'above',
        limit: null,
        every: 300,
    };
    alerting.value = true;
}

const quotaWords = computed(() => {
    const time = (iso: string): string =>
        new Date(iso).toLocaleTimeString([], {
            hour: '2-digit',
            minute: '2-digit',
        });

    return {
        limit: props.quota.limit.toLocaleString(),
        dropped: props.quota.dropped.toLocaleString(),
        time: props.quota.fullAt ? time(props.quota.fullAt) : '',
        reset: time(props.quota.resetsAt),
    };
});
const notices = computed(() => [
    ...(props.logStore.external && props.logStore.status === 'unreachable'
        ? [
              {
                  title: trans('Can’t reach your log database.'),
                  detail: [
                      props.logStore.error,
                      trans(
                          'New lines are held for a while and stored once it answers.',
                      ),
                  ]
                      .filter(Boolean)
                      .join(' '),
              },
          ]
        : []),
    ...(!props.logStore.external && props.quota.dropped > 0
        ? [
              {
                  title: trans(
                      "Today's log limit is reached, so new lines aren't kept.",
                  ),
                  detail: trans(
                      selfHosted.value
                          ? 'This install keeps :limit lines a day. :dropped more came in since :time and were left out. It starts again at :reset. To make room, stop keeping logs from a chatty service on its page.'
                          : 'Your plan keeps :limit lines a day. :dropped more came in since :time and were left out. It starts again at :reset. To make room, stop keeping logs from a chatty service on its page.',
                      quotaWords.value,
                  ),
              },
          ]
        : []),
]);

function onKey(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    const typed =
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName ?? '') ||
        target?.isContentEditable;
    if (event.key === '/' && !typed) {
        event.preventDefault();
        searchWell.value?.focus();
    }
    if (event.key !== 'Escape' || deletion.open.value || alerting.value) return;
    if (log.around.value) void log.back();
    else picked.value = null;
}

let timer: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    showChosen(viewRow.value);
    timer = setInterval(() => {
        // A stretch in the past doesn't change, and neither does what's being read.
        if (
            document.visibilityState !== 'visible' ||
            past.value ||
            loading.value ||
            !live.value ||
            log.around.value ||
            picked.value
        ) {
            return;
        }
        tick.value++;
        found.refresh();
        count(true);
    }, CHART_EVERY);
    window.addEventListener('keydown', onKey);
});

onBeforeUnmount(() => {
    clearInterval(timer);
    clearTimeout(typing);
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <Head :title="$t('Logs')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: monitorsHref },
            { label: $t('Logs') },
        ]"
    />

    <div
        class="flex min-h-full flex-col"
        :class="{
            'lg:h-full lg:min-h-[760px]': shipping && view === 'lines',
        }"
    >
        <MonitorTabs active="logs" />

        <div
            v-for="notice in notices"
            :key="notice.title"
            class="mx-5 mt-3.5 rounded-[10px] border-[0.5px] border-status-pending/30 bg-status-pending/8 px-3.5 py-3 text-[13px]/5"
            role="status"
        >
            <p class="font-medium text-fg-primary">{{ notice.title }}</p>
            <p class="mt-0.5 text-pretty break-words text-fg-secondary">
                {{ notice.detail }}
            </p>
        </div>

        <div
            v-if="machines.length === 0 || !shipping"
            class="flex flex-1 flex-col items-center justify-center px-6 py-20 text-center"
        >
            <EmptyArt chip="file-fill" />
            <h2
                class="mt-4 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{
                    machines.length === 0
                        ? $t('No logs yet')
                        : $t('Waiting for lines')
                }}
            </h2>
            <p class="mt-1 max-w-md text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    machines.length === 0
                        ? $t(
                              'Connect a machine and every service on it sends its logs here, with secrets taken out before they leave the machine.',
                          )
                        : $t(
                              'Containers and systemd services send what they write as they write it. Lines show up here within a few seconds of the daemon updating; nothing to install or configure.',
                          )
                }}
            </p>
            <div class="mt-5 flex flex-wrap justify-center gap-2">
                <ConnectMachineButton v-if="machines.length === 0" />
                <GuideButton
                    v-else
                    to="/guides/logs#no-lines-yet"
                    :label="$t('Nothing showing up?')"
                    size="md"
                />
            </div>
        </div>

        <template v-else>
            <div class="px-5 pt-3.5 pb-1">
                <LogOverview
                    v-model:folded="folded"
                    :title="title"
                    :picked="
                        filters.service !== null || filters.machine !== null
                    "
                    :chart="chart"
                    :before="before"
                    :busiest="busiest"
                    :level="filters.level"
                    :when="when"
                    :days="retentionDays"
                    :waiting="waiting"
                    :note="chartNote"
                    @when="pickWhen"
                    @back="back"
                    @zoom="zoom"
                    @everything="look({ service: null, machine: null })"
                />
            </div>

            <div class="flex flex-wrap items-center gap-2 px-5 pt-3 pb-3">
                <FilterPills
                    :model-value="view"
                    :options="views"
                    :label="$t('What to look at')"
                    @update:model-value="look({ view: $event })"
                />
                <SearchWell
                    v-if="view !== 'charts'"
                    ref="searchWell"
                    v-model="search"
                    :placeholder="$t('Search lines')"
                    :width="260"
                    shortcut="/"
                    class="max-sm:w-full!"
                />
                <div
                    ref="viewRow"
                    class="-mx-5 max-w-[calc(100%+2.5rem)] [scrollbar-width:none] overflow-x-auto px-5 sm:mx-0 sm:max-w-full sm:px-0"
                >
                    <FilterPills
                        :model-value="filters.level ?? ''"
                        :options="levelPills"
                        :label="$t('Level')"
                        class="w-max"
                        @update:model-value="
                            look({
                                level: ($event || null) as Filters['level'],
                            })
                        "
                    />
                </div>
                <SelectMenu
                    :model-value="filters.service ?? EVERY"
                    :options="serviceOptions"
                    :aria-label="$t('Service')"
                    class="ds-raised-button h-[31px] max-w-44 text-[13px]"
                    :class="{ 'lg:hidden!': view === 'lines' }"
                    @update:model-value="
                        look({ service: String($event) || null })
                    "
                />
                <SelectMenu
                    v-if="machines.length > 1"
                    :model-value="
                        filters.machine === null
                            ? EVERY
                            : String(filters.machine)
                    "
                    :options="machineOptions"
                    :aria-label="$t('Machine')"
                    class="ds-raised-button h-[31px] max-w-44 text-[13px]"
                    :class="{ 'lg:hidden!': view === 'lines' }"
                    @update:model-value="
                        look({ machine: Number($event) || null })
                    "
                />
                <span class="min-w-0 flex-1 max-sm:hidden" />
                <DashButton
                    v-if="
                        agentsPage.props.agentsPreview &&
                        filters.machine !== null
                    "
                    :label="$t('Fix with an agent')"
                    :href="fixWithAgentHref"
                />
                <DashButton
                    v-if="canManage && view === 'lines'"
                    :icon="Bell"
                    :label="$t('Add an alert')"
                    @click="addAlert"
                />
                <button
                    v-if="view === 'lines' && !past"
                    type="button"
                    class="dash-button dash-button--secondary"
                    :aria-pressed="live"
                    :title="
                        live
                            ? $t('Pause following new lines')
                            : $t('Follow new lines')
                    "
                    @click="live = !live"
                >
                    <span class="relative flex size-2" aria-hidden="true">
                        <span
                            v-if="live"
                            class="absolute inline-flex size-full animate-ping rounded-full bg-status-live opacity-60 motion-reduce:hidden"
                        />
                        <span
                            class="relative inline-flex size-2 rounded-full"
                            :class="live ? 'bg-status-live' : 'bg-fg-faint'"
                        />
                    </span>
                    {{ live ? $t('Live') : $t('Paused') }}
                </button>
                <DropdownMenu v-if="view === 'lines'">
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="dash-button dash-button--secondary dash-button--icon"
                            :aria-label="$t('More')"
                        >
                            <Ellipsis class="size-4" :stroke-width="1.8" />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="min-w-56">
                        <DropdownMenuItem @select="wrap = !wrap">
                            {{
                                wrap
                                    ? $t('Keep each line on one line')
                                    : $t('Wrap long lines')
                            }}
                        </DropdownMenuItem>
                        <template v-if="canDelete">
                            <DropdownMenuSeparator />
                            <DropdownMenuItem @select="startPicking">
                                {{ $t('Pick lines to delete') }}
                            </DropdownMenuItem>
                            <DropdownMenuItem
                                variant="destructive"
                                :disabled="!deletable"
                                @select="deletion.ask([])"
                            >
                                <span class="flex flex-col">
                                    <span>{{
                                        $t('Delete what these filters match')
                                    }}</span>
                                    <span
                                        v-if="!deletable"
                                        class="text-[12px]/4 text-fg-muted"
                                        >{{
                                            $t(
                                                'Pick a time range or a service first',
                                            )
                                        }}</span
                                    >
                                </span>
                            </DropdownMenuItem>
                        </template>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>

            <p
                v-if="deletion.note.value"
                class="mx-5 mb-3 rounded-[10px] bg-surface-well px-3.5 py-2.5 text-[13px]/5 text-fg-secondary"
                role="status"
            >
                {{ deletion.note.value }}
            </p>

            <div
                v-if="view === 'lines'"
                class="mx-5 mb-5 flex min-h-0 flex-1 overflow-hidden rounded-[12px] border-[0.5px] border-edge-tray bg-surface-tray-panel shadow-card"
            >
                <aside
                    v-if="overview && serviceRows.length"
                    class="flex w-[232px] shrink-0 flex-col gap-1 overflow-y-auto border-r-[0.5px] border-edge-row pb-3 max-lg:hidden"
                    :aria-label="$t('Services and machines')"
                >
                    <LogSources
                        :title="$t('Services')"
                        :sources="serviceRows"
                        :picked="filters.service"
                        :counts="filters.q === null"
                        @pick="look({ service: $event as string | null })"
                    />
                    <LogSources
                        v-if="machines.length > 1"
                        :title="$t('Machines')"
                        :sources="machineRows"
                        :picked="filters.machine"
                        :counts="filters.q === null"
                        @pick="look({ machine: $event as number | null })"
                    />
                </aside>
                <div
                    v-else-if="overview === undefined"
                    class="flex w-[232px] shrink-0 flex-col gap-3 border-r-[0.5px] border-edge-row px-4 pt-4 max-lg:hidden"
                    aria-hidden="true"
                >
                    <span
                        v-for="i in 7"
                        :key="i"
                        class="explore-ghost h-5 animate-pulse rounded-[5px] opacity-60 motion-reduce:animate-none"
                    />
                </div>
                <div
                    class="flex min-w-0 flex-1 flex-col transition-opacity duration-150"
                    :class="{ 'opacity-55': loading }"
                    :aria-busy="loading"
                >
                    <div
                        v-if="log.around.value"
                        class="flex flex-wrap items-center gap-2 border-b-[0.5px] border-edge-row py-2 pr-2 pl-3.5 text-[13px]/5 text-fg-secondary"
                    >
                        <span class="min-w-0 flex-1">{{
                            $t('Lines around :time from :service', {
                                time: clockOf(log.around.value.line.at),
                                service: serviceLabel(
                                    log.around.value.line.service,
                                ),
                            })
                        }}</span>
                        <DashButton
                            size="sm"
                            :icon="ArrowLeft"
                            :label="$t('Back to all lines')"
                            @click="log.back()"
                        />
                    </div>
                    <div
                        v-if="picked"
                        class="flex flex-wrap items-center gap-2 border-b-[0.5px] border-edge-row py-2 pr-2 pl-3.5 text-[13px]/5 text-fg-secondary"
                    >
                        <span class="min-w-0 flex-1">{{
                            picked.size === 0
                                ? $t('Click lines to pick them for deleting.')
                                : picked.size === 1
                                  ? $t('1 line picked')
                                  : $t(':count lines picked', {
                                        count: String(picked.size),
                                    })
                        }}</span>
                        <DashButton
                            size="sm"
                            :label="$t('Cancel')"
                            @click="picked = null"
                        />
                        <DashButton
                            size="sm"
                            variant="danger"
                            :label="$t('Delete')"
                            :disabled="picked.size === 0"
                            @click="deletion.ask([...picked])"
                        />
                    </div>
                    <LogList
                        ref="list"
                        v-model:picked="picked"
                        :lines="log.shown.value"
                        :services="known"
                        :machines="machineNames"
                        :one="filters.service !== null"
                        :search="log.around.value ? null : filters.q"
                        :wrap="wrap"
                        :older="log.older.value && !log.around.value"
                        :loading-older="log.loadingOlder.value"
                        :jumped="log.jumped.value && !log.around.value"
                        :unseen="log.unseen.value"
                        :anchor="log.around.value?.line.id ?? null"
                        :live="following"
                        :ai="ai"
                        @older="log.loadOlder()"
                        @bottom="log.unseen.value = 0"
                        @around="log.lookAround($event)"
                        @only="look({ service: $event.service })"
                    >
                        <template #empty>
                            <EmptyNote
                                v-if="log.searchedTo.value !== null"
                                :title="
                                    $t(
                                        'No matches so far. The search looks through the newest lines first.',
                                    )
                                "
                                class="font-ui"
                            >
                                <DashButton
                                    :label="
                                        log.loadingOlder.value
                                            ? $t('Loading…')
                                            : $t('Search older lines')
                                    "
                                    :disabled="log.loadingOlder.value"
                                    @click="log.loadOlder()"
                                />
                            </EmptyNote>
                            <EmptyNote
                                v-else
                                class="font-ui"
                                :title="
                                    filtered
                                        ? $t('No lines match these filters.')
                                        : $t(
                                              'No lines in this range. New ones appear here as your services write them.',
                                          )
                                "
                                :clearable="filtered"
                                @clear="clear"
                            >
                                <DashButton
                                    v-if="!everything"
                                    :label="$t('Look through everything kept')"
                                    @click="pickWhen({ range: EVERYTHING })"
                                />
                            </EmptyNote>
                        </template>
                    </LogList>
                </div>
            </div>

            <LogGroups
                v-else-if="view === 'groups'"
                :groups="groups"
                :services="known"
                :one="filters.service !== null"
                :clearable="filtered"
                @open="open"
                @clear="clear"
            />

            <div v-else class="px-5 pb-6">
                <TileGrid
                    :tiles="charts"
                    :when="chartWhen"
                    :filters="[...conditions, ...levels]"
                    :sources="sources"
                    :dashboards="dashboards"
                    :tick="tick"
                    :manage="canManage"
                    :ai="ai"
                    @zoom="zoom"
                    @pick="pick"
                />
            </div>
        </template>
    </div>

    <ConfirmDialog
        v-model:open="deletion.open.value"
        :title="
            !deletion.deleting.value?.count
                ? $t('Nothing to delete')
                : deletion.deleting.value.count === 1
                  ? $t('Delete 1 line?')
                  : $t('Delete :count lines?', {
                        count: deletion.deleting.value.count.toLocaleString(),
                    })
        "
        :detail="
            deletion.deleting.value?.count
                ? $t(
                      'What’s deleted is gone for good, from search, the live view and the chart. Lines that come in after now are kept.',
                  )
                : $t('No lines match these filters any more.')
        "
        :action="$t('Delete')"
        :busy="deletion.busy.value || !deletion.deleting.value?.count"
        :error="deletion.error.value"
        @confirm="deletion.confirm()"
    />
    <AlertDialog
        v-if="draft"
        v-model:open="alerting"
        :sources="sources"
        :draft="draft"
    />
</template>
