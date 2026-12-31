<script setup lang="ts">
import '@/components/explore/explore.css';
import { useElementSize } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, inject, ref, useId, useTemplateRef, watch } from 'vue';
import type { Limit, Series, Unit } from '@/components/explore/explore';
import {
    hoverKey,
    show,
    stillFilling,
    stretch,
    ticks,
    timeTicks,
} from '@/components/explore/explore';

const {
    at,
    step,
    to,
    series,
    unit,
    kind = 'line',
    stacked = false,
    adds = false,
    limit = null,
    zoomable = false,
    label = '',
    band = null,
    marks = [],
} = defineProps<{
    /** When each point starts, in unix seconds. */
    at: number[];
    step: number;
    /** When the last point ends: before its whole step is up, it's still filling. */
    to: number;
    series: Series[];
    unit: Unit;
    kind?: 'line' | 'area' | 'bars';
    stacked?: boolean;
    /** The figures add up, rather than being averages. */
    adds?: boolean;
    limit?: Limit | null;
    zoomable?: boolean;
    /** What the chart shows, for a screen reader. */
    label?: string;
    /** A stretch of time to pick out. */
    band?: { from: number; to: number } | null;
    /** Moments something happened at. */
    marks?: { at: number; label: string }[];
}>();

const emit = defineEmits<{ zoom: [from: number, to: number] }>();

const PAD = { top: 10, right: 10, bottom: 22 };
const ROWS = 10;

const box = useTemplateRef<HTMLElement>('box');
const { width, height } = useElementSize(box);
const clipId = useId();
const shared = inject(hoverKey, null);
const over = ref<number | null>(null);
const pull = ref<{ from: number; to: number } | null>(null);

const end = computed(() => (at.at(-1) ?? 0) + step);
const start = computed(() => at[0] ?? 0);

/** Bars, and areas that add up, sit on top of one another. */
const piles = computed(() => stacked && kind !== 'line' && series.length > 1);

const layers = computed(() => {
    const floor = at.map(() => 0);

    return series.map((one) => {
        const low = [...floor];
        const high = one.points.map((value, i) => {
            if (value === null) return null;
            if (!piles.value) return value;
            floor[i] += value;

            return floor[i];
        });

        return { ...one, low, high };
    });
});

const highest = computed(() => {
    let most = 0;
    for (const layer of layers.value) {
        for (const value of layer.high) {
            if (value !== null && value > most) most = value;
        }
    }

    return Math.max(most, limit?.value ?? 0);
});
const lowest = computed(() => {
    let least = 0;
    for (const layer of layers.value) {
        for (const value of layer.high) {
            if (value !== null && value < least) least = value;
        }
    }

    return Math.min(least, limit?.value ?? 0);
});

const plotHeight = computed(() =>
    Math.max(10, height.value - PAD.top - PAD.bottom),
);
const lines = computed(() => {
    const most = Math.max(2, Math.floor(plotHeight.value / 44));
    const up = ticks(
        unit === 'percent' && highest.value > 60 && highest.value <= 100
            ? 100
            : highest.value || (unit === 'percent' ? 1 : 0),
        unit,
        most,
    );
    if (lowest.value >= 0) return up.length > 1 ? up : [0, 1];
    const down = ticks(-lowest.value, unit, most)
        .slice(1)
        .map((value) => -value)
        .reverse();

    return [...down, ...up];
});
const top = computed(() => lines.value.at(-1) ?? 1);
const bottom = computed(() => lines.value[0] ?? 0);
/** Room for the longest label on the left. */
const left = computed(
    () =>
        Math.max(...lines.value.map((value) => show(value, unit).length)) *
            6.4 +
        18,
);
const plotWidth = computed(() =>
    Math.max(10, width.value - left.value - PAD.right),
);

const x = (when: number): number =>
    left.value +
    ((when - start.value) / Math.max(1, end.value - start.value)) *
        plotWidth.value;
const y = (value: number): number =>
    PAD.top +
    (1 - (value - bottom.value) / Math.max(1e-9, top.value - bottom.value)) *
        plotHeight.value;
/** A line's point is drawn in the middle of the time it covers. */
const mid = (i: number): number => x(at[i] + step / 2);
const r = (n: number): string => n.toFixed(1);

const xTicks = computed(() =>
    timeTicks(start.value, end.value, plotWidth.value).filter(
        (one) => x(one.at) > left.value + 12 && x(one.at) < width.value - 22,
    ),
);

/** The newest point has only had part of its time: a line leaves it out, and a bar is faded. */
const filling = computed(
    () =>
        stillFilling(unit, to, at.at(-1), step, adds) ||
        (kind === 'bars' && to < end.value - 1),
);

