<script setup lang="ts">
/** Eight dots in a square, lit one after another while something runs. */
const { state } = defineProps<{ state: 'waiting' | 'running' | 'done' }>();

// Clockwise from the top left, in a 14px box.
const dots = [
    [1, 1],
    [5.5, 1],
    [10, 1],
    [10, 5.5],
    [10, 10],
    [5.5, 10],
    [1, 10],
    [1, 5.5],
];
</script>

<template>
    <span
        class="relative inline-flex size-4 shrink-0 items-center justify-center"
        aria-hidden="true"
    >
        <svg
            viewBox="0 0 14 14"
            class="size-3.5 transition-opacity duration-300"
            :class="[
                state === 'waiting' ? 'text-fg-muted' : 'text-[#4c5ee6]',
                { 'opacity-0': state === 'done' },
            ]"
        >
            <rect
                v-for="([x, y], index) in dots"
                :key="index"
                :x="x"
                :y="y"
                width="3"
                height="3"
                rx="0.6"
                fill="currentColor"
                :class="state === 'waiting' ? 'opacity-35' : 'dot-run'"
                :style="{ animationDelay: `${index * 0.12 - 0.96}s` }"
            />
        </svg>
        <svg
            viewBox="0 0 16 16"
            fill="none"
            class="absolute inset-0 text-(--dash-live)"
        >
            <path
                d="M3.5 8.5 6.6 11.5 12.5 4.8"
                stroke="currentColor"
                stroke-width="1.8"
                stroke-linecap="round"
                stroke-linejoin="round"
                pathLength="1"
                class="tick"
                :class="{ 'tick-in': state === 'done' }"
            />
        </svg>
    </span>
</template>

<style scoped>
.dot-run {
    animation: dot-run 0.96s linear infinite;
}
@keyframes dot-run {
    0% {
        opacity: 1;
    }
    70%,
    100% {
        opacity: 0.18;
    }
}
.tick {
    stroke-dasharray: 1;
    stroke-dashoffset: 1;
    opacity: 0;
}
.tick-in {
    opacity: 1;
    stroke-dashoffset: 0;
    transition: stroke-dashoffset 0.35s cubic-bezier(0.22, 1, 0.36, 1) 0.12s;
}
@media (prefers-reduced-motion: reduce) {
    .dot-run {
        animation: none;
    }
    .tick-in {
        transition: none;
    }
}
</style>
