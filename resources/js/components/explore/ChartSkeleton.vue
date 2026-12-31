<script setup lang="ts">
import '@/components/explore/explore.css';
import type { ChartKind } from '@/components/explore/explore';

/** The shape of the chart that's on its way, so nothing moves when it's here. */
const { chart = 'line' } = defineProps<{ chart?: ChartKind }>();

const BARS = [
    34, 46, 40, 58, 66, 52, 71, 63, 48, 55, 74, 82, 68, 60, 77, 64, 50, 57, 69,
    44, 53, 61, 47, 38,
];
const ROWS = [92, 74, 61, 47, 38, 29, 22, 16, 11, 8];
</script>

<template>
    <div
        class="h-full min-h-0 overflow-hidden motion-safe:animate-pulse"
        aria-hidden="true"
    >
        <div
            v-if="chart === 'number'"
            class="flex h-full flex-col justify-center gap-2.5 px-3.5 pb-3"
        >
            <span class="explore-ghost h-6 w-28 max-w-full rounded-[6px]" />
            <span class="explore-ghost h-3 w-20 max-w-full rounded-[4px]" />
        </div>
        <div
            v-else-if="chart === 'list'"
            class="flex h-full flex-col gap-1.5 px-3.5 pt-1"
        >
            <span
                v-for="wide in ROWS"
                :key="wide"
                class="explore-ghost h-6 shrink-0 rounded-[5px]"
                :style="{ width: `${wide}%` }"
            />
        </div>
        <div
            v-else-if="chart === 'table'"
            class="flex h-full flex-col px-3.5 pt-1"
        >
            <span
                v-for="wide in ROWS"
                :key="wide"
                class="flex h-[34px] shrink-0 items-center justify-between gap-6 border-b-[0.5px] border-edge-row"
            >
                <span
                    class="explore-ghost h-3 rounded-[4px]"
                    :style="{ width: `${18 + wide * 0.3}%` }"
                />
                <span class="explore-ghost h-3 w-12 rounded-[4px]" />
            </span>
        </div>
        <div v-else class="relative h-full pr-2.5 pb-[22px] pl-[52px]">
            <div class="flex h-full flex-col justify-between pt-2.5">
                <span
                    v-for="n in 4"
                    :key="n"
                    class="relative h-px bg-(--dash-edge-row)"
                >
                    <span
                        class="explore-ghost absolute top-[-4px] -left-[34px] h-2 w-6 rounded-[3px]"
                    />
                </span>
            </div>
            <div
                v-if="chart === 'bars'"
                class="absolute inset-x-0 bottom-[22px] flex h-[calc(100%-32px)] items-end gap-1 pr-2.5 pl-[56px]"
            >
                <span
                    v-for="(tall, i) in BARS"
                    :key="i"
                    class="explore-ghost flex-1 rounded-t-[3px] opacity-50"
                    :style="{ height: `${tall}%` }"
                />
            </div>
            <svg
                v-else
                class="absolute bottom-[22px] left-[52px] h-[calc(100%-32px)] w-[calc(100%-62px)]"
                viewBox="0 0 200 60"
                preserveAspectRatio="none"
            >
                <path
                    d="M0 42C30 38 40 28 70 30S115 24 140 22 180 20 200 18V60H0Z"
                    class="explore-ghost-area"
                />
            </svg>
        </div>
    </div>
</template>
