<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import { ahead, notAhead } from '@/components/explore/ahead';
import type {
    Condition,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import {
    exploreHref,
    show as said,
    written,
} from '@/components/explore/explore';
import RangePicker from '@/components/explore/RangePicker.vue';
import TileGrid from '@/components/explore/TileGrid.vue';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import { dayAndTime, relative } from '@/components/monitors/monitors';
import AppMap from '@/components/telemetry/AppMap.vue';
import RequestsChart from '@/components/telemetry/RequestsChart.vue';
import type {
    AppMap as Map_,
    AppNode,
    TraceFigures,
    TraceRow,
} from '@/components/telemetry/telemetry';
import { errorShare, took } from '@/components/telemetry/telemetry';
import { SelectMenu } from '@/components/ui/select';
import { showChosen } from '@/lib/showChosen';
import { onWorkspace } from '@/lib/workspaceRoute';
import monitorsRoutes from '@/routes/workspace/monitors';
import telemetryRoutes from '@/routes/workspace/telemetry';
import tracesRoutes from '@/routes/workspace/traces';
import type { Workspace } from '@/types';

type View = 'overview' | 'traces' | 'errors' | 'database' | 'calls' | 'map';
type Show = 'all' | 'errors' | 'slow';

const props = defineProps<{
    workspace: Workspace;
    when: When;
    view: View;
    show: Show;
    app: string | null;
    search: string;
    /** How many machines have a collector. */
    collectors: number;
    /** Why nothing may ever come: only OpenTelemetry apps are traced, or there are no apps to trace. */
    waiting: 'opentelemetry' | 'apps' | null;
    totals: TraceFigures;
    chart: {
        at: number;
        requests: number;
        errors: number;
        p95: number | null;
    }[];
    services: (TraceFigures & { service: string; machines: string[] })[];
    routes: (TraceFigures & { name: string })[];
    traces: TraceRow[];
    /** What calls what, on its own view. */
    map: Map_ | null;
    charts: Tile[];
    sources: SourceInfo[];
    dashboards: { id: number; name: string }[];
    canManage: boolean;
    ai: boolean;
    keeps: { days: number; counts: number; percent: number; slowMs: number };
}>();

const USUAL = '24h';

const search = ref(props.search);
const loading = ref(false);
const now = ref(Date.now());
const tick = ref(0);
/** What to go back to from a stretch of a chart. */
const zoomedFrom = ref<When[]>([]);
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const monitorsHref = computed(
    () => onWorkspace(monitorsRoutes.index(props.workspace.slug)).url,
);
const telemetryHref = computed(
    () => onWorkspace(telemetryRoutes.index(props.workspace.slug)).url,
);
const nothing = computed(
    () =>
        props.services.length === 0 &&
        props.traces.length === 0 &&
        props.app === null &&
        props.search === '' &&
        props.show === 'all' &&
        'range' in props.when &&
        props.when.range === USUAL,
);
const waitingTitle = computed(() => {
    if (!props.collectors) return trans('No traces yet');

    return props.waiting === 'apps'
        ? trans('No apps to trace yet')
        : trans('Waiting for the first request');
});
const waitingText = computed(() => {
    if (!props.collectors) {
        return trans(
            'A trace follows one request through your apps: each query it ran, each app it called, how long each took and what failed. Turn traces on for a machine to start.',
        );
    }
    if (props.waiting === 'apps') {
        return trans(
            'Traces cover apps in Docker, and PHP, Node, Python, Ruby, Java and .NET apps running on the machine itself. ServerOS found none of those on the machines you turned traces on for.',
        );
    }
    if (props.waiting === 'opentelemetry') {
        return trans(
            'Traces are on, but only for apps that use OpenTelemetry. Deploy one again to start. For the rest, turn on “Trace apps without OpenTelemetry too” under Telemetry.',
        );
    }

    return trans(
        'Traces are on. Open one of your apps, or deploy it again if it uses OpenTelemetry, and its requests show up here within a minute.',
    );
});
const figures = computed(() => [
    {
        label: trans('Requests'),
        value: props.totals.requests.toLocaleString(),
    },
    {
        label: trans('Failed'),
        value: errorShare(props.totals),
        detail: props.totals.errors
            ? props.totals.errors.toLocaleString()
            : undefined,
        tone: props.totals.errors ? 'text-status-down' : undefined,
    },
    { label: trans('Half within'), value: took(props.totals.p50) },
    { label: trans('95% within'), value: took(props.totals.p95) },
]);
const viewRow = useTemplateRef('viewRow');
onMounted(() => showChosen(viewRow.value));

const views = computed<{ value: View; label: string }[]>(() => [
    { value: 'overview', label: trans('Overview') },
    { value: 'traces', label: trans('Traces') },
    { value: 'errors', label: trans('Errors') },
    { value: 'database', label: trans('Database') },
    { value: 'calls', label: trans('Calls out') },
    { value: 'map', label: trans('Map') },
]);
const EVERY = '';
const apps = computed(() => {
    const names = props.services.map((one) => one.service);
    if (props.app !== null && !names.includes(props.app)) {
        names.push(props.app);
    }

    return [
        { value: EVERY, label: trans('Every app') },
        ...names.map((name) => ({ value: name, label: name })),
    ];
});
const filters = computed<Condition[]>(() =>
    props.app === null ? [] : [{ field: 'app', op: '==', value: props.app }],
);
const links = computed(() => {
    const names = new Map(props.map?.nodes.map((one) => [one.id, one.name]));

    return (props.map?.links ?? []).map((link) => ({
        ...link,
        key: `${link.from} ${link.to}`,
        fromName: names.get(link.from) ?? '',
        toName: names.get(link.to) ?? '',
    }));
});
const slowest = computed(() => Math.max(1, ...props.traces.map((t) => t.ms)));

const pills = computed<{ value: Show; label: string }[]>(() => [
    { value: 'all', label: trans('All') },
    { value: 'errors', label: trans('Failed') },
    {
        value: 'slow',
        label: trans('Over :time', { time: took(props.keeps.slowMs) }),
    },
]);

function look(
    next: Partial<{
        when: When;
        view: View;
        show: Show;
        app: string | null;
        q: string;
    }>,
): void {
    const query = {
        when: props.when,
        view: props.view,
        show: props.show,
        app: props.app,
        q: search.value.trim(),
        ...next,
    };
    router.get(
        onWorkspace(tracesRoutes.index(props.workspace.slug)).url,
        {
            ...('from' in query.when
                ? query.when
                : query.when.range === USUAL
                  ? {}
                  : { range: query.when.range }),
            ...(query.view === 'overview' ? {} : { view: query.view }),
            ...(query.view === 'traces' && query.show !== 'all'
                ? { show: query.show }
                : {}),
            ...(query.app ? { app: query.app } : {}),
            ...(lists(query.view) && query.q ? { q: query.q } : {}),
        },
        {
            preserveState: true,
            preserveScroll: true,
            replace: true,
            onStart: () => (loading.value = true),
            onFinish: () => (loading.value = false),
        },
    );
}

function lists(view: View): boolean {
    return view === 'traces' || view === 'errors';
}

function setWhen(when: When): void {
    zoomedFrom.value = [];
    look({ when });
}

function zoom(from: number, to: number): void {
    zoomedFrom.value.push(props.when);
    look({ when: { from, to } });
}

function back(): void {
    look({ when: zoomedFrom.value.pop() ?? { range: USUAL } });
}

/** A click on something in a chart goes to the traces behind it, or to the figures for just that. */
function pick(tile: Tile, names: (string | null)[]): void {
    const query = tile.query;
    if (!query) return;
    const of = (field: string): string | null =>
        names[query.by.indexOf(field)] ?? null;
    const app = of('app') ?? props.app;

    if (of('error') !== null) {
        search.value = of('error') ?? '';
        look({ view: 'traces', show: 'errors', app, q: search.value });
    } else if (of('request') !== null) {
        search.value = of('request') ?? '';
        look({ view: 'traces', show: 'all', app, q: search.value });
    } else if (query.by.length === 1 && query.by[0] === 'app') {
        look({ app });
    } else if (query.by.length > 0) {
        router.visit(
            exploreHref(
                written({
                    ...query,
                    show: ['rate()', 'p95(duration)', 'error_rate()'].filter(
                        (key) =>
                            props.sources
                                .find((one) => one.key === query.source)
                                ?.figures.some((one) => one.key === key),
                    ),
                    where: [
                        ...query.where,
                        ...filters.value,
                        ...query.by.map((field, i) => ({
                            field,
                            op: '==' as const,
                            value: names[i] ?? '',
                        })),
                    ],
                    by: [],
                }),
                props.when,
                'line',
            ),
        );
    }
}

function open(node: AppNode): void {
    if (node.kind === 'app') {
        look(
            node.name === props.app ? { view: 'overview' } : { app: node.name },
        );
    } else {
        look({ view: node.kind === 'database' ? 'database' : 'calls' });
    }
}

function traceHref(trace: TraceRow): string {
    return onWorkspace(
        tracesRoutes.show({
            workspace: props.workspace.slug,
            trace: trace.id,
        }),
    ).url;
}

let typing: ReturnType<typeof setTimeout> | undefined;
watch(search, (value) => {
    clearTimeout(typing);
    if (value.trim() === props.search || !lists(props.view)) return;
    typing = setTimeout(() => look({ q: value.trim() }), 300);
});

let reload: ReturnType<typeof setInterval> | undefined;

function onKey(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    if (
        event.key === '/' &&
        !['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName ?? '') &&
        !target?.isContentEditable
    ) {
        event.preventDefault();
        searchWell.value?.focus();
    }
}

onMounted(() => {
    reload = setInterval(() => {
        now.value = Date.now();
        // A stretch in the past doesn't change.
        if (
            document.visibilityState === 'visible' &&
            !loading.value &&
            'range' in props.when
        ) {
            tick.value++;
            router.reload({
                only: [
                    'totals',
                    'chart',
                    'services',
                    'routes',
                    'traces',
                    'map',
                ],
            });
        }
    }, 20000);
    window.addEventListener('keydown', onKey);
});

onBeforeUnmount(() => {
    clearTimeout(typing);
    clearInterval(reload);
    window.removeEventListener('keydown', onKey);
});
</script>

<template>
    <Head :title="$t('Traces')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: monitorsHref },
            { label: $t('Traces') },
        ]"
    />

    <div class="flex min-h-full flex-col">
        <MonitorTabs active="traces" />

        <div
            v-if="nothing"
            class="flex flex-1 flex-col items-center justify-center px-6 py-20 text-center"
        >
            <EmptyArt chip="layers-fill" />
            <h2
                class="mt-4 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{ waitingTitle }}
            </h2>
            <p class="mt-1 max-w-md text-[13px]/5 text-pretty text-fg-tertiary">
                {{ waitingText }}
            </p>
            <div class="mt-5 flex flex-wrap justify-center gap-2">
                <DashButton
                    :variant="collectors ? 'secondary' : 'primary'"
                    :label="collectors ? $t('Telemetry') : $t('Turn on traces')"
                    :href="telemetryHref"
                />
                <GuideButton
                    :to="
                        collectors
                            ? '/guides/traces#nothing-showing-up'
                            : '/guides/traces'
                    "
                    :label="
                        collectors
                            ? $t('Nothing showing up?')
                            : $t('What’s a trace?')
                    "
                    size="md"
                />
            </div>
        </div>

        <template v-else>
            <div class="px-5 pt-3.5 pb-1">
                <DashTray icon="activity-fill" :title="app ?? $t('Every app')">
                    <template v-if="app" #meta>
                        <button
                            type="button"
                            class="flex cursor-pointer items-center gap-1 rounded-[5px] text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                            @click="look({ app: null })"
                        >
                            <X class="size-3.5" />{{ $t('Show every app') }}
                        </button>
                    </template>
                    <template #actions>
                        <RangePicker
                            :model-value="when"
                            :days="keeps.counts"
                            @update:model-value="setWhen"
                            @back="back"
                        />
                    </template>
                    <dl
                        class="grid grid-cols-2 gap-y-1 px-1 pt-1 sm:grid-cols-4"
                    >
                        <div
                            v-for="figure in figures"
                            :key="figure.label"
                            class="flex min-w-0 flex-col gap-0.5 px-3 pt-2.5"
                        >
                            <dt class="truncate text-[12px]/4 text-fg-tertiary">
                                {{ figure.label }}
                            </dt>
                            <dd class="flex items-baseline gap-1.5">
                                <span
                                    class="text-[17px]/6 font-medium tracking-[-0.015em] whitespace-nowrap tabular-nums"
                                    :class="figure.tone ?? 'text-fg-primary'"
                                    >{{ figure.value }}</span
                                >
                                <span
                                    v-if="figure.detail"
                                    class="truncate text-[12px]/4 text-fg-tertiary"
                                    >{{ figure.detail }}</span
                                >
                            </dd>
                        </div>
                    </dl>
                    <RequestsChart
                        :bars="chart"
                        :live="'range' in when"
                        @zoom="zoom"
                    />
                </DashTray>
            </div>

            <div class="flex flex-wrap items-center gap-2 px-5 pt-3.5 pb-3">
                <div
                    ref="viewRow"
                    class="-mx-5 max-w-[calc(100%+2.5rem)] [scrollbar-width:none] overflow-x-auto px-5"
                >
                    <FilterPills
                        :model-value="view"
                        :options="views"
                        :label="$t('What to look at')"
                        class="w-max"
                        @update:model-value="look({ view: $event })"
                    />
                </div>
                <span class="min-w-0 flex-1" />
                <SelectMenu
                    :model-value="app ?? EVERY"
                    :options="apps"
                    :aria-label="$t('App')"
                    class="ds-raised-button h-[31px] max-w-56 text-[13px]"
                    @update:model-value="look({ app: String($event) || null })"
                />
            </div>

            <div v-if="charts.length" class="px-5 pb-2">
                <TileGrid
                    :tiles="charts"
                    :when="when"
                    :filters="filters"
                    :sources="sources"
                    :dashboards="dashboards"
                    :tick="tick"
                    :manage="canManage"
                    :ai="ai"
                    @zoom="zoom"
                    @pick="pick"
                />
            </div>

            <template v-if="view === 'map' && map">
                <div class="px-5 pb-1">
                    <DashTray
                        icon="layers-fill"
                        :title="$t('What calls what')"
                        guide="/guides/traces#reading-them"
                        :guide-label="$t('How to read this')"
                    >
                        <template #meta>{{
                            $t('Requests, and the time 95% are answered within')
                        }}</template>
                        <AppMap
                            v-if="map.nodes.length"
                            :map="map"
                            :app="app"
                            @open="open"
                        />
                        <EmptyNote
                            v-else
                            :title="$t('No requests in this range yet.')"
                        />
                    </DashTray>
                </div>
                <p
                    v-if="map.more"
                    class="px-5 pt-2 text-[12px]/4 text-fg-muted"
                >
                    {{
                        $t('The :count quietest aren’t drawn.', {
                            count: String(map.more),
                        })
                    }}
                </p>
                <div v-if="links.length" class="pt-4">
                    <DashTable class="border-t-[0.5px] border-edge-tabs">
                        <template #head>
                            <DashTh icon="layers-fill" :width="240" first>{{
                                $t('App')
                            }}</DashTh>
                            <DashTh
                                :drops="1"
                                icon="layers-fill"
                                :width="260"
                                >{{ $t('Calls') }}</DashTh
                            >
                            <DashTh icon="activity-fill" :width="120">{{
                                $t('Times')
                            }}</DashTh>
                            <DashTh icon="info-fill" :width="120">{{
                                $t('Failed')
                            }}</DashTh>
                            <DashTh icon="sort-fill" :width="120">{{
                                $t('Half within')
                            }}</DashTh>
                            <DashTh icon="sort-fill" fill>{{
                                $t('95% within')
                            }}</DashTh>
                        </template>
                        <DashTr v-for="link in links" :key="link.key">
                            <DashTd first>
                                <BrandLogo :name="link.fromName" />
                                <span
                                    class="truncate font-medium tracking-[-0.01em] text-fg-primary"
                                    >{{ link.fromName }}</span
                                >
                            </DashTd>
                            <DashTd>
                                <BrandLogo :name="link.toName" />
                                <span class="truncate">{{ link.toName }}</span>
                            </DashTd>
                            <DashTd
                                ><span class="tabular-nums">{{
                                    said(link.calls, 'count')
                                }}</span></DashTd
                            >
                            <DashTd
                                ><span
                                    class="tabular-nums"
                                    :class="
                                        link.errors
                                            ? 'text-status-down'
                                            : 'text-fg-muted'
                                    "
                                    >{{
                                        errorShare({
                                            requests: link.calls,
                                            errors: link.errors,
                                            p50: null,
                                            p95: null,
                                        })
                                    }}</span
                                ></DashTd
                            >
                            <DashTd
                                ><span class="tabular-nums">{{
                                    took(link.p50)
                                }}</span></DashTd
                            >
                            <DashTd
                                ><span class="tabular-nums">{{
                                    took(link.p95)
                                }}</span></DashTd
                            >
                        </DashTr>
                    </DashTable>
                </div>
            </template>

            <div
                v-if="
                    view === 'overview' &&
                    (app === null ? services.length : routes.length)
                "
            >
                <h2
                    class="px-5 pt-5 pb-2.5 text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                >
                    {{ app === null ? $t('Apps') : $t('Requests to this app') }}
                </h2>
                <DashTable class="border-t-[0.5px] border-edge-tabs">
                    <template #head>
                        <DashTh
                            :icon="app === null ? 'layers-fill' : 'globe-fill'"
                            :width="340"
                            first
                            >{{
                                app === null ? $t('App') : $t('Request')
                            }}</DashTh
                        >
                        <DashTh icon="activity-fill" :width="120">{{
                            $t('Requests')
                        }}</DashTh>
                        <DashTh icon="info-fill" :width="120">{{
                            $t('Failed')
                        }}</DashTh>
                        <DashTh icon="sort-fill" :width="120">{{
                            $t('Half within')
                        }}</DashTh>
                        <DashTh icon="sort-fill" :width="120">{{
                            $t('95% within')
                        }}</DashTh>
                        <DashTh v-if="app === null" icon="machines-fill" fill>{{
                            $t('Machine')
                        }}</DashTh>
                        <DashTh v-else fill />
                    </template>
                    <DashTr
                        v-for="row in app === null
                            ? services.map((one) => ({
                                  ...one,
                                  name: one.service,
                              }))
                            : routes.map((one) => ({ ...one, machines: [] }))"
                        :key="row.name"
                        clickable
                        @click="
                            app === null
                                ? look({ app: row.name, q: '' })
                                : look({
                                      view: 'traces',
                                      q: (search = row.name),
                                  })
                        "
                    >
                        <DashTd first>
                            <BrandLogo v-if="app === null" :name="row.name" />
                            <button
                                type="button"
                                class="max-w-[300px] cursor-pointer truncate font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                                :title="row.name"
                            >
                                {{ row.name }}
                            </button>
                        </DashTd>
                        <DashTd
                            ><span class="tabular-nums">{{
                                row.requests.toLocaleString()
                            }}</span></DashTd
                        >
                        <DashTd>
                            <span
                                class="tabular-nums"
                                :class="
                                    row.errors
                                        ? 'text-status-down'
                                        : 'text-fg-muted'
                                "
                                >{{ errorShare(row) }}</span
                            >
                        </DashTd>
                        <DashTd
                            ><span class="tabular-nums">{{
                                took(row.p50)
                            }}</span></DashTd
                        >
                        <DashTd
                            ><span class="tabular-nums">{{
                                took(row.p95)
                            }}</span></DashTd
                        >
                        <DashTd>
                            <span
                                class="max-w-[320px] truncate text-fg-tertiary"
                                :title="row.machines.join(', ')"
                                >{{
                                    row.machines.length > 2
                                        ? $t(':first and :count more', {
                                              first: row.machines[0],
                                              count: String(
                                                  row.machines.length - 1,
                                              ),
                                          })
                                        : row.machines.join(', ')
                                }}</span
                            >
                        </DashTd>
                    </DashTr>
                </DashTable>
            </div>

            <template v-if="lists(view)">
                <div
                    class="flex min-h-14 flex-wrap items-center gap-2 px-5 pt-4 pb-3"
                >
                    <SearchWell
                        ref="searchWell"
                        v-model="search"
                        :placeholder="
                            $t('Search requests, or paste a trace ID')
                        "
                        :width="300"
                        class="max-sm:w-full!"
                    />
                    <FilterPills
                        v-if="view === 'traces'"
                        :model-value="show"
                        :label="$t('Show')"
                        :options="pills"
                        @update:model-value="look({ show: $event })"
                    />
                    <span class="min-w-0 flex-1" />
                    <span class="text-[12px]/4 text-pretty text-fg-muted">{{
                        $t(
                            'Every failed or slow request, and :percent% of the rest, for :days days.',
                            {
                                percent: String(keeps.percent),
                                days: String(keeps.days),
                            },
                        )
                    }}</span>
                </div>
                <DashTable class="border-t-[0.5px] border-edge-tabs">
                    <template #head>
                        <DashTh icon="layers-fill" :width="460" first>{{
                            $t('Trace')
                        }}</DashTh>
                        <DashTh icon="info-fill" :width="110">{{
                            $t('Status')
                        }}</DashTh>
                        <DashTh icon="sort-fill" :width="200">{{
                            $t('Took')
                        }}</DashTh>
                        <DashTh :drops="2" icon="table-fill" :width="80">{{
                            $t('Steps')
                        }}</DashTh>
                        <DashTh icon="machines-fill" :width="160">{{
                            $t('Machine')
                        }}</DashTh>
                        <DashTh icon="activity-fill" fill>{{
                            $t('When')
                        }}</DashTh>
                    </template>
                    <DashTr
                        v-for="trace in traces"
                        :key="trace.id"
                        clickable
                        @pointerenter="ahead(traceHref(trace))"
                        @pointerleave="notAhead"
                        @click="router.visit(traceHref(trace))"
                    >
                        <DashTd first>
                            <span
                                class="flex max-w-[420px] min-w-0 items-center gap-2"
                            >
                                <Link
                                    :href="traceHref(trace)"
                                    class="max-w-[300px] shrink-0 truncate font-medium tracking-[-0.01em] text-fg-primary"
                                    :title="trace.name"
                                    @click.stop
                                    >{{ trace.name }}</Link
                                >
                                <span
                                    v-if="app === null"
                                    class="shrink-0 text-[12px]/4 text-fg-muted"
                                    >{{ trace.service }}</span
                                >
                                <span
                                    v-if="trace.failure"
                                    class="min-w-0 truncate text-[12px]/4 text-status-down"
                                    :title="trace.failure"
                                    >{{ trace.failure }}</span
                                >
                            </span>
                        </DashTd>
                        <DashTd>
                            <StatusBadge
                                :status="trace.error ? 'down' : 'live'"
                                :label="trace.error ? $t('Failed') : $t('OK')"
                            />
                        </DashTd>
                        <DashTd>
                            <span
                                class="h-1.5 rounded-full"
                                :class="
                                    trace.error
                                        ? 'bg-status-down'
                                        : 'bg-(color:--light-d6) dark:bg-(color:--dark-3d)'
                                "
                                :style="{
                                    width: `${Math.max(3, Math.round((trace.ms / slowest) * 100))}px`,
                                }"
                                aria-hidden="true"
                            />
                            <span class="tabular-nums">{{
                                took(trace.ms)
                            }}</span>
                        </DashTd>
                        <DashTd
                            ><span class="text-fg-tertiary tabular-nums">{{
                                trace.spans
                            }}</span></DashTd
                        >
                        <DashTd>
                            <BrandLogo :name="trace.machine.provider" />
                            <span class="truncate">{{
                                trace.machine.name
                            }}</span>
                        </DashTd>
                        <DashTd>
                            <span
                                class="text-fg-tertiary"
                                :title="
                                    dayAndTime(new Date(trace.at).toISOString())
                                "
                                >{{
                                    relative(
                                        new Date(trace.at).toISOString(),
                                        now,
                                    )
                                }}</span
                            >
                        </DashTd>
                    </DashTr>
                </DashTable>
                <EmptyNote
                    v-if="traces.length === 0"
                    :title="
                        show === 'errors'
                            ? $t('Nothing failed in this range.')
                            : show === 'slow'
                              ? $t('Nothing was slow in this range.')
                              : $t('No traces match.')
                    "
                    :clearable="
                        (view === 'traces' && show !== 'all') || search !== ''
                    "
                    @clear="
                        search = '';
                        look({ show: 'all', q: '' });
                    "
                />
            </template>
        </template>
    </div>
</template>
