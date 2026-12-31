<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Lightbulb, Pause, Pencil, Play, Trash2, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    watch,
} from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import type { ChartAlert } from '@/components/explore/alerts';
import { everyText, limitText, stateOf } from '@/components/explore/alerts';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import ConfirmDialog from '@/components/explore/ConfirmDialog.vue';
import type { SourceInfo, When } from '@/components/explore/explore';
import {
    clock,
    day,
    exploreHref,
    show,
    stepName,
    titleOf,
} from '@/components/explore/explore';
import RangePicker from '@/components/explore/RangePicker.vue';
import { useAnswer } from '@/components/explore/useAnswer';
import WhatChanged from '@/components/explore/WhatChanged.vue';
import { marks, useWhy } from '@/components/explore/why';
import { relative } from '@/components/monitors/monitors';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import { workspacePath } from '@/lib/workspaceRoute';
import type { Workspace } from '@/types';

type AlertEvent = {
    id: number;
    value: number | null;
    detail: string | null;
    /** What stood out when it went off. */
    why: string | null;
    startedAt: string;
    endedAt: string | null;
};

const props = defineProps<{
    workspace: Workspace;
    alert: ChartAlert;
    events: AlertEvent[];
    sources: SourceInfo[];
    canManage: boolean;
    ai: boolean;
    muted: boolean;
}>();

const now = ref(Date.now());
const when = ref<When>({ range: '24h' });
const zoomedFrom = ref<When[]>([]);
const editing = ref(false);
const removing = ref(false);
const busy = ref(false);

const path = computed(() =>
    workspacePath(`/monitors/alerts/${props.alert.id}`),
);
const source = computed(() =>
    props.sources.find((one) => one.key === props.alert.query.source),
);
const { said, error, loading, again } = useAnswer(
    () => ({ query: props.alert.query, ...when.value }),
    150,
);
const title = computed(() =>
    said.value ? titleOf(said.value.answer, source.value) : trans('Chart'),
);
const state = computed(() => stateOf(props.alert));

const draft = computed<AlertDraft>(() => ({
    id: props.alert.id,
    name: props.alert.name,
    query: props.alert.query,
    looksBack: props.alert.looksBack,
    side: props.alert.side,
    limit: props.alert.limit,
    every: props.alert.every,
}));

const facts = computed(() => [
    {
        label: trans('Now'),
        value: show(props.alert.value, props.alert.unit),
        note: props.alert.detail,
    },
    { label: trans('Goes off'), value: limitText(props.alert), note: null },
    {
        label: trans('Checked'),
        value: props.alert.checkedAt
            ? relative(props.alert.checkedAt, now.value)
            : '–',
        note: everyText(props.alert),
    },
    {
        label: trans('Went off'),
        value:
            props.events.length === 0
                ? trans('never')
                : props.events.length === 1
                  ? trans('once')
                  : trans(':count times', {
                        count: String(props.events.length),
                    }),
        note: null,
    },
]);

function at(time: string): string {
    const seconds = new Date(time).getTime() / 1000;

    return `${day(seconds)}, ${clock(seconds)}`;
}

function lasted(event: AlertEvent): string {
    const seconds =
        ((event.endedAt ? new Date(event.endedAt).getTime() : now.value) -
            new Date(event.startedAt).getTime()) /
        1000;

    if (seconds < 90) return stepName(60);
    if (seconds < 5400) return stepName(Math.round(seconds / 60) * 60);
    if (seconds < 172_800) return stepName(Math.round(seconds / 3600) * 3600);

    return stepName(Math.round(seconds / 86400) * 86400);
}

function zoom(from: number, to: number): void {
    zoomedFrom.value.push(when.value);
    when.value = { from, to };
}

function back(): void {
    when.value = zoomedFrom.value.pop() ?? { range: '24h' };
}

const { why, error: whyNot, looking, explain, clear: unexplain } = useWhy();
const explained = computed(
    () => looking.value || why.value !== null || whyNot.value !== null,
);
// An explanation is of one stretch of time.
watch(
    () => JSON.stringify(when.value),
    () => unexplain(),
);

