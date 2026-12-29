<script setup lang="ts">
import AppTile from '@/components/marketplace/AppTile.vue';

defineProps<{
    name: string;
    line: string;
    logo?: string | null;
    initials?: string | null;
    state?: { label: string; tone: string } | null;
}>();
</script>

<template>
    <span class="mb-4 flex w-full items-start justify-between gap-3">
        <AppTile :logo="logo" :initials="initials" :size="48" />
        <span v-if="state" class="text-[13px]/5" :class="state.tone">{{
            state.label
        }}</span>
    </span>
    <span class="w-full truncate text-[15px]/6 font-medium text-fg-primary">{{
        name
    }}</span>
    <span class="w-full text-[13px]/[19px] text-pretty text-fg-tertiary">{{
        line
    }}</span>
</template>
