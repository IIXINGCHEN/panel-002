<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    Bell,
    Download,
    LayoutDashboard,
    Lightbulb,
    Link2,
    Play,
    X,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import AddToDashboard from '@/components/explore/AddToDashboard.vue';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartPicker from '@/components/explore/ChartPicker.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import type { Example } from '@/components/explore/examples';
import { EXAMPLES } from '@/components/explore/examples';
import type {
    ChartKind,
    Query,
    SourceInfo,
    When,
} from '@/components/explore/explore';
import {
    download,
    exploreHref,
    figureName,
    figureOf,
    kindsFor,
    ready,
    seriesOf,
    show,
    stepName,
    titleOf,
} from '@/components/explore/explore';
import FiguresTable from '@/components/explore/FiguresTable.vue';
import { meanings } from '@/components/explore/meanings';
import type { PickOption } from '@/components/explore/PickMenu.vue';
import PickMenu from '@/components/explore/PickMenu.vue';
import QueryBuilder from '@/components/explore/QueryBuilder.vue';
import QueryEditor from '@/components/explore/QueryEditor.vue';
import RangePicker from '@/components/explore/RangePicker.vue';
import { useAnswer } from '@/components/explore/useAnswer';
import { useDark } from '@/components/explore/useDark';
import WhatChanged from '@/components/explore/WhatChanged.vue';
import { marks, useWhy } from '@/components/explore/why';
import type { Worded } from '@/components/explore/WordsBox.vue';
import WordsBox from '@/components/explore/WordsBox.vue';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';
import type { Workspace } from '@/types';

type Mode = 'build' | 'write';
type Recent = { text: string; chart: ChartKind };

const props = defineProps<{
    workspace: Workspace;
    sources: SourceInfo[];
    dashboards: { id: number; name: string }[];
    canManage: boolean;
    /** There's a model to ask. */
    ai: boolean;
}>();

const RECENT = 'serveros.explore.recent';
const MODE = 'serveros.explore.mode';
const KINDS: ChartKind[] = [
    'line',
    'area',
    'bars',
    'list',
    'number',
    'table',
    'heat',
];

const address = new URL(window.location.href).searchParams;
const START = 'machines | show avg(cpu) by machine';

function stored<T>(key: string, otherwise: T): T {
    try {
        return (JSON.parse(localStorage.getItem(key) ?? 'null') ??
            otherwise) as T;
    } catch {
        return otherwise;
    }
}

function keep(key: string, value: unknown): void {
    try {
        localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // No room, or storage is off: it's only a convenience.
    }
}

const mode = ref<Mode>(
    stored<Mode>(MODE, 'build') === 'write' ? 'write' : 'build',
);
const query = ref<Query | null>(null);
/** What's written, and what was last run of it. */
const written = ref(address.get('q') || START);
const ran = ref<string | null>(written.value);
const from = Number(address.get('from'));
const to = Number(address.get('to'));
const when = ref<When>(
    from > 0 && to > from
        ? { from, to }
        : { range: address.get('range') || '24h' },
);
/** Where to go back to from a zoom. */
const zoomedFrom = ref<When[]>([]);
const first = address.get('chart') as ChartKind | null;
const chart = ref<ChartKind>(first && KINDS.includes(first) ? first : 'line');
const hidden = ref<string[]>([]);
const recent = ref<Recent[]>(stored<Recent[]>(RECENT, []));
const alerting = ref(false);
const adding = ref(false);
const dark = useDark();

// The address or an example comes as text; picking changes the query itself.
const asked = computed(() =>
    ran.value !== null
        ? { text: ran.value, ...when.value, compare: true }
        : query.value
          ? { query: ready(query.value), ...when.value, compare: true }
          : null,
);
const { said, error, loading, again } = useAnswer(() => asked.value, 180);

const source = computed(() =>
    props.sources.find(
        (one) => one.key === (query.value?.source ?? said.value?.query.source),
    ),
);
const answer = computed(() => said.value?.answer ?? null);
const answered = computed(() =>
    props.sources.find((one) => one.key === said.value?.query.source),
);
const kinds = computed(() =>
    said.value ? kindsFor(said.value.query, answered.value) : [],
);
const drawn = computed<ChartKind>(() =>
    kinds.value.includes(chart.value)
        ? chart.value
        : (kinds.value[0] ?? 'line'),
);
const series = computed(() =>
    answer.value ? seriesOf(answer.value, dark.value) : [],
);

