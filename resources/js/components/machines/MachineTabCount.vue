<script setup lang="ts">
import type { MachineTab } from '@/components/machines/machineTabs';

// The number beside a machine's tab. Waiting updates are in blue, so they stand out.
defineProps<{ tab: MachineTab }>();
</script>

<template>
    <span
        class="font-normal tabular-nums"
        :class="
            tab.key === 'system-updates' ? 'text-(--ds-blue)' : 'text-fg-muted'
        "
        :title="tab.hint"
        >{{ tab.count
        }}<span v-if="tab.hint" class="sr-only"> {{ tab.hint }}</span></span
    >
</template>
