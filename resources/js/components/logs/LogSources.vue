<script setup lang="ts">
import { computed, ref } from 'vue';
import { show } from '@/components/explore/explore';
import type { Counted } from '@/components/logs/lines';

export type LogSource = Counted & {
    key: string | number;
    label: string;
    title?: string;
    color?: string;
};

/** Services or machines with how much each logged, and how much of that was errors. A click shows just that one. */
const {
    title,
    sources,
    picked = null,
    counts = true,
} = defineProps<{
    title: string;
    sources: LogSource[];
    picked?: string | number | null;
    /** Off while the lines are a search's, which these don't count. */
    counts?: boolean;
}>();

const emit = defineEmits<{ pick: [key: string | number | null] }>();

const FEW = 8;

const whole = ref(false);
const most = computed(() => Math.max(1, ...sources.map((one) => one.lines)));
/** The one that's picked is always in it. */
const listed = computed(() =>
    whole.value || sources.length <= FEW + 1
        ? sources
        : sources.filter((one, i) => i < FEW || one.key === picked),
);

const wide = (part: number): string =>
    `${part === 0 ? 0 : Math.max(0.8, (part / most.value) * 100).toFixed(2)}%`;
</script>

<template>
    <section class="flex flex-col px-2 pt-3">
        <h3
            class="flex items-baseline gap-2 px-2 pb-1 text-[12px]/4 font-medium text-fg-secondary"
        >
            {{ title }}
            <span class="font-normal text-fg-muted tabular-nums">{{
                sources.length
            }}</span>
        </h3>
        <button
            v-for="source in listed"
            :key="source.key"
            type="button"
            class="group/source flex cursor-pointer flex-col gap-[5px] rounded-[7px] px-2 py-1.5 text-left focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            :class="
                source.key === picked
                    ? 'bg-surface-pill shadow-card'
                    : 'hover:bg-surface-hover'
            "
            :aria-pressed="source.key === picked"
            :title="source.title"
            @click="emit('pick', source.key === picked ? null : source.key)"
        >
            <span class="flex w-full items-center gap-[7px] text-[13px]/[18px]">
                <span
                    v-if="source.color"
                    class="size-[7px] shrink-0 rounded-[2px]"
                    :style="{ backgroundColor: source.color }"
                    aria-hidden="true"
                />
                <span
                    class="min-w-0 flex-1 truncate"
                    :class="
                        source.key === picked
                            ? 'font-medium text-fg-primary'
                            : 'text-fg-secondary group-hover/source:text-fg-primary'
                    "
                    >{{ source.label }}</span
                >
                <span
                    v-if="counts"
                    class="text-[12px] text-fg-muted tabular-nums"
                    >{{ show(source.lines, 'count') }}</span
                >
            </span>
            <span
                v-if="counts"
                class="flex h-[3px] w-full overflow-hidden rounded-full bg-(--dash-edge-row)"
                aria-hidden="true"
            >
                <span
                    class="h-full shrink-0 bg-status-down"
                    :style="{ width: wide(source.error) }"
                />
                <span
                    class="h-full min-w-0 rounded-r-full bg-(--dash-fg-faint)"
                    :style="{ width: wide(source.lines - source.error) }"
                />
            </span>
            <span v-if="counts && source.error" class="sr-only">{{
                $t(':count errors', { count: source.error.toLocaleString() })
            }}</span>
        </button>
        <button
            v-if="sources.length > listed.length || whole"
            type="button"
            class="cursor-pointer rounded-[7px] px-2 py-1.5 text-left text-[12px]/4 text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
            @click="whole = !whole"
        >
            {{
                whole
                    ? $t('Show fewer')
                    : $t('Show :count more', {
                          count: String(sources.length - listed.length),
                      })
            }}
        </button>
    </section>
</template>
