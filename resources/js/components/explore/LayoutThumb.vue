<script setup lang="ts">
import { computed } from 'vue';
import type { ChartKind } from '@/components/explore/explore';

/** A dashboard drawn small: where each chart sits and what kind it is. */
const { charts, rows = 9 } = defineProps<{
    charts: [ChartKind, number, number][];
    /** How far down it goes before it's cut off, or null for all of it. */
    rows?: number | null;
}>();

const ACROSS = 12;
const W = 10;
const H = 7;
const GAP = 2;

/** The same rule as the page itself: each goes in the first gap it fits. */
const boxes = computed(() => {
    const taken = new Set<string>();
    const free = (x: number, y: number, w: number, h: number): boolean => {
        for (let i = x; i < x + w; i++) {
            for (let n = y; n < y + h; n++) {
                if (taken.has(`${i}:${n}`)) return false;
            }
        }

        return true;
    };

    return charts.map(([kind, w, h]) => {
        let x = 0;
        let y = 0;
        while (!free(x, y, w, h)) {
            x++;
            if (x + w > ACROSS) {
                x = 0;
                y++;
            }
        }
        for (let i = x; i < x + w; i++) {
            for (let n = y; n < y + h; n++) taken.add(`${i}:${n}`);
        }

        return {
            kind,
            x: x * W,
            y: y * H,
            w: w * W - GAP,
            h: h * H - GAP,
        };
    });
});

const down = computed(
    () =>
        rows ??
        Math.max(
            1,
            ...boxes.value.map((box) => Math.round((box.y + box.h) / H)),
        ),
);

const WAVE = [0.62, 0.5, 0.56, 0.34, 0.42, 0.22, 0.3];

function wave(box: { x: number; y: number; w: number; h: number }): string {
    return WAVE.map((at, i) => {
        const x = box.x + 3 + ((box.w - 6) * i) / (WAVE.length - 1);

        return `${x.toFixed(1)},${(box.y + 2 + (box.h - 4) * at).toFixed(1)}`;
    }).join(' ');
}
</script>

<template>
    <svg
        :viewBox="`0 0 ${ACROSS * W - GAP} ${down * H - GAP}`"
        class="block overflow-hidden text-[#4c5ee6] dark:text-[#6f80f7]"
        aria-hidden="true"
    >
        <g v-for="(box, i) in boxes" :key="i">
            <rect
                :x="box.x"
                :y="box.y"
                :width="box.w"
                :height="box.h"
                rx="2"
                class="fill-(--dash-bg-well)"
            />
            <rect
                v-if="box.kind === 'number'"
                :x="box.x + 3"
                :y="box.y + box.h / 2 - 1.5"
                :width="Math.min(12, box.w - 6)"
                height="3"
                rx="1.5"
                fill="currentColor"
            />
            <template v-else-if="box.kind === 'line' || box.kind === 'area'">
                <polygon
                    v-if="box.kind === 'area'"
                    :points="`${box.x + 3},${box.y + box.h - 2} ${wave(box)} ${box.x + box.w - 3},${box.y + box.h - 2}`"
                    fill="currentColor"
                    opacity="0.25"
                />
                <polyline
                    :points="wave(box)"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.4"
                    stroke-linejoin="round"
                    stroke-linecap="round"
                />
            </template>
            <template v-else-if="box.kind === 'bars'">
                <rect
                    v-for="n in 9"
                    :key="n"
                    :x="box.x + 3 + ((box.w - 6) / 9) * (n - 1)"
                    :y="
                        box.y +
                        box.h -
                        2 -
                        (box.h - 5) * (0.35 + ((n * 7) % 5) / 8)
                    "
                    :width="(box.w - 6) / 9 - 1.2"
                    :height="(box.h - 5) * (0.35 + ((n * 7) % 5) / 8)"
                    rx="0.6"
                    fill="currentColor"
                />
            </template>
            <template v-else-if="box.kind === 'heat'">
                <rect
                    v-for="n in 40"
                    :key="n"
                    :x="box.x + 3 + ((box.w - 6) / 10) * ((n - 1) % 10)"
                    :y="
                        box.y + 2 + ((box.h - 4) / 4) * Math.floor((n - 1) / 10)
                    "
                    :width="(box.w - 6) / 10 - 0.8"
                    :height="(box.h - 4) / 4 - 0.8"
                    fill="currentColor"
                    :opacity="0.12 + ((n * 13) % 7) / 9"
                />
            </template>
            <template v-else>
                <rect
                    v-for="n in Math.max(1, Math.floor((box.h - 4) / 4.6))"
                    :key="n"
                    :x="box.x + 3"
                    :y="box.y + 3 + (n - 1) * 4.6"
                    :width="
                        box.kind === 'list'
                            ? (box.w - 6) / (1 + n * 0.32)
                            : box.w - 6
                    "
                    height="2"
                    rx="1"
                    fill="currentColor"
                    :opacity="box.kind === 'list' ? 1 : n === 1 ? 0.6 : 0.25"
                />
            </template>
        </g>
    </svg>
</template>
