<script setup lang="ts">
import { computed } from 'vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const { percent, bars = 22 } = defineProps<{
    percent: number;
    bars?: number;
}>();

const { isNew } = useDashboardDesign();

const lit = computed(() =>
    percent <= 0
        ? 0
        : Math.max(1, Math.round((Math.min(100, percent) / 100) * bars)),
);
</script>

<template>
    <span
        class="flex items-center gap-1"
        role="meter"
        :aria-valuenow="Math.round(percent)"
        aria-valuemin="0"
        aria-valuemax="100"
    >
        <span
            v-for="index in bars"
            :key="index"
            class="h-[22px] w-[5px] shrink-0 rounded-[2px]"
            :class="
                index <= lit
                    ? isNew
                        ? 'bg-[#4c5ee6] dark:bg-[#a3b0e5]'
                        : 'bg-linear-to-b from-[#8aa4ff] to-[#3d63ff] shadow-[0_0_6px_0_rgb(61_99_255/0.35)]'
                    : isNew
                      ? 'bg-[#dfe3f5] dark:bg-[#23253a]'
                      : 'bg-(color:--light-e6) dark:bg-(color:--dark-26)'
            "
        />
    </span>
</template>
