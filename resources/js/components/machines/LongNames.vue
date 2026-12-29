<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import { listUnits } from '@/lib/updateRestarts';

/** A sentence with a list of names in it. A long list starts cut short, with a button for the rest. */
const props = withDefaults(defineProps<{ names: string[]; max?: number }>(), {
    max: 6,
});

const all = ref(false);
// Cutting one or two off saves nothing.
const long = computed(() => props.names.length > props.max + 2);
const text = computed(() =>
    long.value && !all.value
        ? `${props.names.slice(0, props.max).join(', ')} ${trans('and :count more', { count: String(props.names.length - props.max) })}`
        : listUnits(props.names, trans('and')),
);
</script>

<template>
    <p class="break-words">
        <slot :names="text" />
        {{ ' ' }}
        <button
            v-if="long"
            type="button"
            class="cursor-pointer rounded-sm font-medium text-(--ds-text-secondary) underline decoration-(--ds-border-hover) underline-offset-2 hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
            :aria-expanded="all"
            @click="all = !all"
        >
            {{ all ? $t('Show fewer') : $t('Show all') }}
        </button>
    </p>
</template>
