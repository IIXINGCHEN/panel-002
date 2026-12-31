<script setup lang="ts">
import { computed } from 'vue';
import type { Answer, Series } from '@/components/explore/explore';
import { groupName, show } from '@/components/explore/explore';

/** The groups with the most, each as long as its figure. */
const { answer, series } = defineProps<{ answer: Answer; series: Series[] }>();
const emit = defineEmits<{ pick: [names: (string | null)[]] }>();

const most = computed(() =>
    Math.max(1e-9, ...answer.groups.map((one) => Math.abs(one.values[0] ?? 0))),
);
const color = computed(() => series[0]?.color ?? '#4c5ee6');
</script>

<template>
    <ol class="flex h-full min-h-0 flex-col overflow-y-auto px-2 pb-1">
        <li v-for="(group, i) in answer.groups" :key="i">
            <button
                type="button"
                class="group/top flex w-full cursor-pointer flex-col gap-1 rounded-[7px] px-1.5 py-[5px] text-left hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                @click="emit('pick', group.names)"
            >
                <span class="flex w-full items-baseline gap-3 text-[13px]/5">
                    <span
                        class="min-w-0 flex-1 truncate text-fg-secondary group-hover/top:text-fg-primary"
                        :title="groupName(group.names)"
                        >{{ groupName(group.names) }}</span
                    >
                    <span class="font-medium text-fg-primary tabular-nums">{{
                        show(group.values[0], answer.figures[0].unit)
                    }}</span>
                </span>
                <span
                    class="h-1 w-full overflow-hidden rounded-full bg-(--dash-edge-row)"
                    aria-hidden="true"
                >
                    <span
                        class="block h-full rounded-full"
                        :style="{
                            width: `${Math.max(0.5, (Math.abs(group.values[0] ?? 0) / most) * 100)}%`,
                            backgroundColor: color,
                        }"
                    />
                </span>
            </button>
        </li>
        <li
            v-if="answer.more"
            class="px-1.5 py-1.5 text-[12px]/4 text-fg-muted"
        >
            {{ $t('and :count more', { count: answer.more.toLocaleString() }) }}
        </li>
    </ol>
</template>
