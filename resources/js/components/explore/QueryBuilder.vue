<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import type {
    Condition,
    Figure,
    Query,
    SourceInfo,
} from '@/components/explore/explore';
import {
    fieldName,
    figureName,
    figureOf,
    opsOf,
} from '@/components/explore/explore';
import FilterChip from '@/components/explore/FilterChip.vue';
import type { PickOption } from '@/components/explore/PickMenu.vue';
import PickMenu from '@/components/explore/PickMenu.vue';
import QueryChip from '@/components/explore/QueryChip.vue';

/** A query, put together by picking. A filter without a value yet isn't part of it. */
const { sources, one = false } = defineProps<{
    sources: SourceInfo[];
    /** An alert watches one figure. */
    one?: boolean;
}>();
const query = defineModel<Query>({ required: true });

const FIGURES = 4;
const SPLITS = 3;
const COUNTS = [5, 10, 20, 50, 100];

/** The filter just added: its values open by themselves. */
const fresh = ref<string | null>(null);

const source = computed(
    () => sources.find((each) => each.key === query.value.source) ?? sources[0],
);
const figures = computed(() =>
    query.value.show.map((key) => figureOf(source.value, key)),
);

const sourceOptions = computed<PickOption[]>(() =>
    sources.map((each) => ({
        value: each.key,
        label: trans(each.label),
        hint: trans(each.about),
    })),
);
const figureOptions = computed<PickOption[]>(() => {
    const plain = trans('Counts');

    return source.value.figures
        .filter((each) => !(one && each.spread))
        .map((each) => ({
            value: each.key,
            label: trans(each.label),
            group: each.of === null ? plain : trans(each.of),
        }));
});
const fieldOptions = computed<PickOption[]>(() =>
    source.value.fields.map((each) => ({
        value: each.key,
        label: fieldName(source.value, each.key),
        group: each.key.startsWith('label.') ? trans('Labels') : undefined,
    })),
);
const splitOptions = computed<PickOption[]>(() =>
    fieldOptions.value.filter(
        (each) =>
            !source.value.fields.find((field) => field.key === each.value)
                ?.filterOnly && !query.value.by.includes(each.value),
    ),
);
const orderText = computed(() =>
    query.value.order === 'desc'
        ? trans('Highest :count', { count: String(query.value.limit) })
        : trans('Lowest :count', { count: String(query.value.limit) }),
);
const orderOptions = computed<PickOption[]>(() => [
    ...COUNTS.map((count) => ({
        value: `desc:${count}`,
        label: trans('Highest :count', { count: String(count) }),
    })),
    ...COUNTS.map((count) => ({
        value: `asc:${count}`,
        label: trans('Lowest :count', { count: String(count) }),
    })),
]);

function change(next: Partial<Query>): void {
    query.value = { ...query.value, ...next };
}

function setSource(key: string): void {
    const next = sources.find((each) => each.key === key);
    if (!next || key === query.value.source) return;
    const has = (field: string): boolean =>
        next.fields.some((each) => each.key === field);
    const shown = query.value.show.filter((each) =>
        next.figures.some((figure) => figure.key === each),
    );
    // What the next one has too stays as it was.
    query.value = {
        source: key,
        show: shown.length ? shown : [next.figures[0].key],
        where: query.value.where.filter((each) => has(each.field)),
        by: query.value.by.filter(has),
        order: 'desc',
        limit: query.value.limit,
    };
}

function setFigure(at: number, key: string): void {
    const next = figureOf(source.value, key);
    if (next.spread) {
        change({ show: [key], by: [] });

        return;
    }
    const show = query.value.show.filter(
        (each) => !figureOf(source.value, each).spread,
    );
    show[at < show.length ? at : show.length] = key;
    change({ show: [...new Set(show)] });
}

function canAdd(list: Figure[]): boolean {
    return !one && list.length < FIGURES && !list.some((each) => each.spread);
}

function addFilter(key: string): void {
    const field = source.value.fields.find((each) => each.key === key);
    fresh.value = `${key}:${query.value.where.length}`;
    change({
        where: [
            ...query.value.where,
            {
                field: key,
                op: opsOf(field)[0],
                value: field?.kind === 'flag' ? true : [],
            },
        ],
    });
}

