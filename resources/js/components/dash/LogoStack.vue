<script setup lang="ts">
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import IconTip from '@/components/workspace/IconTip.vue';

// `names` pick the logos. `titles`, in the same order, are what each one is (a service's own name),
// shown on hover; without them a logo's hover is its brand's name.
const {
    names,
    titles = null,
    max = 3,
} = defineProps<{
    names: (string | null | undefined)[];
    titles?: (string | null | undefined)[] | null;
    max?: number;
}>();

const shown = computed(() =>
    names
        .map((name, index) => ({ name, title: titles?.[index] ?? null }))
        .filter((logo): logo is { name: string; title: string | null } =>
            Boolean(logo.name),
        )
        .slice(0, max),
);

const circle =
    'flex size-[22px] shrink-0 items-center justify-center overflow-clip rounded-full border-[1.5px] border-surface-main bg-[#f0f0f0] not-last:-mr-1.5 dark:bg-[#1f1f1f]';
</script>

<template>
    <span v-if="shown.length" class="flex shrink-0 items-center">
        <template v-for="(logo, index) in shown" :key="`${logo.name}-${index}`">
            <IconTip v-if="logo.title" :label="logo.title" side="top">
                <span :class="circle" :style="{ zIndex: shown.length - index }">
                    <BrandLogo :name="logo.name" :size="12.8" :titled="false" />
                </span>
            </IconTip>
            <span
                v-else
                :class="circle"
                :style="{ zIndex: shown.length - index }"
            >
                <BrandLogo :name="logo.name" :size="12.8" />
            </span>
        </template>
    </span>
</template>
