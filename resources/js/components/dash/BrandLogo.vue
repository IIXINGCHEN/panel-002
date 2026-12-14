<script setup lang="ts">
import { computed } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { brandMark } from '@/lib/brandLogos';

const {
    name,
    src,
    size = 16,
    fallback = true,
    titled = true,
} = defineProps<{
    name?: string | null;
    src?: string | null;
    size?: number;
    fallback?: boolean;
    /** Off where what's around the logo names it (a service's own name), so the brand's title doesn't cover that on hover. */
    titled?: boolean;
}>();

const logo = computed(() => (src ? null : brandMark(name)));
</script>

<template>
    <img
        v-if="src"
        :src="src"
        alt=""
        class="shrink-0 rounded-[3px] object-contain"
        :style="{ width: `${size}px`, height: `${size}px` }"
    />
    <span
        v-else-if="logo?.kind === 'svg'"
        class="inline-flex shrink-0 [&>svg]:size-full"
        :style="{ width: `${size}px`, height: `${size}px` }"
        :title="titled ? logo.title : undefined"
        aria-hidden="true"
        v-html="logo.svg"
    />
    <svg
        v-else-if="logo"
        viewBox="0 0 24 24"
        fill="currentColor"
        class="shrink-0 text-(--logo-light) dark:text-(--logo-dark)"
        :style="{
            width: `${size}px`,
            height: `${size}px`,
            '--logo-dark': logo.dark,
            '--logo-light': logo.light,
        }"
        aria-hidden="true"
    >
        <title v-if="titled">{{ logo.title }}</title>
        <path :d="logo.path" />
    </svg>
    <FilledIcon
        v-else-if="fallback"
        name="package-fill"
        :size="size"
        class="text-fg-muted"
    />
</template>