/** Runs of points with nothing missing between them. */
function runs(values: (number | null)[], upto: number): number[][] {
    const list: number[][] = [];
    let run: number[] = [];
    for (let i = 0; i < upto; i++) {
        if (values[i] === null || values[i] === undefined) {
            if (run.length) list.push(run);
            run = [];
        } else run.push(i);
    }
    if (run.length) list.push(run);

    return list;
}

const paths = computed(() => {
    if (kind === 'bars') return [];
    const last = at.length - 1;

    return layers.value.map((layer) => {
        const whole = runs(layer.high, filling.value ? last : at.length);
        const point = (i: number): string =>
            `${r(mid(i))} ${r(y(layer.high[i] ?? 0))}`;
        const solid = whole
            .filter((run) => run.length > 1)
            .map((run) => `M${run.map(point).join('L')}`)
            .join('');
        const fill =
            kind === 'area' && (piles.value || series.length === 1)
                ? runs(layer.high, filling.value ? last : at.length)
                      .filter((run) => run.length > 1)
                      .map(
                          (run) =>
                              `M${run.map(point).join('L')}L${[...run]
                                  .reverse()
                                  .map(
                                      (i) =>
                                          `${r(mid(i))} ${r(y(piles.value ? layer.low[i] : 0))}`,
                                  )
                                  .join('L')}Z`,
                      )
                      .join('')
                : '';
        // One reading on its own has no line to be on.
        const alone = whole
            .filter((run) => run.length === 1)
            .map(([i]) => ({ x: mid(i), y: y(layer.high[i] ?? 0) }));

        return { ...layer, solid, fill, alone };
    });
});

/** All the bars of a colour are one shape, and the one still filling is another. */
const bars = computed(() => {
    if (kind !== 'bars') return [];
    const slot = plotWidth.value / Math.max(1, at.length);
    const wide = Math.min(24, Math.max(1, slot - (slot > 5 ? 2 : 0.6)));
    const round = Math.min(3, wide / 3);
    const shapes = new Map<
        string,
        { key: string; color: string; dim: boolean; d: string }
    >();

    at.forEach((when, i) => {
        const found = layers.value.filter(
            (layer) => layer.high[i] !== null && layer.high[i] !== layer.low[i],
        );
        const dim = filling.value && i === at.length - 1;
        const x0 = x(when) + (slot - wide) / 2;
        found.forEach((layer, n) => {
            const y1 = y(layer.high[i] ?? 0);
            const y0 = y(layer.low[i]);
            // A sliver of the surface between two colours, when there's room for it.
            const tall = Math.max(1, y0 - y1 - (n > 0 && y0 - y1 > 3 ? 1 : 0));
            const c = n === found.length - 1 ? Math.min(round, tall) : 0;
            const key = `${layer.key}:${dim}`;
            const shape = shapes.get(key) ?? {
                key,
                color: layer.color,
                dim,
                d: '',
            };
            shape.d += `M${r(x0)} ${r(y1 + tall)}V${r(y1 + c)}Q${r(x0)} ${r(y1)} ${r(x0 + c)} ${r(y1)}H${r(x0 + wide - c)}Q${r(x0 + wide)} ${r(y1)} ${r(x0 + wide)} ${r(y1 + c)}V${r(y1 + tall)}Z`;
            shapes.set(key, shape);
        });
    });

    return [...shapes.values()];
});

/** The limit's name goes on whichever end has more room: over a line, it would hide the one that's past it. */
const named = computed(() => {
    if (!limit) return null;
    const above = limit.side === 'above';
    const line = y(limit.value);
    const middle = line + (above ? -9 : 9);
    const room = (from: number, to: number): number => {
        let least = Infinity;
        for (const layer of layers.value) {
            layer.high.forEach((value, i) => {
                if (value === null || mid(i) < from || mid(i) > to) return;
                const off = y(value) - middle;
                least = Math.min(
                    least,
                    kind === 'bars' ? Math.max(0, off) : Math.abs(off),
                );
            });
        }

        return least;
    };
    const right = left.value + plotWidth.value;
    const first = room(left.value, left.value + 96) > room(right - 96, right);

    return {
        x: first ? left.value + 4 : right,
        y: line + (above ? -5 : 13),
        anchor: first ? ('start' as const) : ('end' as const),
    };
});

const indexAt = (when: number): number | null => {
    const i = Math.floor((when - start.value) / step);

    return i >= 0 && i < at.length ? i : null;
};
/** Another chart is under the pointer: this one marks the same time. */
const elsewhere = computed(() =>
    over.value === null && shared?.value != null ? indexAt(shared.value) : null,
);
// Fewer points came in while it was pointed at.
watch(
    () => at.length,
    (count) => {
        if (over.value !== null && over.value >= count) over.value = null;
    },
);

