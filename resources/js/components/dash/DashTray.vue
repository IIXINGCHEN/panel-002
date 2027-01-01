<script setup lang="ts">
import { computed, useId } from 'vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import type { Guide } from '@/lib/guides';

const {
    icon = undefined,
    title = '',
    meta = null,
    as = 'section',
    panelClass = '',
    stacked = false,
    wrap = false,
    guide = undefined,
    guideLabel = undefined,
} = defineProps<{
    icon?: FilledIconName;
    title?: string;
    meta?: string | null;
    as?: string;
    panelClass?: string;
    /** Puts the meta on its own line under the title, for a sentence too long to sit beside it. */
    stacked?: boolean;
    /** Lets the actions wrap under the title where there isn't room beside it. */
    wrap?: boolean;
    /** The guide that explains this box, for one that needs it. */
    guide?: Guide;
    /** What its button asks, like "What's a destination?". */
    guideLabel?: string;
}>();

const slots = defineSlots<{
    default?: () => unknown;
    icon?: () => unknown;
    title?: () => unknown;
    meta?: () => unknown;
    actions?: () => unknown;
}>();

const headingId = useId();
const titled = computed(() => title !== '' || slots.title !== undefined);
</script>

<template>
    <component
        :is="as"
        class="dash-tray flex min-w-0 flex-col rounded-[14px] border-[0.5px] border-edge-tray bg-surface-tray px-[5px] pb-[5px] shadow-card"
        :aria-labelledby="titled ? headingId : undefined"
    >
        <header
            class="dash-tray-head flex min-h-[43px] min-w-0 items-center gap-[9px] pt-3 pr-[11px] pb-[11px] pl-[13px]"
            :class="{
                'max-sm:flex-wrap max-sm:gap-y-3': stacked,
                'flex-wrap gap-y-2': wrap && !stacked,
            }"
        >
            <span
                v-if="icon || $slots.icon"
                class="flex h-5 shrink-0 items-center"
                :class="{
                    'self-start': stacked,
                    'dash-tray-icon': !$slots.icon,
                }"
            >
                <slot name="icon">
                    <FilledIcon
                        v-if="icon"
                        :name="icon"
                        :size="15"
                        class="text-fg-muted"
                    />
                </slot>
            </span>
            <div
                class="flex min-w-0"
                :style="
                    wrap && !stacked
                        ? { maxWidth: 'calc(100% - 24px)' }
                        : undefined
                "
                :class="
                    stacked
                        ? 'flex-1 flex-col gap-0.5 max-sm:basis-[calc(100%-24px)]'
                        : [
                              'items-center gap-[9px]',
                              { 'dash-tray-line': meta && !$slots.meta },
                          ]
                "
            >
                <h2
                    v-if="titled"
                    :id="headingId"
                    class="min-w-0 shrink-0 truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                    :class="{ 'max-w-full': stacked }"
                >
                    <slot name="title">{{ title }}</slot>
                </h2>
                <span
                    v-if="$slots.meta || meta"
                    class="min-w-0 text-[13px]/5 tracking-[-0.005em] text-fg-muted"
                    :class="stacked ? 'text-pretty' : 'truncate'"
                >
                    <slot name="meta">{{ meta }}</slot>
                </span>
            </div>
            <span v-if="!stacked" class="grow" />
            <GuideButton
                v-if="guide && !stacked"
                :to="guide"
                :label="guideLabel"
                :folds="Boolean($slots.meta || meta || $slots.actions)"
                class="-my-1"
            />
            <div
                v-if="stacked && (guide || $slots.actions)"
                class="dash-tray-side flex shrink-0 items-center gap-[9px] max-sm:w-full max-sm:flex-wrap max-sm:pl-6"
            >
                <GuideButton v-if="guide" :to="guide" :label="guideLabel" />
                <slot name="actions" />
            </div>
            <slot v-else name="actions" />
        </header>
        <div
            class="dash-tray-panel flex min-h-0 grow flex-col overflow-hidden rounded-[10px] border-[0.5px] border-edge-tray-panel bg-surface-tray-panel shadow-[0_-0.5px_0_var(--dash-tray-panel-lip)]"
            :class="panelClass"
        >
            <slot />
        </div>
    </component>
</template>
