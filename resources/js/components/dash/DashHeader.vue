<script setup lang="ts">
import { registerDashShell } from '@/composables/useDashShell';
import type { DashCrumb } from '@/composables/useDashShell';
import type { Guide } from '@/lib/guides';

const props = defineProps<{
    crumbs?: DashCrumb[];
    noSidebar?: boolean;
    /** The guide to the open tab, in place of the page's own (see `pageGuides`). */
    guide?: Guide | null;
}>();

defineSlots<{ actions?: () => unknown; meta?: () => unknown }>();

registerDashShell(() => ({
    crumbs: props.crumbs ?? null,
    sidebar: props.noSidebar ? 'none' : undefined,
    guide: props.guide ?? null,
}));
</script>

<template>
    <Teleport v-if="$slots.meta" defer to="#dash-header-meta">
        <slot name="meta" />
    </Teleport>
    <Teleport v-if="$slots.actions" defer to="#dash-header-actions">
        <slot name="actions" />
    </Teleport>
</template>
