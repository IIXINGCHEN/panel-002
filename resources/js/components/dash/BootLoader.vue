<script setup lang="ts">
import serverosMark from '@/components/dash/assets/serveros-mark.svg?raw';

// The new dashboard's boot screen (resources/views/app.blade.php, #boot) in small: the ServerOS mark,
// the row of pixels lighting up in the website's colours, and a line saying what's loading. For a
// box that's waiting on something slow, like the repositories coming from GitHub.

const { label, size = 'md' } = defineProps<{
    label: string;
    size?: 'sm' | 'md';
}>();

const colours = [
    '#ff7cc4',
    '#ff5fa8',
    '#e264e6',
    '#b072ff',
    '#8a82ff',
    '#5fa6ff',
    '#5cc8ff',
    '#5fa6ff',
];
</script>

<template>
    <div
        class="flex flex-col items-center justify-center text-fg-primary"
        :class="size === 'sm' ? 'gap-3' : 'gap-4'"
        role="status"
        aria-live="polite"
    >
        <span
            class="flex"
            :class="size === 'sm' ? 'h-[23px] w-5' : 'h-[30px] w-[26px]'"
            aria-hidden="true"
            v-html="serverosMark"
        />
        <span class="flex gap-[3px]" aria-hidden="true">
            <i
                v-for="(colour, index) in colours"
                :key="index"
                class="boot-loader-px"
                :class="size === 'sm' ? 'size-[5px]' : 'size-1.5'"
                :style="{
                    backgroundColor: colour,
                    animationDelay: `${index * 90}ms`,
                }"
            />
        </span>
        <p
            class="m-0 font-ui-mono text-[12px]/4 tracking-[0.01em] text-fg-muted"
        >
            {{ label }}
        </p>
    </div>
</template>

<style scoped>
.boot-loader-px {
    border-radius: 1.5px;
    opacity: 0.14;
    animation: boot-loader-px 1400ms ease-in-out infinite;
}

@keyframes boot-loader-px {
    0%,
    70%,
    100% {
        opacity: 0.14;
    }
    25%,
    45% {
        opacity: 1;
    }
}

@media (prefers-reduced-motion: reduce) {
    .boot-loader-px {
        animation: none;
        opacity: 0.7;
    }
}
</style>
