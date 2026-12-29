<script setup lang="ts">
import serverosLoader from '@/components/dash/assets/serveros-loader.svg?raw';

// The brand guide's loader beside a line saying what's loading, for a box that's waiting on
// something slow, like the repositories coming from GitHub. The same symbol is the new dashboard's
// boot screen (resources/views/app.blade.php, #boot). It waits 300 ms so quick loads don't flash.

const { label } = defineProps<{ label: string }>();
</script>

<template>
    <div
        class="boot-loader flex items-center justify-center gap-2.5"
        role="status"
        aria-live="polite"
    >
        <span
            class="flex h-6 shrink-0 [&_svg]:h-full"
            aria-hidden="true"
            v-html="serverosLoader"
        />
        <p class="m-0 text-[13px]/5 text-fg-secondary">{{ label }}</p>
    </div>
</template>

<style scoped>
.boot-loader {
    animation: boot-loader-in 200ms ease-out 300ms both;
}

@keyframes boot-loader-in {
    from {
        opacity: 0;
    }
}
</style>
