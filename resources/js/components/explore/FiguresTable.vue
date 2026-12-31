<script setup lang="ts">
import { ArrowDown, ArrowUp } from '@lucide/vue';
import { computed, ref } from 'vue';
import type { Answer, Series, SourceInfo } from '@/components/explore/explore';
import { fieldName, figureName, show } from '@/components/explore/explore';

/** Every group and every figure. A column sorts by what's here, without asking again. */
const {
    answer,
    source,
    series = [],
    hidden = [],
} = defineProps<{
    answer: Answer;
    source: SourceInfo | undefined;
    /** Drawn above, so each row can show which line is its own. */
    series?: Series[];
    hidden?: string[];
}>();
const emit = defineEmits<{
    pick: [names: (string | null)[]];
    toggle: [key: string];
}>();

const sorted = ref<{ at: number; up: boolean } | null>(null);

const rows = computed(() => {
    const field = answer.by.join('+');
    const list = answer.groups.map((group) => {
        const key = `${field}:${group.names.join('\u001f')}`;

        return {
            key,
            group,
            color: series.find((one) => one.key === key)?.color ?? null,
        };
    });
    const by = sorted.value;
    if (!by) return list;
    const names = answer.by.length;

    return list.sort((a, b) => {
        const way = by.up ? 1 : -1;
        if (by.at < names) {
            return (
                way *
                (a.group.names[by.at] ?? '').localeCompare(
                    b.group.names[by.at] ?? '',
                    undefined,
                    { numeric: true },
                )
            );
        }
        const one = a.group.values[by.at - names];
        const two = b.group.values[by.at - names];
        // Nothing to show goes last either way.
        if (one === null || two === null) {
            return Number(one === null) - Number(two === null);
        }

        return way * (one - two);
    });
});
const most = computed(() =>
    answer.figures.map((_, i) =>
        Math.max(
            1e-9,
            ...answer.groups.map((group) => Math.abs(group.values[i] ?? 0)),
        ),
    ),
);
const columns = computed(() => [
    ...answer.by.map((key) => ({
        label: fieldName(source, key),
        figure: false,
    })),
    ...answer.figures.map((figure) => ({
        label: figureName(figure),
        figure: true,
    })),
]);

function sort(at: number): void {
    const names = answer.by.length;
    if (sorted.value?.at === at) {
        sorted.value = { at, up: !sorted.value.up };
    } else sorted.value = { at, up: at < names };
}
</script>

<template>
    <div class="h-full min-h-0 overflow-auto">
        <table class="w-full border-collapse text-[13px]/5">
            <thead>
                <tr>
                    <th
                        v-for="(column, i) in columns"
                        :key="i"
                        scope="col"
                        class="sticky top-0 z-10 border-b-[0.5px] border-edge-row bg-surface-tray-panel p-0 font-normal"
                        :aria-sort="
                            sorted?.at === i
                                ? sorted.up
                                    ? 'ascending'
                                    : 'descending'
                                : 'none'
                        "
                    >
                        <button
                            type="button"
                            class="group/sort flex h-8 w-full cursor-pointer items-center gap-1 px-3 text-[12px]/4 font-medium whitespace-nowrap text-fg-tertiary hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                            :class="column.figure ? 'flex-row-reverse' : ''"
                            @click="sort(i)"
                        >
                            {{ column.label }}
                            <component
                                :is="sorted?.up ? ArrowUp : ArrowDown"
                                class="size-3"
                                :class="
                                    sorted?.at === i
                                        ? ''
                                        : 'opacity-0 group-hover/sort:opacity-60'
                                "
                                :stroke-width="2"
                            />
                        </button>
                    </th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="row in rows"
                    :key="row.key"
                    class="border-b-[0.5px] border-edge-row last:border-b-0 hover:bg-surface-hover"
                    :class="{ 'opacity-45': hidden.includes(row.key) }"
                >
                    <td
                        v-for="(name, i) in row.group.names"
                        :key="i"
                        class="max-w-[340px] px-3 py-1.5"
                    >
                        <span class="flex min-w-0 items-center gap-2">
                            <button
                                v-if="i === 0 && row.color"
                                type="button"
                                class="flex size-4 shrink-0 cursor-pointer items-center justify-center rounded-[4px] focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                :aria-pressed="!hidden.includes(row.key)"
                                :aria-label="$t('Show or hide on the chart')"
                                @click="emit('toggle', row.key)"
                            >
                                <span
                                    class="h-[3px] w-2.5 rounded-full"
                                    :style="{ backgroundColor: row.color }"
                                />
                            </button>
                            <span
                                v-else-if="i === 0 && series.length"
                                class="size-4 shrink-0"
                            />
                            <button
                                type="button"
                                class="min-w-0 cursor-pointer truncate text-left hover:underline focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                :class="
                                    i === 0
                                        ? 'font-medium text-fg-primary'
                                        : 'text-fg-secondary'
                                "
                                :title="name ?? undefined"
                                @click="emit('pick', row.group.names)"
                            >
                                {{ name ?? $t('(none)') }}
                            </button>
                        </span>
                    </td>
                    <td
                        v-for="(value, i) in row.group.values"
                        :key="`v${i}`"
                        class="relative px-3 py-1.5 text-right whitespace-nowrap tabular-nums"
                        :class="
                            i === 0
                                ? 'font-medium text-fg-primary'
                                : 'text-fg-secondary'
                        "
                    >
                        <span
                            v-if="i === 0"
                            class="absolute inset-y-1 right-1.5 rounded-[4px] bg-[#4c5ee6] opacity-10 dark:bg-[#6f80f7] dark:opacity-15"
                            :style="{
                                width: `calc((100% - 12px) * ${Math.abs(value ?? 0) / most[i]})`,
                            }"
                            aria-hidden="true"
                        />
                        <span class="relative">{{
                            show(value, answer.figures[i].unit)
                        }}</span>
                    </td>
                </tr>
            </tbody>
        </table>
        <p v-if="answer.more" class="px-3 py-2 text-[12px]/4 text-fg-muted">
            {{ $t('and :count more', { count: answer.more.toLocaleString() }) }}
        </p>
    </div>
</template>
