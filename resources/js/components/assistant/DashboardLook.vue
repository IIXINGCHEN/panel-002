<script setup lang="ts">
import { computed } from 'vue';
import type { ChartKind } from '@/components/explore/explore';
import LayoutThumb from '@/components/explore/LayoutThumb.vue';
import type { DashboardLook } from '@/composables/useAssistant';

/** A dashboard to approve: how it'll be laid out, and what each chart on it shows now. */
const { look } = defineProps<{ look: DashboardLook }>();

const boxes = computed(() =>
    look.charts.map(
        // A note is drawn as a few lines of text, which is what a table looks like that small.
        (one): [ChartKind, number, number] => [
            one.chart ?? 'table',
            one.w,
            one.h,
        ],
    ),
);
/** Marks only say something when some of it was there already. */
const marked = computed(
    () =>
        look.charts.some((one) => !one.mark) ||
        look.charts.some((one) => one.mark === 'changed') ||
        !!look.gone?.length,
);
</script>

<template>
    <div class="flex flex-col gap-3">
        <p class="text-[13px]/5 font-medium text-(--ds-text)">
            {{ look.name }}
        </p>
        <LayoutThumb :charts="boxes" :rows="null" class="w-full" />
        <ul class="flex flex-col gap-1.5 text-[12.5px]/[18px]">
            <li
                v-for="(one, i) in look.charts"
                :key="i"
                class="flex min-w-0 flex-col"
            >
                <span class="flex min-w-0 items-baseline gap-2">
                    <span class="min-w-0 text-(--ds-text)">{{
                        one.title || $t('A note')
                    }}</span>
                    <span
                        v-if="marked && one.mark"
                        class="shrink-0 rounded-full bg-(--ds-active) px-1.5 text-[11px]/4 text-(--ds-text-secondary)"
                        >{{
                            one.mark === 'new' ? $t('New') : $t('Changed')
                        }}</span
                    >
                </span>
                <span v-if="one.shows" class="text-(--ds-text-muted)">{{
                    one.shows
                }}</span>
            </li>
            <li
                v-for="title in look.gone ?? []"
                :key="title"
                class="flex min-w-0 items-baseline gap-2 text-(--ds-text-muted)"
            >
                <span class="min-w-0 line-through">{{ title }}</span>
                <span
                    class="shrink-0 rounded-full bg-(--ds-active) px-1.5 text-[11px]/4"
                    >{{ $t('Removed') }}</span
                >
            </li>
        </ul>
    </div>
</template>