const tip = computed(() => {
    const i = over.value;
    if (i === null || pull.value) return null;
    const rows = series
        .map((one) => ({
            key: one.key,
            label: one.label,
            color: one.color,
            value: one.points[i] ?? null,
        }))
        .filter((one) => one.value !== null)
        .sort((a, b) => (b.value ?? 0) - (a.value ?? 0));
    const center =
        kind === 'bars' ? x(at[i]) + plotWidth.value / at.length / 2 : mid(i);

    return {
        when: stretch(at[i], step),
        still: filling.value && i === at.length - 1,
        rows: rows.slice(0, ROWS),
        more: Math.max(0, rows.length - ROWS),
        sum:
            stacked && rows.length > 1
                ? rows.reduce((all, one) => all + (one.value ?? 0), 0)
                : null,
        at:
            center > width.value * 0.58
                ? `translate(calc(${r(center - 12)}px - 100%), 6px)`
                : `translate(${r(center + 12)}px, 6px)`,
    };
});

const dots = computed(() => {
    const i = over.value ?? elsewhere.value;
    if (i === null || kind === 'bars') return [];

    return layers.value
        .filter((layer) => layer.high[i] != null)
        .map((layer) => ({
            key: layer.key,
            color: layer.color,
            x: mid(i),
            y: y(layer.high[i] ?? 0),
        }));
});
const marker = computed(() => {
    const i = over.value ?? elsewhere.value;

    return i === null ? null : mid(i);
});

function whenAt(event: PointerEvent): number {
    const from = box.value?.getBoundingClientRect().left ?? 0;
    const share = (event.clientX - from - left.value) / plotWidth.value;

    return (
        start.value +
        Math.max(0, Math.min(0.99999, share)) * (end.value - start.value)
    );
}

function move(event: PointerEvent): void {
    const when = whenAt(event);
    over.value = indexAt(when);
    if (shared) {
        // The middle of the point, so the other charts only move when this one does.
        shared.value = over.value === null ? when : at[over.value] + step / 2;
    }
    if (pull.value) pull.value = { ...pull.value, to: when };
}

function leave(): void {
    if (pull.value) return;
    over.value = null;
    if (shared) shared.value = null;
}