const title = computed(() =>
    said.value ? titleOf(said.value.answer, answered.value) : trans('Chart'),
);
const totals = computed(() => {
    const one = answer.value;
    if (!one || one.figures.some((figure) => figure.spread)) return [];

    return one.figures.map((figure, i) => {
        const now = one.totals[i];
        const was = one.before?.[i] ?? null;
        const change =
            now === null || was === null || was === 0
                ? null
                : ((now - was) / Math.abs(was)) * 100;

        return {
            key: figure.key,
            label: figureName(figure),
            value: show(now, figure.unit),
            change:
                change === null
                    ? null
                    : Math.abs(change) < 1
                      ? trans('about the same as before')
                      : change > 0
                        ? trans('up :share from :before', {
                              share: `${Math.min(9999, change).toFixed(0)}%`,
                              before: show(was, figure.unit),
                          })
                        : trans('down :share from :before', {
                              share: `${Math.abs(change).toFixed(0)}%`,
                              before: show(was, figure.unit),
                          }),
        };
    });
});

const starts = computed<PickOption[]>(() => [
    ...recent.value.map((one, i) => ({
        value: `recent:${i}`,
        label: one.text.replace(/\s*\n\s*/g, ' '),
        group: trans('Recent'),
    })),
    ...props.sources.flatMap((one) =>
        (EXAMPLES[one.key] ?? []).map((example, i) => ({
            value: `${one.key}:${i}`,
            label: trans(example.title),
            group: trans(one.label),
        })),
    ),
]);

function start(value: string): void {
    const [key, i] = value.split(':');
    const one: Example | Recent | undefined =
        key === 'recent' ? recent.value[Number(i)] : EXAMPLES[key]?.[Number(i)];
    if (!one) return;
    written.value = one.text;
    ran.value = one.text;
    chart.value = one.chart;
    const range = 'range' in one ? (one.range as string | undefined) : null;
    if (range) when.value = { range };
}

/** What they said, as a query: it's run straight away, and there to change. */
function worded(one: Worded): void {
    written.value = one.text;
    ran.value = one.text;
    chart.value = one.chart;
    zoomedFrom.value = [];
    when.value = { range: one.range };
}

function build(next: Query): void {
    query.value = next;
    ran.value = null;
}

function run(): void {
    if (ran.value === written.value) again();
    else ran.value = written.value;
}

function setMode(next: Mode): void {
    if (next === 'build' && ran.value !== written.value) run();
    mode.value = next;
    keep(MODE, next);
}

function zoom(start: number, end: number): void {
    zoomedFrom.value.push(when.value);
    when.value = { from: start, to: end };
}

function back(): void {
    when.value = zoomedFrom.value.pop() ?? { range: '24h' };
}

function setWhen(next: When): void {
    zoomedFrom.value = [];
    when.value = next;
}

/** Only this one: it becomes a filter, and stops being a split. */
function pick(names: (string | null)[]): void {
    const one = said.value;
    if (!one || one.query.by.length === 0) return;
    build({
        ...one.query,
        where: [
            ...one.query.where.filter(
                (each) => !one.query.by.includes(each.field),
            ),
            ...one.query.by.map((field, i) => ({
                field,
                op: '==' as const,
                value: names[i] ?? '',
            })),
        ],
        by: [],
    });
}

function toggle(key: string): void {
    hidden.value = hidden.value.includes(key)
        ? hidden.value.filter((one) => one !== key)
        : [...hidden.value, key];
}

const words = computed(() =>
    said.value ? meanings(said.value.query, answered.value) : [],
);

const { why, error: whyNot, looking, explain, clear: unexplain } = useWhy();
const explained = computed(
    () => looking.value || why.value !== null || whyNot.value !== null,
);

function look(): void {
    if (!said.value) return;
    void explain({ text: said.value.text, ...when.value });
}

// An explanation is of one chart: another question or time needs its own.
watch(
    () => JSON.stringify([said.value?.text, when.value]),
    () => unexplain(),
);

// One it can't read, from the address or an example: the text is there to put right.
watch(error, (is) => {
    if (is && !query.value) mode.value = 'write';
});

let settling: ReturnType<typeof setTimeout> | undefined;
let shownText: string | null = null;

