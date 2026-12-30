<script setup lang="ts" generic="Row extends { id: number }">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';

// The admin's lists, in the new dashboard's table: filter pills and a search well above one bordered
// table. The search is kept in the address (?q=), so the top bar's search can open a list already
// narrowed down, and a narrowed list can be shared.

const props = defineProps<{
    rows: Row[];
    filters: { value: string; label: string; test: (row: Row) => boolean }[];
    searchText: (row: Row) => string;
    placeholder: string;
    columns: string;
    headings: string[];
    empty: string;
    href?: (row: Row) => string;
}>();

const filter = ref(props.filters[0]?.value ?? 'all');
const search = ref('');

onMounted(() => {
    search.value = new URLSearchParams(window.location.search).get('q') ?? '';
});

watch(search, (value) => {
    const url = new URL(window.location.href);
    if (value.trim()) {
        url.searchParams.set('q', value.trim());
    } else {
        url.searchParams.delete('q');
    }
    window.history.replaceState(window.history.state, '', url);
});

const pills = computed(() =>
    props.filters.map((f) => ({
        value: f.value,
        label: f.label,
        count: props.rows.filter(f.test).length,
    })),
);

const visible = computed(() => {
    const test =
        props.filters.find((f) => f.value === filter.value)?.test ??
        (() => true);
    const needle = search.value.trim().toLowerCase();

    return props.rows
        .filter(test)
        .filter(
            (row) =>
                !needle || props.searchText(row).toLowerCase().includes(needle),
        );
});
</script>

<template>
    <div class="flex flex-col gap-3">
        <div class="flex flex-wrap items-center gap-2">
            <div v-if="filters.length > 1" class="max-w-full overflow-x-auto">
                <FilterPills v-model="filter" :options="pills" label="Filter" />
            </div>
            <span
                class="font-ui-mono text-[12px]/4 text-fg-muted tabular-nums max-sm:hidden"
                >{{ visible.length }} of {{ rows.length }}</span
            >
            <SearchWell
                v-model="search"
                :placeholder="placeholder"
                class="ml-auto w-full sm:w-72"
            />
            <slot name="actions" />
        </div>

        <div
            class="dash-box overflow-x-auto rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
            role="table"
        >
            <div
                class="hidden h-9 items-center gap-x-4 border-b-[0.5px] border-edge-row px-4 text-[12px]/4 text-fg-muted md:grid"
                :class="columns"
                role="row"
            >
                <span
                    v-for="heading in headings"
                    :key="heading"
                    role="columnheader"
                    class="truncate"
                    >{{ heading }}</span
                >
            </div>
            <component
                :is="href ? Link : 'div'"
                v-for="row in visible"
                :key="row.id"
                :href="href?.(row)"
                class="grid min-h-12 grid-cols-[minmax(0,1fr)_auto] items-center gap-x-4 border-edge-row px-4 py-2.5 text-[13px]/5 text-fg-secondary not-last:border-b-[0.5px]"
                :class="[
                    columns,
                    href
                        ? 'transition-colors duration-100 hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)'
                        : '',
                ]"
                role="row"
            >
                <slot name="row" :row="row" />
            </component>
            <p
                v-if="visible.length === 0"
                class="px-4 py-10 text-center text-[13px]/5 text-fg-muted"
            >
                {{ rows.length ? 'Nothing matches.' : empty }}
            </p>
        </div>
    </div>
</template>
