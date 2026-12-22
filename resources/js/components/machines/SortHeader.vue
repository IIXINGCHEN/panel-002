<script setup lang="ts">
import FilledIcon from '@/components/icons/FilledIcon.vue';

/**
 * A clickable column header for the grid tables (role="table" rows). The
 * active column shows an arrow and carries aria-sort, and the whole header
 * is a real button so it works with the keyboard.
 */
const { dir = null, label } = defineProps<{
    /** Set when this is the sorted column; the arrow and aria-sort follow it. */
    dir?: 'asc' | 'desc' | null;
    label: string;
}>();

const emit = defineEmits<{ sort: [] }>();
</script>

<template>
    <span
        role="columnheader"
        :aria-sort="
            dir === 'asc' ? 'ascending' : dir === 'desc' ? 'descending' : 'none'
        "
    >
        <button
            type="button"
            class="inline-flex cursor-pointer items-center gap-1 rounded-[4px] font-medium hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
            :class="dir !== null ? 'text-(--ds-text)' : ''"
            @click="emit('sort')"
        >
            {{ label }}
            <FilledIcon
                :name="
                    dir === 'asc'
                        ? 'chevron-up'
                        : dir === 'desc'
                          ? 'chevron-down'
                          : 'chevrons-up-down'
                "
                :size="12"
                :class="
                    dir !== null ? 'text-(--ds-text)' : 'text-(--ds-text-faint)'
                "
            />
        </button>
    </span>
</template>