watch(said, (one) => {
    if (!one) return;
    query.value = one.query;
    // Someone still writing keeps what they have.
    if (mode.value === 'build' || ran.value === null) written.value = one.text;
    if (one.range && 'range' in when.value && when.value.range !== one.range) {
        when.value = { range: one.range };
    }
    const href = exploreHref(one.text, when.value, drawn.value);
    if (shownText !== one.text) hidden.value = [];
    // Each question is a step to go back to; the first is the page itself.
    if (shownText === null || shownText === one.text) {
        router.replace({
            url: href,
            preserveState: true,
            preserveScroll: true,
        });
    } else {
        router.push({ url: href, preserveState: true, preserveScroll: true });
    }
    shownText = one.text;

    clearTimeout(settling);
    settling = setTimeout(() => {
        recent.value = [
            { text: one.text, chart: drawn.value },
            ...recent.value.filter((each) => each.text !== one.text),
        ].slice(0, 8);
        keep(RECENT, recent.value);
    }, 4000);
});
watch(chart, () => {
    if (!said.value) return;
    router.replace({
        url: exploreHref(said.value.text, when.value, drawn.value),
        preserveState: true,
        preserveScroll: true,
    });
});

onBeforeUnmount(() => clearTimeout(settling));

const draft = computed<AlertDraft>(() => ({
    name: title.value.slice(0, 80),
    query: said.value?.query ?? {
        source: 'machines',
        show: ['avg(cpu)'],
        where: [],
        by: [],
        order: 'desc',
        limit: 10,
    },
    looksBack: '15m',
    side: 'above',
    limit: null,
    every: 60,
}));
const canAlert = computed(
    () =>
        !!said.value &&
        !figureOf(answered.value, said.value.query.show[0]).spread,
);

/** Where what's behind the figures can be read line by line. */
const deeper = computed(() => {
    const one = said.value?.query;
    if (!one) return null;
    const is = (field: string): string | null => {
        const found = one.where.find(
            (each) =>
                each.field === field &&
                each.op === '==' &&
                typeof each.value === 'string',
        );

        return found ? String(found.value) : null;
    };
    const range = 'range' in when.value ? when.value.range : '24h';
    const params = new URLSearchParams();
    if (['requests', 'traces', 'calls'].includes(one.source)) {
        const app = is('app');
        const request = is('request');
        if (['1h', '7d'].includes(range)) params.set('range', range);
        if (app) params.set('app', app);
        if (request) params.set('q', request);

        return {
            label: trans('See the traces'),
            href: workspacePath(
                `/monitors/traces${params.size ? `?${params}` : ''}`,
            ),
        };
    }
    if (one.source === 'logs') {
        const level = is('level');
        if (level) params.set('level', level);

        return {
            label: trans('See the lines'),
            href: workspacePath(`/logs${params.size ? `?${params}` : ''}`),
        };
    }

    return null;
});

async function copyLink(): Promise<void> {
    await navigator.clipboard.writeText(window.location.href);
    toast.success(trans('Link copied.'));
}
</script>

