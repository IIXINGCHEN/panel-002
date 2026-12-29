<script setup lang="ts">
import {
    TooltipContent,
    TooltipPortal,
    TooltipProvider,
    TooltipRoot,
    TooltipTrigger,
} from 'reka-ui';

withDefaults(
    defineProps<{
        label: string;
        hint?: string | null;
        side?: 'top' | 'bottom' | 'left' | 'right';
        align?: 'start' | 'center' | 'end';
        disabled?: boolean;
        /** Stays open when its button is clicked: for one that is off, where this is the answer. */
        stays?: boolean;
    }>(),
    {
        disabled: false,
        stays: false,
        hint: null,
        side: 'bottom',
        align: 'center',
    },
);
</script>

<template>
    <TooltipProvider :delay-duration="150" :skip-delay-duration="300">
        <TooltipRoot :disabled="disabled" :disable-closing-trigger="stays">
            <TooltipTrigger as-child>
                <slot />
            </TooltipTrigger>
            <TooltipPortal>
                <TooltipContent
                    :side="side"
                    :align="align"
                    :side-offset="6"
                    :collision-padding="8"
                    class="ds-modal dash-tip z-50 max-w-60 rounded-lg! px-2.5 py-1.5 font-ui text-[12.5px]/4.5 text-(--ds-text) data-[state=closed]:animate-out data-[state=closed]:fade-out-0 data-[state=delayed-open]:animate-in data-[state=delayed-open]:fade-in-0"
                >
                    <span class="block font-medium">{{ label }}</span>
                    <span
                        v-if="hint || $slots.hint"
                        class="mt-0.5 flex items-center gap-1.5 text-(--ds-text-muted)"
                    >
                        <slot name="hint">{{ hint }}</slot>
                    </span>
                </TooltipContent>
            </TooltipPortal>
        </TooltipRoot>
    </TooltipProvider>
</template>
