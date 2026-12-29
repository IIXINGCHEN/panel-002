<script setup lang="ts">
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import IconTip from '@/components/workspace/IconTip.vue';

// Each icon overrides the brand logo at the same index.
// On hover, a service title takes precedence over the brand name.
const {
    names,
    titles = null,
    icons = null,
    max = 3,
} = defineProps<{
    names: (string | null | undefined)[];
    titles?: (string | null | undefined)[] | null;
    icons?: (string | null)[] | null;
    max?: number;
}>();

const shown = computed(() =>
    names
        .map((name, index) => ({
            name,
            title: titles?.[index],
            icon: icons?.[index],
        }))
        .filter((logo) => logo.name || logo.icon)
        .slice(0, max),
);

const circle =
    'flex size-[22px] shrink-0 items-center justify-center overflow-clip rounded-full border-[1.5px] border-surface-main bg-(color:--light-f0) not-last:-mr-1.5 dark:bg-(color:--dark-1f)';
</script>

<template>
    <span v-if="shown.length" class="flex shrink-0 items-center">
        <template v-for="(logo, index) in shown" :key="`${logo.name}-${index}`">
            <IconTip v-if="logo.title" :label="logo.title" side="top">
                <span :class="circle" :style="{ zIndex: shown.length - index }">
                    <BrandLogo
                        :name="logo.name"
                        :src="logo.icon"
                        :size="12.8"
                        :titled="false"
                    />
                </span>
            </IconTip>
            <span
                v-else
                :class="circle"
                :style="{ zIndex: shown.length - index }"
            >
                <BrandLogo :name="logo.name" :src="logo.icon" :size="12.8" />
            </span>
        </template>
    </span>
</template>
