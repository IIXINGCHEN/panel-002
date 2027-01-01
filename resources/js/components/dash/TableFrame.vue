<script setup lang="ts">
import { onMounted, shallowRef, useTemplateRef } from 'vue';
import { useTableFit } from '@/lib/tableFit';
import { useTableLabels } from '@/lib/tableLabels';

/** Gives a table drawn by hand, inside a card, the same rows on a phone as DashTable. */
defineSlots<{ default?: () => unknown }>();

const frame = useTemplateRef<HTMLElement>('frame');
const table = shallowRef<HTMLTableElement | null>(null);
onMounted(
    () => (table.value = frame.value?.querySelector(':scope > table') ?? null),
);

useTableLabels(table);
useTableFit(table);
</script>

<template>
    <div ref="frame" class="dash-table dash-table-bare overflow-x-auto">
        <slot />
    </div>
</template>
