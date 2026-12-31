<script setup lang="ts">
import DashTray from '@/components/dash/DashTray.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import type { Guide } from '@/lib/guides';

defineOptions({ inheritAttrs: false });

// A titled box. The new dashboard draws every one the same way: the title on a raised frame and
// the content on the darker panel inside it (DashTray). The classic dashboard keeps its own look,
// which the classic* props describe.
const {
    icon,
    title,
    meta = null,
    stacked = false,
    plain = false,
    guide = undefined,
    guideLabel = undefined,
    panelClass = '',
    classicClass = 'dash-card flex flex-col overflow-hidden',
    classicHead = 'flex flex-wrap items-center gap-3 px-[18px] py-3',
    classicTitle = 'text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary',
} = defineProps<{
    icon: FilledIconName;
    title: string;
    meta?: string | null;
    /** Puts the meta on its own line in the new dashboard, for a sentence. */
    stacked?: boolean;
    /** For one that already sits in a box: no frame of its own. */
    plain?: boolean;
    /** The guide that explains this box, and what its button asks. */
    guide?: Guide;
    guideLabel?: string;
    panelClass?: string;
    classicClass?: string;
    classicHead?: string;
    classicTitle?: string;
}>();

defineSlots<{ default?: () => unknown; actions?: () => unknown }>();

const { isNew } = useDashboardDesign();
</script>

<template>
    <DashTray
        v-if="isNew && !plain"
        v-bind="$attrs"
        wrap
        :icon="icon"
        :title="title"
        :meta="meta"
        :stacked="stacked"
        :guide="guide"
        :guide-label="guideLabel"
        :panel-class="['dash-tray-rows', panelClass].join(' ')"
    >
        <template v-if="$slots.actions" #actions>
            <slot name="actions" />
        </template>
        <slot />
    </DashTray>
    <section v-else v-bind="$attrs" :class="classicClass">
        <div :class="classicHead">
            <div class="flex min-w-0 flex-1 flex-col">
                <h2 :class="classicTitle">{{ title }}</h2>
                <p v-if="meta" class="text-[13px]/5 text-fg-tertiary">
                    {{ meta }}
                </p>
            </div>
            <GuideButton v-if="guide" :to="guide" :label="guideLabel" />
            <slot name="actions" />
        </div>
        <slot />
    </section>
</template>
