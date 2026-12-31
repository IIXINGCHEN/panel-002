<script setup lang="ts">
import { X } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { When } from '@/components/explore/explore';
import { clock, day, ranges } from '@/components/explore/explore';
import { SelectMenu } from '@/components/ui/select';

const { days = 90, all = false } = defineProps<{
    /** How far back there's anything to see. */
    days?: number;
    /** Whether everything there is can be picked, as a range of its own. */
    all?: boolean;
}>();
const when = defineModel<When>({ required: true });
const emit = defineEmits<{ back: [] }>();

const DAYS: Record<string, number> = { '7d': 7, '30d': 30 };

const options = computed(() => {
    const list = ranges().filter((one) =>
        all ? (DAYS[one.value] ?? 0) < days : (DAYS[one.value] ?? 0) <= days,
    );
    if (all) {
        list.push({
            value: 'all',
            label:
                days === 1
                    ? trans('All')
                    : trans(':count days', { count: String(days) }),
        });
    }
    const own = 'range' in when.value ? when.value.range : null;

    // One written in the query, or saved on a dashboard.
    return own === null || list.some((one) => one.value === own)
        ? list
        : [...list, { value: own, label: own }];
});
const value = computed({
    get: () => ('range' in when.value ? when.value.range : ''),
    set: (range: string) => (when.value = { range }),
});
const between = computed(() => {
    if ('range' in when.value) return null;
    const { from, to } = when.value;
    const same = day(from) === day(to);

    return `${day(from)}, ${clock(from)} – ${same ? '' : `${day(to)}, `}${clock(to)}`;
});
</script>

<template>
    <div class="flex min-w-0 items-center gap-2">
        <button
            v-if="between"
            type="button"
            class="flex h-[31px] cursor-pointer items-center gap-1.5 rounded-[8px] border-[0.5px] border-edge-control bg-surface-control px-2.5 text-[12.5px]/4 font-medium whitespace-nowrap text-fg-primary tabular-nums hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
            :title="$t('Zoom back out')"
            @click="emit('back')"
        >
            {{ between }}
            <X class="size-3 text-fg-muted" :stroke-width="2" />
        </button>
        <FilterPills
            v-model="value"
            :options="options"
            :label="$t('Range')"
            class="max-lg:hidden!"
        />
        <SelectMenu
            v-model="value"
            :options="options"
            :aria-label="$t('Range')"
            :placeholder="$t('Range')"
            class="ds-raised-button h-[31px] text-[13px] lg:hidden!"
        />
    </div>
</template>
