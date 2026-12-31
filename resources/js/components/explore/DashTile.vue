<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    ArrowRight,
    Bell,
    Copy,
    Download,
    Ellipsis,
    GripVertical,
    Info,
    LayoutGrid,
    Lightbulb,
    Pencil,
    Search,
    Trash2,
} from '@lucide/vue';
import { useIntersectionObserver } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useTemplateRef, watch } from 'vue';
import ChartBody from '@/components/explore/ChartBody.vue';
import ChartSkeleton from '@/components/explore/ChartSkeleton.vue';
import ExplainDialog from '@/components/explore/ExplainDialog.vue';
import type {
    Condition,
    Query,
    Said,
    SourceInfo,
    Tile,
    When,
} from '@/components/explore/explore';
import {
    download,
    exploreHref,
    fieldName,
    figureOf,
    given,
    lastOf,
    midway,
    titleOf,
} from '@/components/explore/explore';
import { useAnswer } from '@/components/explore/useAnswer';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import IconTip from '@/components/workspace/IconTip.vue';

/** One chart or note on a dashboard. A chart asks for its data a good way before it's on the screen, and is drawn just before. */
const {
    tile,
    when,
    filters,
    sources,
    tick = 0,
    editing = false,
    manage = false,
    held = false,
    loose = false,
    ai = false,
    cell = { w: 1, h: 1 },
    first = false,
    before = null,
} = defineProps<{
    tile: Tile;
    when: When;
    filters: Condition[];
    sources: SourceInfo[];
    /** Goes up when it's time to ask again. */
    tick?: number;
    editing?: boolean;
    manage?: boolean;
    /** Being dragged. */
    held?: boolean;
    /** Not on a dashboard: it can be put on one, but not changed here. */
    loose?: boolean;
    /** Murphy can be asked about it. */
    ai?: boolean;
    /** How big one square of the grid is, to know what a drag of the corner comes to. */
    cell?: { w: number; h: number };
    /** On the screen when the page opens, so there's no need to wait and see. */
    first?: boolean;
    /** What it said last time. */
    before?: Said | null;
}>();

const emit = defineEmits<{
    grab: [event: PointerEvent];
    move: [by: number];
    size: [size: { w: number; h: number }];
    edit: [];
    copy: [];
    remove: [];
    alert: [];
    keep: [];
    zoom: [from: number, to: number];
    pick: [names: (string | null)[]];
}>();

const box = useTemplateRef<HTMLElement>('box');
const near = ref(first);
const seen = ref(first);
for (const [is, rootMargin] of [
    [near, '1000px'],
    [seen, '250px'],
] as const) {
    const { stop } = useIntersectionObserver(
        box,
        (entries) => {
            if (!entries.some((one) => one.isIntersecting)) return;
            is.value = true;
            stop();
        },
        { rootMargin },
    );
}

const source = computed(() =>
    sources.find((one) => one.key === tile.query?.source),
);
const { said, error, loading, refresh } = useAnswer(
    () =>
        tile.kind === 'chart' && tile.query && near.value
            ? {
                  query: tile.query,
                  ...(tile.range ? { range: tile.range } : when),
                  filters: given(filters),
              }
            : null,
    60,
    () => before,
);
watch(
    () => tick,
    () => {
        if (near.value && document.visibilityState === 'visible') refresh();
    },
);

const title = computed(
    () =>
        tile.title ||
        (said.value
            ? titleOf(said.value.answer, source.value)
            : tile.query
              ? titleOf(
                    {
                        figures: tile.query.show.map((key) =>
                            figureOf(source.value, key),
                        ),
                        by: tile.query.by,
                    },
                    source.value,
                )
              : ''),
);
/** What makes this chart different from the rest of the page. */
const meta = computed(() => {
    const list = [];
    if (tile.range) {
        list.push(lastOf(tile.range));
    }
    if (said.value?.left.length) {
        list.push(
            trans('not filtered by :fields', {
                fields: said.value.left
                    .map((key) => midway(named(key)))
                    .join(', '),
            }),
        );
    }

    return list.join(' · ');
});
const alertable = computed(
    () =>
        tile.kind === 'chart' &&
        !!tile.query &&
        !figureOf(source.value, tile.query.show[0]).spread,
);

function named(field: string): string {
    return fieldName(
        sources.find((one) => one.fields.some((each) => each.key === field)),
        field,
    );
}