function setFilter(at: number, next: Condition): void {
    change({
        where: query.value.where.map((each, i) => (i === at ? next : each)),
    });
}

function setOrder(value: string): void {
    const [order, limit] = value.split(':');
    change({ order: order === 'asc' ? 'asc' : 'desc', limit: Number(limit) });
}

const row =
    'grid grid-cols-[72px_minmax(0,1fr)] items-start gap-x-3 max-sm:grid-cols-1 max-sm:gap-y-1';
const name = 'pt-1 text-[13px]/5 text-fg-tertiary max-sm:pt-0';
</script>

<template>
    <div class="flex min-w-0 flex-col gap-2">
        <div :class="row">
            <span :class="name">{{ $t('Look at') }}</span>
            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                <PickMenu
                    :options="sourceOptions"
                    :chosen="[source.key]"
                    :label="$t('Look at')"
                    wide
                    @pick="setSource"
                >
                    <template #trigger>
                        <QueryChip :text="$t(source.label)" />
                    </template>
                </PickMenu>
            </div>
        </div>

        <div :class="row">
            <span :class="name">{{ $t('Show') }}</span>
            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                <PickMenu
                    v-for="(figure, i) in figures"
                    :key="figure.key"
                    :options="figureOptions"
                    :chosen="[figure.key]"
                    :label="$t('Figure')"
                    @pick="setFigure(i, $event)"
                >
                    <template #trigger>
                        <QueryChip
                            :text="figureName(figure)"
                            :removable="figures.length > 1"
                            @remove="
                                change({
                                    show: query.show.filter(
                                        (each) => each !== figure.key,
                                    ),
                                })
                            "
                        />
                    </template>
                </PickMenu>
                <PickMenu
                    v-if="canAdd(figures)"
                    :options="
                        figureOptions.filter(
                            (each) =>
                                !query.show.includes(each.value) &&
                                !figureOf(source, each.value).spread,
                        )
                    "
                    :label="$t('Figure')"
                    @pick="setFigure(figures.length, $event)"
                >
                    <template #trigger>
                        <QueryChip add :text="$t('Figure')" />
                    </template>
                </PickMenu>
            </div>
        </div>

        <div :class="row">
            <span :class="name">{{ $t('Where') }}</span>
            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                <FilterChip
                    v-for="(condition, i) in query.where"
                    :key="`${i}:${condition.field}`"
                    :condition="condition"
                    :source="source"
                    :fresh="fresh === `${condition.field}:${i}`"
                    @change="setFilter(i, $event)"
                    @remove="
                        change({ where: query.where.filter((_, n) => n !== i) })
                    "
                />
                <PickMenu
                    v-if="query.where.length < 10"
                    :options="fieldOptions"
                    :label="$t('Filter by')"
                    @pick="addFilter"
                >
                    <template #trigger>
                        <QueryChip add :text="$t('Filter')" />
                    </template>
                </PickMenu>
            </div>
        </div>

        <div v-if="!figures.some((figure) => figure.spread)" :class="row">
            <span :class="name">{{ $t('Split by') }}</span>
            <div class="flex min-w-0 flex-wrap items-center gap-1.5">
                <QueryChip
                    v-for="key in query.by"
                    :key="key"
                    :text="fieldName(source, key)"
                    removable
                    @remove="
                        change({ by: query.by.filter((each) => each !== key) })
                    "
                />
                <PickMenu
                    v-if="query.by.length < SPLITS"
                    :options="splitOptions"
                    :label="$t('Split by')"
                    @pick="change({ by: [...query.by, $event] })"
                >
                    <template #trigger>
                        <QueryChip add :text="$t('Field')" />
                    </template>
                </PickMenu>
                <PickMenu
                    v-if="query.by.length && !one"
                    :options="orderOptions"
                    :chosen="[`${query.order}:${query.limit}`]"
                    :label="$t('How many')"
                    @pick="setOrder"
                >
                    <template #trigger>
                        <QueryChip quiet :text="orderText" />
                    </template>
                </PickMenu>
            </div>
        </div>
    </div>
</template>
