<script setup lang="ts">
import '@/components/explore/explore.css';
import { useElementSize } from '@vueuse/core';
import { computed, inject, ref, useTemplateRef } from 'vue';
import type { Answer } from '@/components/explore/explore';
import {
    hoverKey,
    show,
    stretch,
    timeTicks,
} from '@/components/explore/explore';

/** How a length of time is spread: a row for each step of it, darker where more fell in. */
const { answer } = defineProps<{ answer: Answer }>();

const LEFT = 62;
const BOTTOM = 22;
const GAP = 1;

const box = useTemplateRef<HTMLElement>('box');
const { width, height } = useElementSize(box);
const shared = inject(hoverKey, null);
const over = ref<{ row: number; column: number } | null>(null);

const r = (n: number): string => n.toFixed(1);

/** Only the steps something fell in, so a fast app isn't one thin line at the bottom. */
const rows = computed(() => {
    const used = answer.groups.map((group) => (group.values[0] ?? 0) > 0);
    const first = used.indexOf(true);
    const last = used.lastIndexOf(true);
    if (first === -1) return [];

    return answer.groups
        .map((group, i) => {
            const above = i === 0 ? null : answer.groups[i - 1].names[0];
            const upto = group.names[0];

            return {
                from: above === null ? 0 : Number(above),
                to: upto === '+' || upto === null ? null : Number(upto),
                points: group.points[0] ?? [],
            };
        })
        .slice(Math.max(0, first - 1), last + 2)
        .reverse();
});
const most = computed(() =>
    Math.max(
        1,
        ...rows.value.flatMap((row) => row.points.map((value) => value ?? 0)),
    ),
);
const cellWidth = computed(
    () => Math.max(1, width.value - LEFT - 10) / Math.max(1, answer.at.length),
);
const cellHeight = computed(
    () =>
        Math.max(1, height.value - BOTTOM - 6) / Math.max(1, rows.value.length),
);

const SHADES = 14;

/** All the cells of a shade are one shape. */
const shades = computed(() => {
    const wide = Math.max(0.8, cellWidth.value - GAP);
    const tall = Math.max(1, cellHeight.value - GAP);
    const c = cellWidth.value > 6 ? Math.min(1.5, tall / 2) : 0;
    const shapes: string[] = Array.from({ length: SHADES + 1 }, () => '');
    rows.value.forEach((row, y) =>
        row.points.forEach((value, x) => {
            if (!value) return;
            // By square root, or one busy step hides all the slow ones.
            const shade = Math.ceil(Math.sqrt(value / most.value) * SHADES);
            const x0 = r(LEFT + x * cellWidth.value);
            const y0 = r(6 + y * cellHeight.value);
            shapes[shade] += c
                ? `M${x0} ${y0}m${c} 0h${r(wide - 2 * c)}q${c} 0 ${c} ${c}v${r(tall - 2 * c)}q0 ${c} ${-c} ${c}h${r(2 * c - wide)}q${-c} 0 ${-c} ${-c}v${r(2 * c - tall)}q0 ${-c} ${c} ${-c}z`
                : `M${x0} ${y0}h${r(wide)}v${r(tall)}h${r(-wide)}z`;
        }),
    );

    return shapes
        .map((d, shade) => ({ d, strength: 0.14 + (0.86 * shade) / SHADES }))
        .filter((one) => one.d !== '');
});

function rowName(row: { from: number; to: number | null }): string {
    return row.to === null ? `> ${show(row.from, 'ms')}` : show(row.to, 'ms');
}

const xTicks = computed(() => {
    const from = answer.at[0] ?? 0;
    const to = (answer.at.at(-1) ?? 0) + answer.step;

    return timeTicks(from, to, width.value - LEFT)
        .map((one) => ({
            ...one,
            x:
                LEFT +
                ((one.at - from) / Math.max(1, to - from)) *
                    (width.value - LEFT - 10),
        }))
        .filter((one) => one.x > LEFT + 12 && one.x < width.value - 22);
});

