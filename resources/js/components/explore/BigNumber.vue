<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, useTemplateRef } from 'vue';
import type { Answer } from '@/components/explore/explore';
import {
    DARK,
    LIGHT,
    meant,
    show,
    stillFilling,
} from '@/components/explore/explore';
import { useDark } from '@/components/explore/useDark';

/** One figure, how it moved since the same time before, and its shape. */
const { answer } = defineProps<{ answer: Answer }>();

const dark = useDark();
const plot = useTemplateRef<HTMLElement>('plot');
const { width, height } = useElementSize(plot);

const figure = computed(() => answer.figures[0]);
const value = computed(() => answer.totals[0]);
/** No failures is nothing to colour red. */
const color = computed(() =>
    value.value === 0
        ? 'var(--color-fg-faint)'
        : (dark.value ? DARK : LIGHT)[meant(`figure:${figure.value.key}`) ?? 0],
);

const change = computed(() => {
    const now = value.value;
    const was = answer.before?.[0];
    if (now === null || was === null || was === undefined || was === 0) {
        return null;
    }
    const percent = ((now - was) / Math.abs(was)) * 100;
    if (Math.abs(percent) < 1) return { text: trans('no change'), bad: false };
    const text =
        Math.abs(percent) >= 1000
            ? `${(now / was).toFixed(0)}×`
            : `${Math.abs(percent).toFixed(0)}%`;
    const worse =
        /error|not_found|duration/.test(figure.value.key) && percent > 5;

    return { text: `${percent > 0 ? '↑' : '↓'} ${text}`, bad: worse };
});

/** A handful of things over many points is a row of spikes: four points at a time shows when there were more. */
function gathered(points: (number | null)[]): (number | null)[] {
    const none = points.filter((one) => !one).length;
    if (points.length < 32 || none < points.length / 3) return points;
    const from = points.length % 4;

    return Array.from({ length: (points.length - from) / 4 }, (_, i) =>
        points
            .slice(from + i * 4, from + i * 4 + 4)
            .reduce<number>((all, one) => all + (one ?? 0), 0),
    );
}

const line = computed(() => {
    const all = answer.points?.[0] ?? [];
    const points = stillFilling(
        figure.value.unit,
        answer.to,
        answer.at.at(-1),
        answer.step,
        figure.value.adds,
    )
        ? all.slice(0, -1)
        : all;
    const shape = figure.value.adds ? gathered(points) : points;
    const known = shape.flatMap((one, i) => (one === null ? [] : [{ i, one }]));
    if (known.length < 3 || width.value < 30 || height.value < 12) {
        return null;
    }
    const numbers = known.map((each) => each.one);
    const top = Math.max(...numbers);
    const low = Math.min(0, ...numbers);
    const x = (i: number): string =>
        ((i / Math.max(1, shape.length - 1)) * width.value).toFixed(1);
    const y = (one: number): string =>
        (
            2 +
            (1 - (one - low) / Math.max(1e-9, top - low)) * (height.value - 3)
        ).toFixed(1);
    // A gap in steady readings is worth seeing. When most points have none,
    // breaking the line at each one leaves only crumbs.
    const broken = known.length > shape.length * (2 / 3);
    const path = known
        .map(({ i, one }, n) => {
            const on = n > 0 && (!broken || known[n - 1].i === i - 1);

            return `${on ? 'L' : 'M'}${x(i)} ${y(one)}`;
        })
        .join('');

    return {
        path,
        fill:
            !broken || known.length === shape.length
                ? `${path}L${x(known[known.length - 1].i)} ${height.value}L${x(known[0].i)} ${height.value}Z`
                : null,
    };
});
</script>

<template>
    <div class="flex h-full min-h-0 flex-col justify-between gap-1">
        <div class="flex min-w-0 flex-wrap items-baseline gap-x-2 px-3.5">
            <span
                class="text-[24px]/8 font-medium tracking-[-0.02em] text-fg-primary tabular-nums"
                >{{ show(value, figure.unit) }}</span
            >
            <span
                v-if="change"
                class="text-[12px]/4 tabular-nums"
                :class="change.bad ? 'text-status-down' : 'text-fg-tertiary'"
                :title="$t('Compared with the same length of time before')"
                >{{ change.text }}</span
            >
        </div>
        <div ref="plot" class="min-h-0 flex-1" aria-hidden="true">
            <svg
                v-if="line"
                :width="width"
                :height="height"
                class="block overflow-visible"
            >
                <path
                    v-if="line.fill"
                    :d="line.fill"
                    :fill="color"
                    opacity="0.1"
                />
                <path
                    :d="line.path"
                    fill="none"
                    :stroke="color"
                    stroke-width="1.5"
                    stroke-linejoin="round"
                />
            </svg>
        </div>
    </div>
</template>
