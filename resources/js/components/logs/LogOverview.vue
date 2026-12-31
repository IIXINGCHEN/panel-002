<script setup lang="ts">
import { ChevronDown, X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { Series, When } from '@/components/explore/explore';
import { DARK, LIGHT, show } from '@/components/explore/explore';
import PlotChart from '@/components/explore/PlotChart.vue';
import RangePicker from '@/components/explore/RangePicker.vue';
import { useDark } from '@/components/explore/useDark';
import type { Chart, Counted, Filters, Level } from '@/components/logs/lines';
import { counted } from '@/components/logs/lines';

/** How many lines there were, how many were trouble, and when. */
const {
    title,
    picked = false,
    chart,
    before = null,
    busiest = null,
    level = null,
    when,
    days,
    waiting = false,
    note = null,
} = defineProps<{
    title: string;
    /** It's about one service or machine, not all of them. */
    picked?: boolean;
    chart: Chart | null;
    /** The same length of time before it. */
    before?: Counted | null;
    busiest?: { label: string; name: string; share: number } | null;
    level?: Filters['level'];
    when: When;
    /** How many days of lines are kept. */
    days: number;
    waiting?: boolean;
    note?: string | null;
}>();
const folded = defineModel<boolean>('folded', { required: true });

const emit = defineEmits<{
    when: [when: When];
    back: [];
    zoom: [from: number, to: number];
    everything: [];
}>();

const dark = useDark();
const totals = computed(() => (chart ? counted(chart) : null));

/** Trouble sits on the floor of the chart, where it can be told apart from a busy hour. */
const series = computed<Series[]>(() => {
    const paint = dark.value ? DARK : LIGHT;
    const drawn: { level: Level; label: string; color: string }[] = [
        { level: 'error', label: trans('Errors'), color: paint[7] },
        ...(level === 'error'
            ? []
            : [
                  {
                      level: 'warn' as const,
                      label: trans('Warnings'),
                      color: paint[3],
                  },
              ]),
        ...(level === null
            ? [
                  {
                      level: 'info' as const,
                      label: trans('Info'),
                      color: paint[0],
                  },
                  {
                      level: 'debug' as const,
                      label: trans('Debug'),
                      color: dark.value ? '#5b5e74' : '#a6a8b8',
                  },
              ]
            : []),
    ];

    return drawn
        .map((one) => ({
            key: `level:${one.level}`,
            label: one.label,
            color: one.color,
            points: chart?.levels[one.level] ?? [],
        }))
        .filter((one) => one.points.some((n) => n > 0));
});

const share = (part: number, whole: number): string =>
    show(whole ? (part / whole) * 100 : 0, 'percent');

function change(now: number, was: number | undefined): string | null {
    if (!was) return null;
    const percent = ((now - was) / was) * 100;
    if (Math.abs(percent) < 1) return trans('no change');

    return `${percent > 0 ? '↑' : '↓'} ${
        Math.abs(percent) >= 1000
            ? `${(now / was).toFixed(0)}×`
            : `${Math.abs(percent).toFixed(0)}%`
    }`;
}

const figures = computed(() => {
    const all = totals.value;

    return [
        {
            label: trans('Lines'),
            value: all ? show(all.lines, 'count') : null,
            detail: all ? change(all.lines, before?.lines) : null,
            tip: trans('Compared with the same length of time before'),
        },
        {
            label: trans('Errors'),
            value: all ? show(all.error, 'count') : null,
            detail: all?.error
                ? trans(':share of lines', {
                      share: share(all.error, all.lines),
                  })
                : null,
            tone: all?.error ? 'text-status-down' : undefined,
        },
        {
            label: trans('Warnings'),
            value: all ? show(all.warn, 'count') : null,
            detail: all?.warn
                ? trans(':share of lines', {
                      share: share(all.warn, all.lines),
                  })
                : null,
        },
        busiest
            ? {
                  label: busiest.label,
                  value: busiest.name,
                  detail: trans(':share of lines', {
                      share: show(busiest.share * 100, 'percent'),
                  }),
              }
            : {
                  label: trans('Lines a minute'),
                  value:
                      all && chart
                          ? show(
                                all.lines /
                                    Math.max(
                                        1,
                                        (chart.to - (chart.at[0] ?? 0)) / 60,
                                    ),
                                'count',
                            )
                          : null,
                  detail: null,
              },
    ];
});
</script>

<template>
    <DashTray icon="file-fill" :title="title">
        <template v-if="picked" #meta>
            <button
                type="button"
                class="flex cursor-pointer items-center gap-1 rounded-[5px] text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                @click="emit('everything')"
            >
                <X class="size-3.5" />{{ $t('Show everything') }}
            </button>
        </template>
        <template #actions>
            <RangePicker
                :model-value="when"
                :days="days"
                all
                @update:model-value="emit('when', $event)"
                @back="emit('back')"
            />
            <button
                type="button"
                class="-mr-1 flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-[7px] text-fg-muted hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                :title="folded ? $t('Show the chart') : $t('Hide the chart')"
                :aria-label="
                    folded ? $t('Show the chart') : $t('Hide the chart')
                "
                :aria-expanded="!folded"
                @click="folded = !folded"
            >
                <ChevronDown
                    class="size-4 transition-transform duration-150 motion-reduce:transition-none"
                    :class="{ 'rotate-180': !folded }"
                    :stroke-width="1.8"
                />
            </button>
        </template>
        <div
            class="flex flex-col transition-opacity duration-150"
            :class="{ 'opacity-55': waiting && chart }"
            :aria-busy="waiting || !chart"
        >
            <dl class="grid grid-cols-2 gap-y-1 px-1 pt-1 pb-3 sm:grid-cols-4">
                <div
                    v-for="figure in figures"
                    :key="figure.label"
                    class="flex min-w-0 flex-col gap-0.5 px-3 pt-2.5"
                >
                    <dt class="truncate text-[12px]/4 text-fg-tertiary">
                        {{ figure.label }}
                    </dt>
                    <dd class="flex min-w-0 flex-wrap items-baseline gap-x-1.5">
                        <span
                            v-if="figure.value === null"
                            class="explore-ghost my-1 h-4 w-14 animate-pulse rounded-[4px] motion-reduce:animate-none"
                        />
                        <span
                            v-else
                            class="truncate text-[17px]/6 font-medium tracking-[-0.015em] tabular-nums"
                            :class="figure.tone ?? 'text-fg-primary'"
                            >{{ figure.value }}</span
                        >
                        <span
                            v-if="figure.detail"
                            class="shrink-0 text-[12px]/4 text-fg-tertiary tabular-nums"
                            :title="figure.tip"
                            >{{ figure.detail }}</span
                        >
                    </dd>
                </div>
            </dl>
            <div v-if="!folded" class="h-[128px] px-1.5 pb-1">
                <PlotChart
                    v-if="chart && series.length"
                    :at="chart.at"
                    :step="chart.step"
                    :to="chart.to"
                    :series="series"
                    unit="count"
                    kind="bars"
                    stacked
                    adds
                    zoomable
                    :label="$t('Lines over time, by level')"
                    @zoom="(from, to) => emit('zoom', from, to)"
                />
                <p
                    v-else-if="chart"
                    class="flex h-full items-center justify-center text-[13px]/5 text-fg-muted"
                >
                    {{ $t('No lines in this range.') }}
                </p>
                <div
                    v-else
                    class="explore-ghost mx-3 h-[108px] animate-pulse rounded-[7px] opacity-50 motion-reduce:animate-none"
                />
            </div>
            <p
                v-if="note && !folded"
                class="px-4 pb-3 text-[12px]/4 text-pretty text-fg-muted"
            >
                {{ note }}
            </p>
        </div>
    </DashTray>
</template>
