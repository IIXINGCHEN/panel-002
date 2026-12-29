<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { workspaceIcons } from '@/lib/workspaceTile';

// A workspace's picture: its own logo, or one of our brand icons until it has one. Fills the tile around it.
const { workspace } = defineProps<{
    workspace: { id: number; logoUrl: string | null };
}>();

const page = usePage();
const icon = computed(
    () =>
        workspaceIcons([
            ...(page.props.workspaces ?? []).map(({ id }) => id),
            workspace.id,
        ]).get(workspace.id) ?? 'server',
);
</script>

<template>
    <img
        v-if="workspace.logoUrl"
        :src="workspace.logoUrl"
        alt=""
        class="size-full object-cover"
    />
    <!-- The drawings have room around them for a round picture; a small square tile needs less. -->
    <img
        v-else
        :src="`/images/avatars/${icon}.png`"
        alt=""
        class="size-full scale-[1.22] object-cover"
        draggable="false"
    />
</template>
