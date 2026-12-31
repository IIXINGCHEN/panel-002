<script setup lang="ts">
import {
    AreaChart,
    BarChart3,
    BarChartHorizontal,
    Grid3x3,
    Hash,
    LineChart,
    Table2,
} from '@lucide/vue';
import type { Component } from 'vue';
import type { ChartKind } from '@/components/explore/explore';
import { chartName } from '@/components/explore/explore';
import {
    Tooltip,
    TooltipContent,
    TooltipProvider,
    TooltipTrigger,
} from '@/components/ui/tooltip';

const { kinds } = defineProps<{ kinds: ChartKind[] }>();
const chart = defineModel<ChartKind>({ required: true });

const icons: Record<ChartKind, Component> = {
    line: LineChart,
    area: AreaChart,
    bars: BarChart3,
    list: BarChartHorizontal,
    number: Hash,
    table: Table2,
    heat: Grid3x3,
};
</script>

<template>
    <TooltipProvider v-if="kinds.length > 1" :delay-duration="200">
        <div
            role="radiogroup"
            :aria-label="$t('Draw it as')"
            class="flex h-[31px] shrink-0 items-center gap-0.5 rounded-[8px] border-[0.5px] border-edge-row bg-surface-well p-0.5 dark:shadow-[inset_0_1px_2px_rgb(0_0_0/0.4)]"
        >
            <Tooltip v-for="kind in kinds" :key="kind">
                <TooltipTrigger as-child>
                    <button
                        type="button"
                        role="radio"
                        :aria-checked="kind === chart"
                        :aria-label="chartName(kind)"
                        class="flex h-[26px] w-8 cursor-pointer items-center justify-center rounded-[6px] transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        :class="
                            kind === chart
                                ? 'bg-surface-pill text-fg-primary shadow-card'
                                : 'text-fg-tertiary hover:text-fg-secondary'
                        "
                        @click="chart = kind"
                    >
                        <component
                            :is="icons[kind]"
                            class="size-4"
                            :stroke-width="1.6"
                        />
                    </button>
                </TooltipTrigger>
                <TooltipContent>{{ chartName(kind) }}</TooltipContent>
            </Tooltip>
        </div>
    </TooltipProvider>
</template>
