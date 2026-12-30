<script setup lang="ts">
import { computed } from 'vue';
import { loadOf } from '@/components/machines/machineFormat';

// How the new dashboard draws a share of something: a row of blocks, blue until it runs high.
// Tables use the small one; the machine page stretches it across its cell.
const {
    percent,
    blocks = 8,
    quiet = false,
    wide = false,
} = defineProps<{
    percent: number;
    blocks?: number;
    quiet?: boolean;
    wide?: boolean;
}>();

const lit = computed(() =>
    percent <= 0
        ? 0
        : Math.max(1, Math.round((Math.min(100, percent) / 100) * blocks)),
);
const colour = computed(() =>
    quiet
        ? 'bg-[#a3b0e5] dark:bg-[#5f688f]'
        : {
              calm: 'bg-[#4c5ee6] dark:bg-[#a3b0e5]',
              busy: 'bg-[#f5a833]',
              high: 'bg-[#f0695a]',
          }[loadOf(percent)],
);
</script>

<template>
    <span
        class="flex shrink-0 gap-0.5"
        :class="{ 'w-full': wide }"
        aria-hidden="true"
    >
        <span
            v-for="n in blocks"
            :key="n"
            class="h-2 transition-colors duration-500 motion-reduce:transition-none"
            :class="[
                wide ? 'min-w-0 flex-1' : 'w-1',
                n <= lit ? colour : 'bg-[#dfe3f5] dark:bg-[#23253a]',
            ]"
        />
    </span>
</template>
