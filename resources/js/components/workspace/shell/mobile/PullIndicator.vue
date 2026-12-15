<script setup lang="ts">
import { computed } from 'vue';
import { PULL_THRESHOLD } from '@/components/workspace/shell/mobile/usePullToRefresh';

// The spinner above the page while it's pulled down: it winds up as you pull, turns solid at the
// point where letting go reloads, and spins while the page reloads.

const { distance, refreshing } = defineProps<{
    distance: number;
    refreshing: boolean;
}>();

const progress = computed(() => Math.min(1, distance / PULL_THRESHOLD));
// The arc grows to three quarters of the ring as you reach the line.
const arc = computed(() => (refreshing ? 0.28 : progress.value * 0.75) * 56.55);
</script>

<template>
    <div
        class="pointer-events-none absolute inset-x-0 top-0 z-30 flex justify-center overflow-hidden"
        :style="{ height: `${distance}px` }"
    >
        <span
            v-if="distance > 0 || refreshing"
            class="mt-auto mb-3 flex size-7 items-center justify-center rounded-full bg-surface-main text-fg-secondary shadow-[0_1px_3px_rgb(16_18_40/0.12)] ring-[0.5px] ring-edge-panel"
            :style="{ opacity: refreshing ? 1 : 0.35 + progress * 0.65 }"
            aria-hidden="true"
        >
            <svg
                class="size-4"
                :class="{ 'animate-spin': refreshing }"
                :style="
                    refreshing
                        ? undefined
                        : { transform: `rotate(${progress * 270 - 90}deg)` }
                "
                viewBox="0 0 22 22"
                fill="none"
                stroke="currentColor"
                stroke-width="2.2"
                stroke-linecap="round"
            >
                <circle cx="11" cy="11" r="9" stroke-opacity="0.16" />
                <circle
                    cx="11"
                    cy="11"
                    r="9"
                    :stroke-dasharray="`${arc} 56.55`"
                />
            </svg>
        </span>
        <span class="sr-only" role="status">{{
            refreshing ? $t('Refreshing') : ''
        }}</span>
    </div>
</template>