/** How far back each check looks, in seconds: what set it off began in there. */
const reach = computed(() => {
    const [, count = '15', unit = 'm'] =
        /^(\d+)([mhd])$/.exec(props.alert.looksBack) ?? [];

    return Number(count) * ({ m: 60, h: 3600, d: 86400 }[unit] ?? 60);
});

/** The time around when it went off, and why it did. */
async function look(event: AlertEvent): Promise<void> {
    const from = Math.floor(new Date(event.startedAt).getTime() / 1000);
    const upto = Math.floor(
        (event.endedAt ? new Date(event.endedAt).getTime() : now.value) / 1000,
    );
    const side = Math.max(1800, 2 * reach.value);
    zoomedFrom.value.push(when.value);
    when.value = {
        from: from - reach.value - side,
        to: Math.min(Math.floor(now.value / 1000), upto + side),
    };
    window.scrollTo({ top: 0 });
    await nextTick();
    void explain({
        query: props.alert.query,
        ...when.value,
        stretch: {
            from: from - reach.value,
            to: Math.max(upto, from + 60),
        },
    });
}

function pause(): void {
    router.patch(
        `${path.value}/pause`,
        { paused: !props.alert.paused },
        { preserveScroll: true },
    );
}

function remove(): void {
    busy.value = true;
    router.delete(path.value, {
        onFinish: () => {
            busy.value = false;
            removing.value = false;
        },
    });
}

let clockTick: ReturnType<typeof setInterval> | undefined;
let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    clockTick = setInterval(() => (now.value = Date.now()), 15_000);
    poll = setInterval(() => {
        if (document.visibilityState !== 'visible') return;
        router.reload({ only: ['alert', 'events'] });
        if ('range' in when.value) again();
    }, 60_000);
});
onBeforeUnmount(() => {
    clearInterval(clockTick);
    clearInterval(poll);
});
</script>

