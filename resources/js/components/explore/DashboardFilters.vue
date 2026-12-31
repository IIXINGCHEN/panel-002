<script setup lang="ts">
import { computed, ref } from 'vue';
import type { Condition, SourceInfo } from '@/components/explore/explore';
import { fieldName, opsOf } from '@/components/explore/explore';
import FilterChip from '@/components/explore/FilterChip.vue';
import type { PickOption } from '@/components/explore/PickMenu.vue';
import PickMenu from '@/components/explore/PickMenu.vue';
import QueryChip from '@/components/explore/QueryChip.vue';

/** Filters for every chart on a dashboard: each goes on the charts that have the field. */
const { sources } = defineProps<{
    /** What the charts look at. */
    sources: SourceInfo[];
}>();
const filters = defineModel<Condition[]>({ required: true });

const MOST = 10;
const fresh = ref<number | null>(null);

const options = computed<PickOption[]>(() => {
    const seen = new Map<string, PickOption & { in: number }>();
    for (const source of sources) {
        for (const field of source.fields) {
            // Numbers mean something else in each source.
            if (field.kind !== 'text') continue;
            const known = seen.get(field.key);
            if (known) known.in++;
            else
                seen.set(field.key, {
                    value: field.key,
                    label: fieldName(source, field.key),
                    in: 1,
                });
        }
    }

    // The ones most charts have come first.
    return [...seen.values()].sort((a, b) => b.in - a.in);
});
const sourceOf = (field: string): SourceInfo | undefined =>
    sources.find((one) => one.fields.some((each) => each.key === field)) ??
    sources[0];

function add(field: string): void {
    const kind = sourceOf(field)?.fields.find((one) => one.key === field);
    fresh.value = filters.value.length;
    filters.value = [
        ...filters.value,
        { field, op: opsOf(kind)[0], value: [] },
    ];
}
</script>

<template>
    <div class="flex min-w-0 flex-wrap items-center gap-1.5">
        <template v-for="(one, i) in filters" :key="`${i}:${one.field}`">
            <FilterChip
                v-if="sourceOf(one.field)"
                :condition="one"
                :source="sourceOf(one.field)!"
                :fresh="fresh === i"
                @change="
                    filters = filters.map((each, n) =>
                        n === i ? $event : each,
                    )
                "
                @remove="filters = filters.filter((_, n) => n !== i)"
            />
        </template>
        <PickMenu
            v-if="options.length && filters.length < MOST"
            :options="options"
            :label="$t('Filter every chart by')"
            @pick="add"
        >
            <template #trigger>
                <QueryChip add :text="$t('Filter')" />
            </template>
        </PickMenu>
    </div>
</template>
