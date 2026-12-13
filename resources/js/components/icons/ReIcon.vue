<script setup lang="ts">
import { computed } from 'vue';
import { reicons } from '@/components/icons/reicons';
import type { ReiconName } from '@/components/icons/reicons';

const { name, size = 18 } = defineProps<{
    name: ReiconName;
    size?: number;
}>();

const svg = computed(() => reicons[name] ?? '');
</script>

<template>
    <span
        class="inline-flex shrink-0 [&>svg]:size-full"
        :style="{ width: `${size}px`, height: `${size}px` }"
        aria-hidden="true"
        v-html="svg"
    />
</template>
