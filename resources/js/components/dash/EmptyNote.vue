<script setup lang="ts">
import { computed } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

/** Said in place of a list's rows when there are none: filtered away, or none made yet. */
const { title, clearable = false } = defineProps<{
    title: string;
    /** Search or filters hid the rows, so offer to clear them. */
    clearable?: boolean;
}>();

const emit = defineEmits<{ clear: [] }>();

defineSlots<{ default?: () => unknown }>();

const { isNew } = useDashboardDesign();
/** The first sentence is the heading, and anything after it the line under it. */
const parts = computed(() => {
    const [, first, rest] =
        /^(.+?)(?:[.।]\s+|。|[.।]?$)(.*)$/.exec(title) ?? [];

    return { heading: first ?? title, detail: rest ?? '' };
});
</script>

<template>
    <div
        v-if="isNew"
        class="flex flex-col items-center px-5 py-14 text-center whitespace-normal"
    >
        <EmptyArt :size="72" />
        <p
            class="mt-3 max-w-sm text-[14px]/5 font-medium tracking-[-0.01em] text-pretty text-fg-primary"
        >
            {{ parts.heading }}
        </p>
        <p
            v-if="parts.detail"
            class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary"
        >
            {{ parts.detail }}
        </p>
        <DashButton
            v-if="clearable"
            class="mt-4"
            :label="$t('Clear filters')"
            @click="emit('clear')"
        />
        <div
            v-if="$slots.default"
            class="mt-4 flex flex-wrap items-center justify-center gap-2"
        >
            <slot />
        </div>
    </div>
    <div
        v-else
        class="flex flex-col items-center gap-3 px-5 py-10 text-center text-[13px]/5 text-fg-muted"
    >
        <p>{{ title }}</p>
        <slot />
    </div>
</template>
