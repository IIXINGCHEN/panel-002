<script setup lang="ts">
import { ref, watch } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import { iconTone } from '@/lib/iconTone';
import type { IconTone } from '@/lib/iconTone';

const {
    name,
    chosen,
    favicon,
    size = 16,
    fallback = true,
} = defineProps<{
    name?: string | null;
    /** The icon someone gave the app; it wins over the site's own. */
    chosen?: string | null;
    favicon?: string | null;
    size?: number;
    fallback?: boolean;
}>();

const failed = ref(false);
const tone = ref<IconTone | null>(null);

watch(
    () => favicon,
    () => {
        failed.value = false;
        tone.value = null;
    },
);

function measure(event: Event): void {
    try {
        const context = document.createElement('canvas').getContext('2d');
        context?.drawImage(event.target as HTMLImageElement, 0, 0, 32, 32);
        tone.value = context
            ? iconTone(context.getImageData(0, 0, 32, 32).data)
            : null;
    } catch {
        tone.value = null;
    }
}
</script>

<template>
    <img
        v-if="favicon && !chosen && !failed"
        :src="favicon"
        alt=""
        class="shrink-0 rounded-[3px] object-contain"
        :class="{
            'dark:bg-white dark:p-px': tone === 'dark',
            'bg-neutral-800 p-px dark:bg-transparent dark:p-0':
                tone === 'light',
        }"
        :style="{ width: `${size}px`, height: `${size}px` }"
        @load="measure"
        @error="failed = true"
    />
    <BrandLogo
        v-else
        :name="name"
        :src="chosen"
        :size="size"
        :fallback="fallback"
    />
</template>
