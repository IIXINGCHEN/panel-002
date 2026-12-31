<script setup lang="ts">
import type { Level } from '@/components/logs/lines';
import { levelName } from '@/components/logs/lines';

const { level } = defineProps<{ level: Level }>();

const LOOKS: Record<Level, string> = {
    error: 'text-status-down',
    warn: 'text-status-pending',
    info: 'text-fg-faint',
    debug: 'text-fg-faint',
};
</script>

<template>
    <span
        class="truncate font-ui text-[12px]/5"
        :class="[
            LOOKS[level],
            { 'font-medium': level !== 'info' && level !== 'debug' },
        ]"
        :title="levelName(level)"
        >{{ level === 'warn' ? $t('Warn') : levelName(level) }}</span
    >
</template>
