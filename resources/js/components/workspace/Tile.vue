<script setup lang="ts">
import type { Component } from 'vue';
import { inject, useId } from 'vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import SettingsSection from '@/components/workspace/settings/SettingsSection.vue';
import { SETTINGS_SECTIONS } from '@/components/workspace/settings/sections';
import type { Guide } from '@/lib/guides';

type Props = {
    title?: string;
    description?: string;
    icon?: Component | FilledIconName;
    danger?: boolean;
    padded?: boolean;
    wide?: boolean;
    /** The guide that explains this tile, and what its button asks. */
    guide?: Guide;
    guideLabel?: string;
};

const props = withDefaults(defineProps<Props>(), {
    danger: false,
    padded: true,
    wide: false,
});

const headingId = useId();
const sectioned = inject(SETTINGS_SECTIONS, false);
</script>

<template>
    <SettingsSection
        v-if="sectioned"
        :title="title"
        :description="description"
        :icon="icon"
        :danger="danger"
        :padded="padded"
        :wide="wide"
        :guide="guide"
        :guide-label="guideLabel"
    >
        <template v-if="$slots.head" #head>
            <slot name="head" />
        </template>
        <template v-if="$slots.actions" #actions>
            <slot name="actions" />
        </template>
        <slot />
        <template v-if="$slots.footer" #footer>
            <slot name="footer" />
        </template>
    </SettingsSection>
    <section
        v-else
        class="ds-tile flex min-w-0 flex-col"
        :class="{ 'ds-tile-danger': danger }"
        :aria-labelledby="props.title ? headingId : undefined"
    >
        <template v-if="title || $slots.head">
            <div
                class="ds-tile-head flex min-h-12 flex-wrap items-center gap-x-2.5 gap-y-2 px-4 py-2.5"
            >
                <span v-if="icon" class="ds-icon-chip" aria-hidden="true">
                    <FilledIcon
                        v-if="typeof icon === 'string'"
                        :name="icon"
                        :size="15"
                    />
                    <component :is="icon" v-else :stroke-width="1.75" />
                </span>
                <slot name="head">
                    <div class="flex min-w-0 grow basis-48 flex-col">
                        <h2
                            :id="headingId"
                            class="text-[14px]/5 font-medium"
                            :class="{ 'text-(--ds-red)': danger }"
                        >
                            {{ title }}
                        </h2>
                        <p
                            v-if="description"
                            class="text-[13px]/5 text-(--ds-text-muted)"
                        >
                            {{ description }}
                        </p>
                    </div>
                </slot>
                <GuideButton v-if="guide" :to="guide" :label="guideLabel" />
                <div
                    v-if="$slots.actions"
                    class="ml-auto flex shrink-0 flex-wrap items-center gap-2"
                >
                    <slot name="actions" />
                </div>
            </div>
            <div class="ds-tile-divider" />
        </template>

        <div class="ds-tile-body flex grow flex-col" :class="{ 'p-4': padded }">
            <slot />
        </div>

        <template v-if="$slots.footer">
            <div class="ds-tile-divider" />
            <div
                class="ds-tile-head flex flex-wrap items-center justify-end gap-2 px-4 py-2.5"
            >
                <slot name="footer" />
            </div>
        </template>
    </section>
</template>