<template>
    <Head :title="alert.name" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: workspacePath('/monitors') },
            { label: $t('Alerts'), href: workspacePath('/monitors/alerts') },
            { label: alert.name },
        ]"
    >
        <template v-if="canManage" #actions>
            <DashButton
                :icon="Trash2"
                :title="$t('Delete')"
                :aria-label="$t('Delete')"
                @click="removing = true"
            />
            <DashButton
                :icon="alert.paused ? Play : Pause"
                :label="alert.paused ? $t('Resume') : $t('Pause')"
                @click="pause"
            />
            <DashButton
                variant="primary"
                :icon="Pencil"
                :label="$t('Edit')"
                @click="editing = true"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col pb-10">
        <MonitorTabs active="alerts" />

        <div class="flex flex-col gap-3.5 px-5 pt-3.5">
            <div class="flex flex-wrap items-start gap-x-10 gap-y-3 pb-1">
                <div class="flex flex-col gap-0.5">
                    <span class="text-[12px]/4 text-fg-tertiary">{{
                        $t('State')
                    }}</span>
                    <StatusBadge :status="state.status" :label="state.label" />
                </div>
                <div
                    v-for="fact in facts"
                    :key="fact.label"
                    class="flex min-w-0 flex-col gap-0.5"
                >
                    <span class="text-[12px]/4 text-fg-tertiary">{{
                        fact.label
                    }}</span>
                    <span
                        class="flex items-baseline gap-1.5 text-[13px]/5 font-medium text-fg-primary tabular-nums"
                        >{{ fact.value }}
                        <span
                            v-if="fact.note"
                            class="font-normal text-fg-muted"
                            >{{ fact.note }}</span
                        ></span
                    >
                </div>
            </div>
            <p
                v-if="alert.error"
                class="rounded-[10px] border-[0.5px] border-edge-tray bg-surface-tray px-4 py-2.5 text-[13px]/5 text-fg-secondary"
            >
                {{
                    $t('The last check failed: :reason', {
                        reason: alert.error,
                    })
                }}
            </p>
            <p
                v-if="muted"
                class="rounded-[10px] border-[0.5px] border-edge-tray bg-surface-tray px-4 py-2.5 text-[13px]/5 text-fg-secondary"
            >
                {{
                    $t(
                        'Alerts on charts are switched off in this workspace’s alert settings, so nobody is told. They’re still checked here.',
                    )
                }}
            </p>

            <DashTray icon="activity-fill" :title="title" wrap>
                <template #actions>
                    <RangePicker
                        :model-value="when"
                        :days="source?.days"
                        @update:model-value="
                            (next) => {
                                zoomedFrom = [];
                                when = next;
                            }
                        "
                        @back="back"
                    />
                    <DashButton
                        v-if="alert.text"
                        size="sm"
                        :label="$t('Open in Explore')"
                        :href="exploreHref(alert.text, when, 'line')"
                    />
                    <DashButton
                        size="sm"
                        :icon="Lightbulb"
                        :label="$t('Explain')"
                        :loading="looking"
                        :disabled="!said"
                        @click="explain({ query: alert.query, ...when })"
                    />
                </template>
                <div
                    class="h-[320px] pt-3 pb-2 transition-opacity"
                    :class="loading && said ? 'opacity-60' : ''"
                >
                    <ChartBody
                        v-if="said && !error"
                        :answer="said.answer"
                        chart="line"
                        :source="source"
                        :limit="{ value: alert.limit, side: alert.side }"
                        :band="why?.verdict === 'moved' ? why.stretch : null"
                        :marks="why ? marks(why) : []"
                        @zoom="zoom"
                    />
                    <p
                        v-else-if="error"
                        class="flex h-full items-center justify-center px-4 text-center text-[13px]/5 text-fg-muted"
                    >
                        {{ error.message }}
                    </p>
                    <ChartSkeleton v-else />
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
                <WhatChanged
                    v-else-if="why"
                    :why="why"
                    :chart="{
                        title: alert.name,
                        query: alert.text ?? why.text,
                        ...when,
                    }"
                    :ai="ai"
                />
            </DashTray>
        </div>

        <section class="pt-6">
            <h2
                class="px-5 pb-2 text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
            >
                {{ $t('When it went off') }}
            </h2>
            <DashTable
                v-if="events.length"
                class="border-t-[0.5px] border-edge-tabs"
            >
                <template #head>
                    <DashTh icon="history" :width="230" first>{{
                        $t('Started')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="180">{{
                        $t('Lasted')
                    }}</DashTh>
                    <DashTh icon="table-fill" :width="160">{{
                        $t('Furthest')
                    }}</DashTh>
                    <DashTh icon="search-fill" fill>{{
                        $t('What was behind it')
                    }}</DashTh>
                </template>
                <DashTr
                    v-for="event in events"
                    :key="event.id"
                    clickable
                    @click="look(event)"
                >
                    <DashTd first>
                        <span class="font-medium text-fg-primary">{{
                            at(event.startedAt)
                        }}</span>
                    </DashTd>
                    <DashTd>
                        <StatusBadge
                            v-if="!event.endedAt"
                            status="down"
                            :label="$t('Still going')"
                        />
                        <span v-else>{{ lasted(event) }}</span>
                    </DashTd>
                    <DashTd>
                        <span class="tabular-nums">{{
                            show(event.value, alert.unit)
                        }}</span>
                    </DashTd>
                    <DashTd>
                        <span
                            class="truncate"
                            :title="event.why ?? event.detail ?? undefined"
                            >{{ event.why ?? event.detail ?? '–' }}</span
                        >
                    </DashTd>
                </DashTr>
            </DashTable>
            <p v-else class="px-5 text-[13px]/5 text-fg-muted">
                {{ $t('It hasn’t gone off.') }}
            </p>
        </section>
    </div>

    <AlertDialog v-model:open="editing" :sources="sources" :draft="draft" />
    <ConfirmDialog
        v-model:open="removing"
        :title="$t('Delete :name?', { name: alert.name })"
        :detail="$t('Its history goes too. The chart’s data stays.')"
        :action="$t('Delete')"
        :busy="busy"
        @confirm="remove"
    />
</template>