function press(event: PointerEvent): void {
    if (!zoomable || event.button !== 0 || event.pointerType === 'touch')
        return;
    const when = whenAt(event);
    pull.value = { from: when, to: when };
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function release(): void {
    const was = pull.value;
    pull.value = null;
    if (!was) return;
    const from = Math.min(was.from, was.to);
    const upto = Math.max(was.from, was.to);
    // Less than two points is a click that slipped.
    if (upto - from >= step * 1.5) {
        leave();
        emit(
            'zoom',
            Math.floor((from - start.value) / step) * step + start.value,
            Math.ceil((upto - start.value) / step) * step + start.value,
        );
    }
}

const pulled = computed(() => {
    if (!pull.value) return null;
    const a = x(Math.min(pull.value.from, pull.value.to));
    const b = x(Math.max(pull.value.from, pull.value.to));

    return { x: a, width: b - a };
});

const picked = computed(() => {
    if (!band || band.to <= start.value || band.from >= end.value) return null;
    const from = x(Math.max(band.from, start.value));

    return { x: from, width: x(Math.min(band.to, end.value)) - from };
});
const flags = computed(() =>
    marks
        .filter((one) => one.at > start.value && one.at < end.value)
        .map((one) => ({
            ...one,
            x: x(one.at),
            // Its name goes on the side away from what it's before.
            first: x(one.at) > left.value + 64,
        })),
);

const said = computed(() =>
    trans(':label, :from to :to', {
        label: label || series.map((one) => one.label).join(', '),
        from: stretch(start.value, step),
        to: stretch(at.at(-1) ?? 0, step),
    }),
);
</script>

<template>
    <div
        ref="box"
        class="relative h-full min-h-0 w-full min-w-0 touch-pan-y select-none"
        :class="zoomable ? 'cursor-crosshair' : ''"
        role="img"
        :aria-label="said"
        @pointermove="move"
        @pointerleave="leave"
        @pointerdown="press"
        @pointerup="release"
        @pointercancel="pull = null"
    >
        <svg
            v-if="width > 40 && height > 30"
            :width="width"
            :height="height"
            class="block overflow-visible"
            aria-hidden="true"
        >
            <defs>
                <clipPath :id="clipId">
                    <rect
                        :x="left"
                        :y="0"
                        :width="plotWidth"
                        :height="PAD.top + plotHeight + 1"
                    />
                </clipPath>
            </defs>
            <!-- What the pointer changes comes after this, so moving it draws none of this again. -->
            <g
                v-memo="[
                    lines,
                    xTicks,
                    picked,
                    flags,
                    bars,
                    paths,
                    limit,
                    named,
                    width,
                    height,
                ]"
            >
                <template v-for="value in lines" :key="value">
                    <line
                        :x1="left"
                        :x2="left + plotWidth"
                        :y1="y(value)"
                        :y2="y(value)"
                        class="explore-grid"
                        :class="{ 'explore-grid--floor': value === 0 }"
                    />
                    <text
                        :x="left - 8"
                        :y="y(value) + 3.5"
                        text-anchor="end"
                        class="explore-tick"
                    >
                        {{ show(value, unit) }}
                    </text>
                </template>
                <text
                    v-for="one in xTicks"
                    :key="one.at"
                    :x="x(one.at)"
                    :y="height - 5"
                    text-anchor="middle"
                    class="explore-tick"
                >
                    {{ one.label }}
                </text>

                <rect
                    v-if="picked"
                    :x="picked.x"
                    :y="PAD.top"
                    :width="picked.width"
                    :height="plotHeight"
                    class="explore-band"
                />
                <g v-for="flag in flags" :key="flag.at">
                    <line
                        :x1="flag.x"
                        :x2="flag.x"
                        :y1="PAD.top"
                        :y2="PAD.top + plotHeight"
                        class="explore-flag"
                    />
                    <text
                        :x="flag.first ? flag.x - 5 : flag.x + 5"
                        :y="PAD.top + 9"
                        :text-anchor="flag.first ? 'end' : 'start'"
                        class="explore-flag-text"
                    >
                        {{ flag.label }}
                    </text>
                </g>

                <g :clip-path="`url(#${clipId})`">
                    <path
                        v-for="bar in bars"
                        :key="bar.key"
                        :d="bar.d"
                        :fill="bar.color"
                        :opacity="bar.dim ? 0.5 : 1"
                    />
                    <template v-for="path in paths" :key="path.key">
                        <path
                            v-if="path.fill"
                            :d="path.fill"
                            :fill="path.color"
                            :opacity="piles ? 0.28 : 0.12"
                        />
                    </template>
                    <template v-for="path in paths" :key="path.key">
                        <path
                            :d="path.solid"
                            :stroke="path.color"
                            class="explore-line"
                            :stroke-width="piles ? 1.5 : 2"
                        />
                        <circle
                            v-for="(dot, i) in path.alone"
                            :key="i"
                            :cx="dot.x"
                            :cy="dot.y"
                            r="2"
                            :fill="path.color"
                        />
                    </template>
                </g>

                <g v-if="limit && named">
                    <line
                        :x1="left"
                        :x2="left + plotWidth"
                        :y1="y(limit.value)"
                        :y2="y(limit.value)"
                        class="explore-limit"
                    />
                    <text
                        :x="named.x"
                        :y="named.y"
                        :text-anchor="named.anchor"
                        class="explore-limit-text"
                    >
                        {{
                            $t('Limit :value', {
                                value: show(limit.value, unit),
                            })
                        }}
                    </text>
                </g>
            </g>

            <line
                v-if="marker !== null && !pull"
                :y1="PAD.top"
                :y2="PAD.top + plotHeight"
                :transform="`translate(${r(marker)} 0)`"
                class="explore-cross"
            />

            <circle
                v-for="(dot, i) in dots"
                :key="i"
                :transform="`translate(${r(dot.x)} ${r(dot.y)})`"
                r="4"
                :fill="dot.color"
                class="explore-dot"
            />

            <rect
                v-if="pulled"
                :x="pulled.x"
                :y="PAD.top"
                :width="pulled.width"
                :height="plotHeight"
                class="explore-pull"
            />
        </svg>

        <div v-if="tip" class="explore-tip" :style="{ transform: tip.at }">
            <p class="text-fg-tertiary">
                {{ tip.when
                }}<template v-if="tip.still">{{
                    ' ' + $t('(so far)')
                }}</template>
            </p>
            <p v-if="!tip.rows.length" class="text-fg-muted">
                {{ $t('Nothing here') }}
            </p>
            <p
                v-for="(row, i) in tip.rows"
                :key="i"
                class="flex items-center gap-2"
            >
                <span
                    class="h-[3px] w-2.5 shrink-0 rounded-full"
                    :style="{ backgroundColor: row.color }"
                />
                <span class="min-w-0 flex-1 truncate text-fg-secondary">{{
                    row.label
                }}</span>
                <span class="font-medium text-fg-primary tabular-nums">{{
                    show(row.value, unit)
                }}</span>
            </p>
            <p v-if="tip.more" class="text-fg-muted">
                {{ $t('and :count more', { count: String(tip.more) }) }}
            </p>
            <p
                v-if="tip.sum !== null"
                class="mt-0.5 flex items-center gap-2 border-t-[0.5px] border-edge-row pt-1"
            >
                <span class="flex-1 text-fg-tertiary">{{ $t('Total') }}</span>
                <span class="font-medium text-fg-primary tabular-nums">{{
                    show(tip.sum, unit)
                }}</span>
            </p>
        </div>
    </div>
</template>
