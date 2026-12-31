<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { computed, provide, ref, useTemplateRef } from 'vue';
import AddToDashboard from '@/components/explore/AddToDashboard.vue';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import DashTile from '@/components/explore/DashTile.vue';
import type {
    Condition,
    Query,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import { given, hoverKey, watchable } from '@/components/explore/explore';

/** Charts a page comes with. They can go on a dashboard or get an alert, but aren't changed here. */
const {
    tiles,
    when,
    filters = [],
    sources,
    dashboards,
    tick = 0,
    manage = false,
    ai = false,
} = defineProps<{
    tiles: Tile[];
    when: When;
    filters?: Condition[];
    sources: SourceInfo[];
    dashboards: { id: number; name: string }[];
    tick?: number;
    manage?: boolean;
    ai?: boolean;
}>();

const emit = defineEmits<{
    zoom: [from: number, to: number];
    pick: [tile: Tile, names: (string | null)[]];
}>();

const ROW = 68;
const GAP = 12;

const grid = useTemplateRef<HTMLElement>('grid');
const { width } = useElementSize(grid);
provide(hoverKey, ref<number | null>(null));

const columns = computed(() =>
    width.value === 0 || width.value >= 900 ? 12 : width.value >= 560 ? 6 : 2,
);

function across(tile: Tile): number {
    if (columns.value === 12) return tile.w;
    if (columns.value === 6) return tile.w <= 4 ? 3 : 6;

    return tile.chart === 'number' ? 1 : 2;
}

const chosen = ref<{ tile: Tile; query: Query } | null>(null);
const adding = ref(false);
const alerting = ref(false);
const draft = ref<AlertDraft | null>(null);

/** The chart with what the page is filtered by in it, since that's what they're looking at. */
function whole(tile: Tile): Query | null {
    if (!tile.query) return null;
    const fields = sources.find(
        (one) => one.key === tile.query?.source,
    )?.fields;

    return {
        ...tile.query,
        where: [
            ...tile.query.where,
            ...given(filters).filter((one) =>
                fields?.some((field) => field.key === one.field),
            ),
        ],
    };
}

function keep(tile: Tile): void {
    const query = whole(tile);
    if (!query) return;
    chosen.value = { tile, query };
    adding.value = true;
}

function watchOver(tile: Tile): void {
    const query = whole(tile);
    if (!query) return;
    draft.value = {
        name: tile.title.slice(0, 80),
        query: watchable(query),
        looksBack: '15m',
        side: 'above',
        limit: null,
        every: 300,
    };
    alerting.value = true;
}
</script>

<template>
    <div
        ref="grid"
        class="grid"
        :style="{
            gridTemplateColumns: `repeat(${columns}, minmax(0, 1fr))`,
            gridAutoRows: `${ROW}px`,
            gridAutoFlow: 'row dense',
            gap: `${GAP}px`,
        }"
    >
        <DashTile
            v-for="(tile, i) in tiles"
            :key="tile.id"
            loose
            :first="i < 4"
            :style="{
                gridColumn: `span ${across(tile)}`,
                gridRow: `span ${tile.h}`,
            }"
            :tile="tile"
            :when="when"
            :filters="filters"
            :sources="sources"
            :tick="tick"
            :manage="manage"
            :ai="ai"
            @zoom="(from, to) => emit('zoom', from, to)"
            @pick="emit('pick', tile, $event)"
            @alert="watchOver(tile)"
            @keep="keep(tile)"
        />
    </div>
    <AddToDashboard
        v-if="chosen"
        v-model:open="adding"
        :query="chosen.query"
        :chart="chosen.tile.chart ?? 'line'"
        :dashboards="dashboards"
        :suggested="chosen.tile.title"
    />
    <AlertDialog
        v-if="draft"
        v-model:open="alerting"
        :sources="sources"
        :draft="draft"
    />
</template>
