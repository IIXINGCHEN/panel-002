<script setup lang="ts">
import type { Component } from 'vue';
import { computed, inject, provide } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashTray from '@/components/dash/DashTray.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import {
    SETTINGS_PAGE,
    SETTINGS_SECTIONS,
} from '@/components/workspace/settings/sections';
import { trayIcon } from '@/components/workspace/settings/trayIcons';
import type { Guide } from '@/lib/guides';

defineOptions({ inheritAttrs: false });

const {
    title,
    description,
    icon = undefined,
    logo = undefined,
    danger = false,
    padded = true,
    guide = undefined,
    guideLabel = undefined,
} = defineProps<{
    title?: string;
    description?: string;
    icon?: Component | FilledIconName;
    logo?: string;
    danger?: boolean;
    padded?: boolean;
    wide?: boolean;
    /** The guide that explains this section, and what its button asks. */
    guide?: Guide;
    guideLabel?: string;
}>();

defineSlots<{
    default?: () => unknown;
    head?: () => unknown;
    actions?: () => unknown;
    footer?: () => unknown;
}>();

provide(SETTINGS_SECTIONS, false);

// A section named after its page would say the same thing twice, one line apart.
const pageTitle = inject(SETTINGS_PAGE, null);
const repeats = computed(() => !!title && title === pageTitle?.value);

const resolved = computed(() => trayIcon(icon));
const filled = computed(() =>
    typeof resolved.value === 'string' ? resolved.value : undefined,
);
const component = computed(() =>
    typeof resolved.value === 'string' ? undefined : resolved.value,
);
// A long description wraps badly beside the title, so it gets a line of its own under it. One with
// a guide does too: the button then has room for its question on a phone.
const stacked = computed(
    () =>
        (description?.length ?? 0) > 80 ||
        (guide !== undefined && description !== undefined),
);

const panelClass = computed(
    () =>
        'pt-3 [--tile-bg:var(--dash-bg-tray-panel)] [--tile-edge:var(--dash-edge-row)] [--tile-head:var(--dash-bg-tray-panel)] [--tile-inner:var(--dash-bg-card-footer)] [--tile-rule:var(--dash-edge-row)]' +
        (danger ? ' border-status-down/60!' : ''),
);
</script>

<template>
    <section
        class="settings-section flex min-w-0 flex-col border-t-[0.5px] border-edge-tabs py-7"
    >
        <DashTray
            v-bind="$attrs"
            class="scroll-mt-6"
            :class="{ 'settings-lead': repeats }"
            :title="title ?? ''"
            :icon="filled"
            :panel-class="panelClass"
            :stacked="stacked"
            :guide="guide"
            :guide-label="guideLabel"
        >
            <template v-if="logo || component" #icon>
                <BrandLogo v-if="logo" :name="logo" :size="15" />
                <component
                    :is="component"
                    v-else
                    class="size-[15px] shrink-0 text-fg-muted"
                    :stroke-width="1.75"
                />
            </template>
            <template v-if="$slots.head" #title>
                <slot name="head" />
            </template>
            <template v-if="description" #meta>
                <span v-if="stacked">{{ description }}</span>
                <span v-else class="hidden whitespace-normal sm:inline">{{
                    description
                }}</span>
            </template>
            <template v-if="$slots.actions" #actions>
                <div
                    class="flex shrink-0 flex-wrap items-center justify-end gap-2"
                >
                    <slot name="actions" />
                </div>
            </template>

            <p
                v-if="description && !stacked"
                class="settings-note px-[18px] pt-1 text-[12.5px]/[18px] tracking-[-0.005em] text-pretty text-fg-tertiary sm:hidden"
            >
                {{ description }}
            </p>
            <div
                class="flex grow flex-col"
                :class="{ 'px-[18px] py-4': padded }"
            >
                <slot />
            </div>
            <div v-if="$slots.footer" class="dash-card-footer flex-wrap">
                <slot name="footer" />
            </div>
        </DashTray>
    </section>
</template>