function move(event: PointerEvent): void {
    const from = box.value?.getBoundingClientRect();
    if (!from) return;
    const column = Math.floor(
        (event.clientX - from.left - LEFT) / cellWidth.value,
    );
    const row = Math.floor((event.clientY - from.top - 6) / cellHeight.value);
    const inside =
        column >= 0 &&
        column < answer.at.length &&
        row >= 0 &&
        row < rows.value.length;
    if (!inside) over.value = null;
    else if (over.value?.row !== row || over.value.column !== column) {
        over.value = { row, column };
    }
    if (shared) {
        shared.value = inside ? answer.at[column] + answer.step / 2 : null;
    }
}

function leave(): void {
    over.value = null;
    if (shared) shared.value = null;
}

const elsewhere = computed(() => {
    if (over.value || shared?.value == null) return null;
    const i = Math.floor((shared.value - (answer.at[0] ?? 0)) / answer.step);

    return i >= 0 && i < answer.at.length
        ? LEFT + (i + 0.5) * cellWidth.value
        : null;
});

const tip = computed(() => {
    if (!over.value) return null;
    const { row, column } = over.value;
    const one = rows.value[row];
    if (!one) return null;
    const all = rows.value.reduce(
        (sum, each) => sum + (each.points[column] ?? 0),
        0,
    );
    const count = one.points[column] ?? 0;
    const middle = LEFT + (column + 0.5) * cellWidth.value;

    return {
        when: stretch(answer.at[column], answer.step),
        span:
            one.to === null
                ? `> ${show(one.from, 'ms')}`
                : `${show(one.from, 'ms')} – ${show(one.to, 'ms')}`,
        count: show(count, 'count'),
        share: all ? show((count / all) * 100, 'percent') : null,
        at:
            middle > width.value * 0.58
                ? `translate(calc(${r(middle - 12)}px - 100%), 6px)`
                : `translate(${r(middle + 12)}px, 6px)`,
    };
});
</script>

<template>
    <div
        ref="box"
        class="relative h-full min-h-0 w-full min-w-0 touch-pan-y"
        role="img"
        :aria-label="$t('How many took how long, over time')"
        @pointermove="move"
        @pointerleave="leave"
    >
        <svg
            v-if="width > 80 && height > 30"
            :width="width"
            :height="height"
            class="block"
            aria-hidden="true"
        >
            <g v-memo="[rows, shades, xTicks, width, height]">
                <template v-for="(row, i) in rows" :key="i">
                    <text
                        v-if="cellHeight >= 13 || i % 2 === 0"
                        :x="LEFT - 8"
                        :y="6 + i * cellHeight + cellHeight / 2 + 3.5"
                        text-anchor="end"
                        class="explore-tick"
                    >
                        {{ rowName(row) }}
                    </text>
                </template>
                <path
                    v-for="(shade, i) in shades"
                    :key="i"
                    :d="shade.d"
                    class="explore-heat"
                    :opacity="shade.strength"
                />
                <text
                    v-for="one in xTicks"
                    :key="one.at"
                    :x="one.x"
                    :y="height - 5"
                    text-anchor="middle"
                    class="explore-tick"
                >
                    {{ one.label }}
                </text>
            </g>
            <line
                v-if="elsewhere !== null"
                y1="6"
                :y2="height - BOTTOM"
                :transform="`translate(${r(elsewhere)} 0)`"
                class="explore-cross"
            />
            <rect
                v-if="over"
                :x="LEFT + over.column * cellWidth - 0.5"
                :y="6 + over.row * cellHeight - 0.5"
                :width="cellWidth"
                :height="cellHeight"
                rx="2"
                class="explore-heat-over"
            />
        </svg>
        <div v-if="tip" class="explore-tip" :style="{ transform: tip.at }">
            <p class="text-fg-tertiary">{{ tip.when }}</p>
            <p class="flex items-center gap-3">
                <span class="flex-1 text-fg-secondary">{{ tip.span }}</span>
                <span class="font-medium text-fg-primary tabular-nums">{{
                    tip.count
                }}</span>
            </p>
            <p v-if="tip.share" class="text-fg-tertiary">
                {{ $t(':share of what ran then', { share: tip.share }) }}
            </p>
        </div>
    </div>
</template>
