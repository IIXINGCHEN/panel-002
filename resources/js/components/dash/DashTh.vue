<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import type { FilledIconName } from '@/components/icons/filledIcons';

const {
    icon,
    width,
    first = false,
    fill = false,
    shrinks = false,
    drops = undefined,
    sortable = false,
    sortDir = null,
} = defineProps<{
    icon?: FilledIconName;
    width?: number;
    first?: boolean;
    fill?: boolean;
    /** Where the table doesn't fit, its text is shortened before the first column's. */
    shrinks?: boolean;
    /** Where the table doesn't fit, the columns with this go first, 1 before 2. */
    drops?: number;
    /** The column can be sorted by clicking its header. */
    sortable?: boolean;
    /** Set when this is the sorted column; the header shows the arrow and aria-sort. */
    sortDir?: 'asc' | 'desc' | null;
}>();

// The new dashboard's headers are words alone; the classic one keeps an icon on each.
const { isNew } = useDashboardDesign();

const emit = defineEmits<{ sort: [] }>();

defineSlots<{
    default?: () => unknown;
    lead?: () => unknown;
    trail?: () => unknown;
}>();
</script>

<template>
    <th
        scope="col"
        :data-shrinks="shrinks ? '' : undefined"
        :data-drops="drops"
        class="h-10 border-r-[0.5px] border-b-[0.5px] border-r-edge-cell border-b-edge p-0 align-middle font-normal"
        :aria-sort="
            sortable
                ? sortDir === 'asc'
                    ? 'ascending'
                    : sortDir === 'desc'
                      ? 'descending'
                      : 'none'
                : undefined
        "
        :style="
            width && !fill
                ? { width: `${width}px`, minWidth: `${width}px` }
                : undefined
        "
    >
        <div
            class="flex h-10 items-center pr-3"
            :class="first ? 'gap-3 pl-5' : 'gap-2 pl-3.5'"
        >
            <button
                v-if="sortable"
                type="button"
                class="group/sort flex h-full min-w-0 cursor-pointer items-center rounded-[5px] text-left hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                :class="first ? 'gap-3' : 'gap-2'"
                @click="emit('sort')"
            >
                <slot name="lead" />
                <FilledIcon
                    v-if="icon && !isNew"
                    :name="icon"
                    class="text-fg-muted"
                />
                <span
                    class="truncate text-[13px]/5 font-medium tracking-[-0.01em] whitespace-nowrap"
                    :class="
                        sortDir !== null
                            ? 'text-fg-primary'
                            : 'text-fg-secondary'
                    "
                >
                    <slot />
                </span>
                <!-- An arrow with a stem: a bare chevron reads as folding the list away. -->
                <component
                    :is="sortDir === 'asc' ? ArrowUp : ArrowDown"
                    v-if="isNew"
                    class="size-3.5 shrink-0"
                    :class="
                        sortDir !== null
                            ? 'text-fg-primary'
                            : 'text-fg-muted opacity-0 group-hover/sort:opacity-100 group-focus-visible/sort:opacity-100'
                    "
                    :stroke-width="2"
                    aria-hidden="true"
                />
                <FilledIcon
                    v-else
                    :name="
                        sortDir === 'asc'
                            ? 'chevron-up'
                            : sortDir === 'desc'
                              ? 'chevron-down'
                              : 'chevrons-up-down'
                    "
                    :size="13"
                    class="shrink-0"
                    :class="
                        sortDir !== null
                            ? 'text-fg-primary'
                            : 'text-fg-muted/60'
                    "
                />
            </button>
            <template v-else>
                <slot name="lead" />
                <FilledIcon
                    v-if="icon && !isNew"
                    :name="icon"
                    class="text-fg-muted"
                />
                <span
                    class="truncate text-[13px]/5 font-medium tracking-[-0.01em] whitespace-nowrap text-fg-secondary"
                >
                    <slot />
                </span>
            </template>
            <span v-if="$slots.trail" class="ml-auto flex items-center">
                <slot name="trail" />
            </span>
        </div>
    </th>
</template>
