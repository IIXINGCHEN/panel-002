<script setup lang="ts">
import { ChevronDown, Plus, X } from '@lucide/vue';

/** Part of a query: click it to change it, × to take it out. */
const {
    text,
    removable = false,
    add = false,
    quiet = false,
    plain = false,
} = defineProps<{
    text: string;
    removable?: boolean;
    /** Adds another, so it's a dashed + and not a value. */
    add?: boolean;
    quiet?: boolean;
    /** Part of a longer chip: no edges of its own. */
    plain?: boolean;
}>();

const emit = defineEmits<{ remove: [] }>();
defineOptions({ inheritAttrs: false });
</script>

<template>
    <span
        class="flex h-7 max-w-full min-w-0 items-center"
        :class="[
            plain ? '' : 'rounded-[7px] border-[0.5px]',
            add
                ? 'border-transparent text-fg-tertiary hover:text-fg-primary'
                : plain
                  ? 'text-fg-primary'
                  : 'border-edge-control bg-surface-control text-fg-primary',
        ]"
    >
        <button
            type="button"
            v-bind="$attrs"
            class="flex h-full min-w-0 cursor-pointer items-center gap-1.5 rounded-[6px] text-[13px]/5 tracking-[-0.005em] hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :class="[
                plain ? 'px-1.5' : 'px-2',
                quiet ? 'text-fg-tertiary' : 'font-medium',
                add ? 'font-normal' : '',
            ]"
        >
            <Plus v-if="add" class="size-3.5 shrink-0" :stroke-width="1.75" />
            <span class="truncate">{{ text }}</span>
            <ChevronDown
                v-if="!add && !removable && !plain"
                class="size-3 shrink-0 text-fg-muted"
                :stroke-width="2"
            />
        </button>
        <button
            v-if="removable"
            type="button"
            class="mr-0.5 flex size-[22px] shrink-0 cursor-pointer items-center justify-center rounded-[5px] text-fg-muted hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :aria-label="$t('Remove :name', { name: text })"
            @click="emit('remove')"
        >
            <X class="size-3" :stroke-width="2" />
        </button>
    </span>
</template>
