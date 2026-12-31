<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import BigNumber from '@/components/explore/BigNumber.vue';
import type {
    Answer,
    ChartKind,
    Limit,
    Series,
    SourceInfo,
    Unit,
} from '@/components/explore/explore';
import {
    figureName,
    leftOut,
    seriesOf,
    show,
} from '@/components/explore/explore';
import FiguresTable from '@/components/explore/FiguresTable.vue';
import HeatChart from '@/components/explore/HeatChart.vue';
import PlotChart from '@/components/explore/PlotChart.vue';
import TopList from '@/components/explore/TopList.vue';
import { useDark } from '@/components/explore/useDark';

/** An answer, drawn the way it was asked for. It fills whatever it's put in. */
const {
    answer,
    chart,
    source,
    limit = null,
    zoomable = true,
    legend = true,
    only = null,
    band = null,
    marks = [],
} = defineProps<{
    answer: Answer;
    chart: ChartKind;
    source: SourceInfo | undefined;
    limit?: Limit | null;
    zoomable?: boolean;
    legend?: boolean;
    /** Series not to draw, when the page keeps track of that itself. */
    only?: string[] | null;
    /** A stretch of time to pick out, and moments something happened at. */
    band?: { from: number; to: number } | null;
    marks?: { at: number; label: string }[];
}>();

const emit = defineEmits<{
    zoom: [from: number, to: number];
    pick: [names: (string | null)[]];
}>();

const dark = useDark();
const alone = ref<string | null>(null);

const kind = computed<ChartKind>(() =>
    answer.figures.some((one) => one.spread)
        ? 'heat'
        : chart === 'heat' ||
            (answer.by.length > 0 && chart === 'number') ||
            (answer.by.length === 0 && (chart === 'list' || chart === 'table'))
          ? 'line'
          : chart,
);
const series = computed(() => seriesOf(answer, dark.value));
const empty = computed(
    () =>
        (answer.by.length > 0 && answer.groups.length === 0) ||
        answer.totals.every((one) => one === null) ||
        (kind.value === 'heat' && !answer.groups.some((one) => one.values[0])),
);

watch(series, (now) => {
    if (!now.some((one) => one.key === alone.value)) alone.value = null;
});

const shown = computed(() =>
    series.value.filter(
        (one) =>
            (alone.value === null || one.key === alone.value) &&
            !only?.includes(one.key),
    ),
);

/** Figures in different units each get a chart of their own, one under the other: two scales on one chart can say anything. */
const plots = computed<
    { unit: Unit; series: Series[]; stacked: boolean; title: string }[]
>(() => {
    if (answer.by.length > 0) {
        const figure = answer.figures[0];

        return [
            {
                unit: figure.unit,
                series: shown.value,
                stacked: figure.adds,
                title: figureName(figure),
            },
        ];
    }
    const units = [...new Set(answer.figures.map((one) => one.unit))];

    return units
        .map((unit) => {
            const mine = answer.figures.filter((one) => one.unit === unit);

            return {
                unit,
                series: shown.value.filter((one) =>
                    mine.some((figure) => one.key === `figure:${figure.key}`),
                ),
                stacked: mine.every((one) => one.adds),
                title: mine.map(figureName).join(', '),
            };
        })
        .filter((one) => one.series.length > 0);
});
const missing = computed(() => leftOut(answer, series.value));
/** One line on its own needs no key, unless it's a group: the title doesn't say which. */
const keyed = computed(
    () =>
        legend &&
        (kind.value === 'line' ||
            kind.value === 'area' ||
            kind.value === 'bars') &&
        (series.value.length > 1 || answer.by.length > 0),
);

/** What each line ends at, or adds up to: the number people look for first. */
function said(one: Series): string {
    const at = answer.groups.findIndex(
        (group) =>
            `${answer.by.join('+')}:${group.names.join('\u001f')}` === one.key,
    );
    const figure = answer.figures.findIndex(
        (each) => `figure:${each.key}` === one.key,
    );

    return figure !== -1
        ? show(answer.totals[figure], answer.figures[figure].unit)
        : at !== -1
          ? show(answer.groups[at].values[0], answer.figures[0].unit)
          : '';
}
</script>

<template>
    <div
        v-if="empty"
        class="flex h-full min-h-16 items-center justify-center px-4 text-center text-[13px]/5 text-fg-muted"
    >
        {{ $t('Nothing in this time.') }}
    </div>
    <BigNumber v-else-if="kind === 'number'" :answer="answer" />
    <HeatChart v-else-if="kind === 'heat'" :answer="answer" />
    <TopList
        v-else-if="kind === 'list'"
        :answer="answer"
        :series="series"
        @pick="emit('pick', $event)"
    />
    <FiguresTable
        v-else-if="kind === 'table'"
        :answer="answer"
        :source="source"
        @pick="emit('pick', $event)"
    />
    <div v-else class="flex h-full min-h-0 flex-col gap-1">
        <div
            v-for="plot in plots"
            :key="plot.unit"
            class="flex min-h-0 flex-1 flex-col"
        >
            <PlotChart
                :at="answer.at"
                :step="answer.step"
                :to="answer.to"
                :series="plot.series"
                :unit="plot.unit"
                :kind="kind === 'bars' && !plot.stacked ? 'line' : kind"
                :stacked="plot.stacked && kind !== 'line'"
                :adds="plot.stacked"
                :limit="limit"
                :zoomable="zoomable"
                :label="plot.title"
                :band="band"
                :marks="marks"
                @zoom="(from, to) => emit('zoom', from, to)"
            />
        </div>
        <ul
            v-if="keyed"
            class="flex max-h-[46px] shrink-0 flex-wrap gap-x-3 gap-y-0.5 overflow-y-auto px-3 pb-0.5"
        >
            <li v-for="one in series" :key="one.key" class="min-w-0">
                <button
                    type="button"
                    class="flex max-w-full cursor-pointer items-center gap-1.5 rounded-[5px] text-[12px]/5 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :class="
                        alone !== null && alone !== one.key
                            ? 'text-fg-faint'
                            : 'text-fg-secondary'
                    "
                    :aria-pressed="alone === one.key"
                    :title="$t('Show only :name', { name: one.label })"
                    @click="alone = alone === one.key ? null : one.key"
                >
                    <span
                        class="h-[3px] w-2.5 shrink-0 rounded-full"
                        :style="{ backgroundColor: one.color }"
                    />
                    <span class="max-w-[190px] truncate">{{ one.label }}</span>
                    <span class="text-fg-muted tabular-nums">{{
                        said(one)
                    }}</span>
                </button>
            </li>
            <li v-if="missing > 0" class="text-[12px]/5 text-fg-muted">
                {{ $t('and :count more', { count: missing.toLocaleString() }) }}
            </li>
        </ul>
    </div>
</template>