/** A note, with its links made into links. */
const parts = computed(() =>
    (tile.text ?? '')
        .split(/(https?:\/\/[^\s<>"')\]]+)/g)
        .filter((one) => one !== '')
        .map((text) => ({ text, link: /^https?:\/\//.test(text) })),
);

const explaining = ref(false);
/** With what the page is filtered by in it, as far as this chart has the fields. */
const narrowed = computed<Query | null>(() =>
    said.value
        ? {
              ...said.value.query,
              where: [
                  ...said.value.query.where,
                  ...given(filters).filter(
                      (one) => !said.value?.left.includes(one.field),
                  ),
              ],
          }
        : null,
);
/** Where a chart has a time of its own, that's what it shows. */
const covers = computed<When>(() =>
    tile.range ? { range: tile.range } : when,
);

function explore(): void {
    if (!said.value) return;
    router.visit(
        exploreHref(said.value.full, covers.value, tile.chart ?? 'line'),
    );
}

const least = computed(() =>
    tile.kind === 'note' || tile.chart === 'number'
        ? { w: 2, h: tile.kind === 'note' ? 1 : 2 }
        : { w: 3, h: 3 },
);

function clamp(w: number, h: number): { w: number; h: number } {
    return {
        w: Math.max(least.value.w, Math.min(12, Math.round(w))),
        h: Math.max(least.value.h, Math.min(12, Math.round(h))),
    };
}

function resize(event: PointerEvent): void {
    event.preventDefault();
    const handle = event.currentTarget as HTMLElement;
    handle.setPointerCapture(event.pointerId);
    const from = { x: event.clientX, y: event.clientY, w: tile.w, h: tile.h };
    const move = (e: PointerEvent): void => {
        const next = clamp(
            from.w + (e.clientX - from.x) / cell.w,
            from.h + (e.clientY - from.y) / cell.h,
        );
        if (next.w !== tile.w || next.h !== tile.h) emit('size', next);
    };
    const stop = (): void => {
        handle.removeEventListener('pointermove', move);
        handle.removeEventListener('pointerup', stop);
        handle.removeEventListener('pointercancel', stop);
    };
    handle.addEventListener('pointermove', move);
    handle.addEventListener('pointerup', stop);
    handle.addEventListener('pointercancel', stop);
}

function keyed(event: KeyboardEvent): void {
    const [x, y] = {
        ArrowLeft: [-1, 0],
        ArrowRight: [1, 0],
        ArrowUp: [0, -1],
        ArrowDown: [0, 1],
    }[event.key] ?? [0, 0];
    if (!x && !y) return;
    event.preventDefault();
    if (event.shiftKey) emit('size', clamp(tile.w + x, tile.h + y));
    else emit('move', x || y);
}
</script>

<template>
    <section
        ref="box"
        class="group/tile relative flex min-w-0 flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-tray bg-surface-tray-panel shadow-card contain-content"
        :class="{
            'opacity-40 outline-1 outline-offset-2 outline-(--ds-ring) outline-dashed':
                held,
        }"
        :aria-label="title || undefined"
        :aria-busy="loading"
    >
        <header
            v-if="title || editing"
            class="flex h-9 shrink-0 items-center gap-1.5 pr-1.5"
            :class="editing ? 'pl-1.5' : 'pl-3.5'"
        >
            <button
                v-if="editing"
                type="button"
                class="flex size-6 shrink-0 cursor-grab touch-none items-center justify-center rounded-[6px] text-fg-muted hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) active:cursor-grabbing"
                :aria-label="
                    $t(
                        'Move :name. Arrow keys move it, Shift and arrow keys resize it.',
                        { name: title || $t('note') },
                    )
                "
                @pointerdown="emit('grab', $event)"
                @keydown="keyed"
            >
                <GripVertical class="size-3.5" :stroke-width="1.8" />
            </button>
            <h2
                class="truncate text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                :title="title"
            >
                {{ title }}
            </h2>
            <IconTip v-if="tile.about && !editing" :label="tile.about" stays>
                <button
                    type="button"
                    class="flex size-5 shrink-0 cursor-help items-center justify-center rounded-[5px] text-fg-faint transition-colors hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :aria-label="$t('What :name shows', { name: title })"
                >
                    <Info class="size-3.5" :stroke-width="1.8" />
                </button>
            </IconTip>
            <span
                v-if="meta"
                class="min-w-0 truncate text-[12px]/5 text-fg-muted"
                :title="meta"
                >{{ meta }}</span
            >
            <span class="flex-1" />
            <DropdownMenu v-if="editing || tile.kind === 'chart'">
                <DropdownMenuTrigger as-child>
                    <button
                        type="button"
                        class="flex size-6 shrink-0 cursor-pointer items-center justify-center rounded-[6px] text-fg-muted transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-surface-hover"
                        :aria-label="
                            $t('More for :name', { name: title || $t('note') })
                        "
                    >
                        <Ellipsis class="size-4" :stroke-width="1.8" />
                    </button>
                </DropdownMenuTrigger>
                <DropdownMenuContent align="end" class="min-w-44">
                    <template v-if="editing">
                        <DropdownMenuItem @select="emit('edit')">
                            <Pencil />{{ $t('Edit') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem @select="emit('copy')">
                            <Copy />{{ $t('Copy') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem @select="emit('move', -1)">
                            <ArrowLeft />{{ $t('Move back') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem @select="emit('move', 1)">
                            <ArrowRight />{{ $t('Move on') }}
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            variant="destructive"
                            @select="emit('remove')"
                        >
                            <Trash2 />{{ $t('Remove') }}
                        </DropdownMenuItem>
                    </template>
                    <template v-else>
                        <DropdownMenuItem
                            :disabled="!said"
                            @select="explaining = true"
                        >
                            <Lightbulb />{{ $t('Explain') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem :disabled="!said" @select="explore">
                            <Search />{{ $t('Open in Explore') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="manage && loose"
                            @select="emit('keep')"
                        >
                            <LayoutGrid />{{ $t('Add to a dashboard') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="manage && alertable"
                            @select="emit('alert')"
                        >
                            <Bell />{{ $t('Add an alert') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            :disabled="!said"
                            @select="said && download(said.answer, title)"
                        >
                            <Download />{{ $t('Download as CSV') }}
                        </DropdownMenuItem>
                        <template v-if="manage && !loose">
                            <DropdownMenuSeparator />
                            <DropdownMenuItem @select="emit('edit')">
                                <Pencil />{{ $t('Edit chart') }}
                            </DropdownMenuItem>
                        </template>
                    </template>
                </DropdownMenuContent>
            </DropdownMenu>
        </header>

        <p
            v-if="tile.kind === 'note'"
            class="min-h-0 flex-1 overflow-y-auto px-3.5 pb-3 text-[13px]/5 text-pretty whitespace-pre-line text-fg-secondary"
            :class="title || editing ? '' : 'pt-3'"
        >
            <template v-for="(part, i) in parts" :key="i"
                ><a
                    v-if="part.link"
                    :href="part.text"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="text-fg-primary underline decoration-(--dash-edge-row) underline-offset-2 hover:decoration-current"
                    >{{ part.text }}</a
                ><template v-else>{{ part.text }}</template></template
            >
        </p>
        <div
            v-else
            class="min-h-0 flex-1 pb-1.5 transition-opacity duration-150"
            :class="[
                loading && said ? 'opacity-60' : '',
                tile.chart === 'table' || tile.chart === 'list'
                    ? 'overflow-y-auto'
                    : '',
                editing ? 'pointer-events-none' : '',
            ]"
        >
            <ChartBody
                v-if="said && seen && !error"
                :answer="said.answer"
                :chart="tile.chart ?? 'line'"
                :source="source"
                :legend="tile.h > 2"
                @zoom="(from, to) => emit('zoom', from, to)"
                @pick="emit('pick', $event)"
            />
            <p
                v-else-if="error"
                class="flex h-full items-center justify-center px-4 text-center text-[13px]/5 text-pretty text-fg-muted"
            >
                {{ error.message || $t('This chart didn’t load.') }}
            </p>
            <ChartSkeleton v-else :chart="tile.chart" />
        </div>

        <button
            v-if="editing"
            type="button"
            tabindex="-1"
            class="absolute right-0 bottom-0 flex size-6 cursor-nwse-resize touch-none items-end justify-end p-1 text-fg-muted hover:text-fg-primary"
            :aria-label="$t('Resize')"
            @pointerdown="resize"
        >
            <svg viewBox="0 0 10 10" class="size-2.5" aria-hidden="true">
                <path
                    d="M9 1v5a3 3 0 0 1-3 3H1"
                    fill="none"
                    stroke="currentColor"
                    stroke-width="1.5"
                    stroke-linecap="round"
                />
            </svg>
        </button>
        <ExplainDialog
            v-if="said && narrowed"
            v-model:open="explaining"
            :title="title"
            :about="tile.about"
            :query="narrowed"
            :text="said.full"
            :when="covers"
            :source="source"
            :ai="ai"
        />
    </section>
</template>