<template>
    <Head :title="$t('Explore')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: workspacePath('/monitors') },
            { label: $t('Explore') },
        ]"
    >
        <template v-if="canManage" #actions>
            <DashButton
                :icon="Bell"
                :label="$t('Add alert')"
                :disabled="!canAlert"
                class="max-sm:hidden!"
                @click="alerting = true"
            />
            <DashButton
                variant="primary"
                :icon="LayoutDashboard"
                :label="$t('Add to dashboard')"
                :disabled="!said"
                @click="adding = true"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col">
        <MonitorTabs active="explore" />

        <div class="flex flex-col gap-3.5 px-5 pt-3.5 pb-8">
            <DashTray
                icon="search-fill"
                :title="$t('Query')"
                guide="/guides/explore"
                :guide-label="$t('How to ask')"
                wrap
            >
                <template #actions>
                    <PickMenu
                        :options="starts"
                        :label="$t('Start from')"
                        :placeholder="$t('Find an example')"
                        wide
                        @pick="start"
                    >
                        <template #trigger>
                            <DashButton size="sm" :label="$t('Examples')" />
                        </template>
                    </PickMenu>
                    <FilterPills
                        :model-value="mode"
                        :options="[
                            { value: 'build', label: $t('Pick') },
                            { value: 'write', label: $t('Write') },
                        ]"
                        :label="$t('How to ask')"
                        @update:model-value="setMode"
                    />
                </template>
                <div class="flex flex-col gap-3 p-3.5">
                    <WordsBox
                        v-if="ai"
                        :text="said?.text ?? null"
                        :range="'range' in when ? when.range : null"
                        @done="worded"
                    />
                    <div v-if="mode === 'build'">
                        <QueryBuilder
                            v-if="query"
                            :model-value="query"
                            :sources="sources"
                            @update:model-value="build"
                        />
                        <div
                            v-else
                            class="flex h-[136px] flex-col gap-2 motion-safe:animate-pulse"
                            aria-hidden="true"
                        >
                            <span
                                v-for="wide in [104, 88, 72, 72]"
                                :key="wide"
                                class="flex h-7 items-center gap-3"
                            >
                                <span class="w-[72px] shrink-0">
                                    <span
                                        class="explore-ghost h-3 w-10 rounded-[4px]"
                                    />
                                </span>
                                <span
                                    class="explore-ghost h-7 rounded-[7px]"
                                    :style="{ width: `${wide}px` }"
                                />
                            </span>
                        </div>
                        <p
                            v-if="error"
                            class="mt-2.5 text-[12.5px]/5 text-status-down"
                            role="alert"
                        >
                            {{ error.message }}
                        </p>
                    </div>
                    <div v-else>
                        <QueryEditor
                            v-model="written"
                            :sources="sources"
                            :error="error?.message ?? null"
                            :at="written === ran ? (error?.at ?? null) : null"
                            @run="run"
                        />
                        <div class="mt-2.5 flex items-center gap-3">
                            <DashButton
                                size="sm"
                                variant="primary"
                                :icon="Play"
                                :label="$t('Run')"
                                @click="run"
                            />
                            <span class="text-[12px]/4 text-fg-muted">{{
                                $t('⌘ and Enter runs it too.')
                            }}</span>
                        </div>
                    </div>
                </div>
            </DashTray>

            <DashTray icon="activity-fill" :title="title" wrap>
                <template #actions>
                    <RangePicker
                        :model-value="when"
                        :days="source?.days"
                        @update:model-value="setWhen"
                        @back="back"
                    />
                    <ChartPicker
                        :model-value="drawn"
                        :kinds="kinds"
                        @update:model-value="chart = $event"
                    />
                    <DashButton
                        size="sm"
                        :icon="Lightbulb"
                        :label="$t('Explain')"
                        :loading="looking"
                        :disabled="!said"
                        @click="look"
                    />
                </template>
                <div
                    class="flex flex-col transition-opacity duration-150"
                    :class="loading && said ? 'opacity-55' : ''"
                    :aria-busy="loading"
                >
                    <dl
                        v-if="totals.length && drawn !== 'number'"
                        class="flex flex-wrap gap-x-8 gap-y-2 px-4 pt-3.5"
                    >
                        <div
                            v-for="one in totals"
                            :key="one.key"
                            class="flex min-w-0 flex-col gap-0.5"
                        >
                            <dt class="truncate text-[12px]/4 text-fg-tertiary">
                                {{ one.label }}
                            </dt>
                            <dd
                                class="flex flex-wrap items-baseline gap-x-2 text-[17px]/6 font-medium tracking-[-0.015em] text-fg-primary tabular-nums"
                            >
                                {{ one.value }}
                                <span
                                    v-if="one.change"
                                    class="text-[12px]/4 font-normal tracking-normal text-fg-muted"
                                    >{{ one.change }}</span
                                >
                            </dd>
                        </div>
                    </dl>
                    <div
                        v-else-if="!answer && loading"
                        class="flex gap-8 px-4 pt-3.5 motion-safe:animate-pulse"
                        aria-hidden="true"
                    >
                        <span class="flex h-[42px] flex-col justify-between">
                            <span
                                class="explore-ghost h-3 w-20 rounded-[4px]"
                            />
                            <span
                                class="explore-ghost h-5 w-28 rounded-[5px]"
                            />
                        </span>
                    </div>
                    <div
                        class="pt-3 pb-2"
                        :class="
                            drawn === 'table' || drawn === 'list'
                                ? 'min-h-40'
                                : 'h-[340px]'
                        "
                    >
                        <ChartBody
                            v-if="answer"
                            :answer="answer"
                            :chart="drawn"
                            :source="answered"
                            :legend="!answer.by.length"
                            :only="hidden"
                            :band="
                                why?.verdict === 'moved' ? why.stretch : null
                            "
                            :marks="why ? marks(why) : []"
                            @zoom="zoom"
                            @pick="pick"
                        />
                        <ChartSkeleton v-else-if="loading" :chart="chart" />
                        <p
                            v-else
                            class="grid h-full place-items-center px-4 text-center text-[13px]/5 text-fg-muted"
                        >
                            {{
                                $t('The chart shows here once the query runs.')
                            }}
                        </p>
                    </div>
                    <div
                        class="flex flex-wrap items-center gap-x-4 gap-y-1 border-t-[0.5px] border-edge-row px-4 py-2 text-[12px]/5 text-fg-muted"
                    >
                        <span v-if="answer">{{
                            $t('Each point is :time', {
                                time: stepName(answer.step),
                            })
                        }}</span>
                        <span v-if="answer">{{
                            $t('Worked out in :ms ms', {
                                ms: String(answer.took),
                            })
                        }}</span>
                        <span v-if="source">{{
                            $t('Goes back :days days', {
                                days: String(source.days),
                            })
                        }}</span>
                        <span class="flex-1" />
                        <DashButton
                            v-if="deeper"
                            size="sm"
                            :label="deeper.label"
                            :href="deeper.href"
                        />
                        <DashButton
                            size="sm"
                            :icon="Link2"
                            :label="$t('Copy link')"
                            @click="copyLink"
                        />
                        <DashButton
                            size="sm"
                            :icon="Download"
                            :label="$t('CSV')"
                            :disabled="!answer"
                            @click="answer && download(answer, title)"
                        />
                    </div>
                </div>
            </DashTray>

            <DashTray
                v-if="explained"
                icon="search-fill"
                :title="$t('What’s going on')"
            >
                <template #actions>
                    <DashButton
                        size="sm"
                        :icon="X"
                        :title="$t('Close')"
                        :aria-label="$t('Close')"
                        @click="unexplain"
                    />
                </template>
                <p
                    v-if="looking"
                    class="px-4 py-3.5 text-[13px]/5 text-fg-muted"
                    role="status"
                >
                    {{ $t('Looking at what changed…') }}
                </p>
                <p
                    v-else-if="whyNot"
                    class="px-4 py-3.5 text-[13px]/5 text-status-down"
                    role="alert"
                >
                    {{ whyNot }}
                </p>
                <template v-else-if="why && said">
                    <dl
                        v-if="words.length"
                        class="grid grid-cols-[132px_minmax(0,1fr)] gap-x-4 gap-y-1.5 border-b-[0.5px] border-edge-row px-4 py-3 text-[13px]/5 max-sm:grid-cols-1 max-sm:gap-y-0.5"
                    >
                        <template v-for="word in words" :key="word.name">
                            <dt class="text-fg-tertiary">{{ word.name }}</dt>
                            <dd
                                class="text-pretty text-fg-secondary max-sm:pb-1.5"
                            >
                                {{ word.text }}
                            </dd>
                        </template>
                    </dl>
                    <WhatChanged
                        :why="why"
                        :chart="{ title, query: said.text, ...when }"
                        :ai="ai"
                    />
                </template>
            </DashTray>

            <DashTray
                v-if="
                    answer &&
                    answer.by.length &&
                    answer.groups.length &&
                    drawn !== 'table' &&
                    drawn !== 'list'
                "
                icon="table-fill"
                :title="$t('Every group')"
                :meta="
                    $t('Click one to look at it alone', {
                        count: String(answer.groups.length),
                    })
                "
            >
                <FiguresTable
                    :answer="answer"
                    :source="answered"
                    :series="series"
                    :hidden="hidden"
                    @pick="pick"
                    @toggle="toggle"
                />
            </DashTray>
        </div>
    </div>

    <AlertDialog v-model:open="alerting" :sources="sources" :draft="draft" />
    <AddToDashboard
        v-if="said"
        v-model:open="adding"
        :query="said.query"
        :chart="drawn"
        :dashboards="dashboards"
        :suggested="title"
    />
</template>
