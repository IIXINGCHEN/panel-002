<script setup lang="ts">
import { computed } from 'vue';
import { filledIcons } from '@/components/icons/filledIcons';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { filledToReicon, reicons } from '@/components/icons/reicons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

const { name, size = 16 } = defineProps<{
    name: FilledIconName;
    size?: number;
}>();

const { isNew } = useDashboardDesign();

// The new dashboard draws the matching Reicon. Those sit in a padded 24px box, so they're
// scaled up a little to look the same size as the panel's own.
const reicon = computed(() => {
    const match = isNew.value ? filledToReicon[name] : undefined;

    return match ? reicons[match] : null;
});
const svg = computed(() => reicon.value ?? filledIcons[name] ?? '');
</script>

<template>
    <span
        class="inline-flex shrink-0 [&>svg]:size-full"
        :class="{ '[&>svg]:scale-[1.14]': reicon }"
        :style="{ width: `${size}px`, height: `${size}px` }"
        aria-hidden="true"
        v-html="svg"
    />
</template>
