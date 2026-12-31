<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { docsUrl } from '@/lib/docs';
import type { Guide } from '@/lib/guides';

/**
 * Opens the page of the docs that explains what's on the screen. It looks the same wherever it
 * is, so someone who used it once knows what the next one does.
 */
const {
    to,
    label = undefined,
    size = 'sm',
    folds = false,
} = defineProps<{
    to: Guide;
    /** The question it answers, like "What does Adopt do?". */
    label?: string;
    size?: 'md' | 'sm';
    /** Only its icon on a phone, where there's no room beside a title. */
    folds?: boolean;
}>();

const page = usePage();
const href = computed(() =>
    page.props.docsUrl ? docsUrl(page.props.docsUrl, to) : null,
);

// A dialog puts the cursor in the first thing that can take it, as it opens. That should be its
// first field, not this link above it, so the link waits one frame before it can be reached.
const reachable = ref(false);
onMounted(() => requestAnimationFrame(() => (reachable.value = true)));
</script>

<template>
    <a
        v-if="href"
        :href="href"
        target="_blank"
        rel="noopener"
        :tabindex="reachable ? undefined : -1"
        class="relative inline-flex shrink-0 items-center rounded-[8px] bg-[color-mix(in_srgb,var(--dash-blue)_14%,transparent)] font-ui font-medium tracking-[-0.01em] whitespace-nowrap text-[color-mix(in_srgb,var(--dash-blue)_62%,var(--dash-fg-primary))] shadow-[inset_0_0_0_0.5px_color-mix(in_srgb,var(--dash-blue)_45%,transparent)] transition-colors duration-150 before:absolute before:inset-x-0 before:-inset-y-1.5 hover:bg-[color-mix(in_srgb,var(--dash-blue)_24%,transparent)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
        :class="[
            size === 'md'
                ? 'h-8 gap-[7px] pr-3 pl-2.5 text-[13px]/5'
                : 'h-6.5 gap-1.5 pr-2.5 pl-2 text-[12px]/4',
            folds &&
                (size === 'md'
                    ? 'max-sm:w-8 max-sm:justify-center max-sm:px-0'
                    : 'max-sm:w-6.5 max-sm:justify-center max-sm:px-0'),
        ]"
        :title="$t('Opens the docs in a new tab')"
        data-guide
    >
        <FilledIcon name="docs-fill" :size="size === 'md' ? 16 : 14" />
        <span :class="{ 'max-sm:sr-only': folds }">{{
            label ?? $t('Guide')
        }}</span>
    </a>
</template>
