<script setup lang="ts">
import { useTemplateRef } from 'vue';
import { useTableFit } from '@/lib/tableFit';
import { useTableLabels } from '@/lib/tableLabels';

defineSlots<{ head?: () => unknown; default?: () => unknown }>();

const table = useTemplateRef<HTMLTableElement>('table');
useTableLabels(table);
useTableFit(table);
</script>

<template>
    <div class="dash-table min-w-0 overflow-x-auto">
        <table
            ref="table"
            class="w-full min-w-max border-separate border-spacing-0 text-left font-ui"
        >
            <thead v-if="$slots.head">
                <tr>
                    <slot name="head" />
                </tr>
            </thead>
            <tbody>
                <slot />
            </tbody>
        </table>
    </div>
</template>
