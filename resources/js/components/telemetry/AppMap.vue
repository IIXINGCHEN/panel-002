<script setup lang="ts">
import { useElementSize } from '@vueuse/core';
import { trans } from 'laravel-vue-i18n';
import { computed, ref, useTemplateRef } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import { show } from '@/components/explore/explore';
import type {
    AppLink,
    AppMap,
    AppNode,
} from '@/components/telemetry/telemetry';
import { errorShare, took } from '@/components/telemetry/telemetry';

const { map, app = null } = defineProps<{
    map: AppMap;
    /** The app the page is about. */
    app?: string | null;
}>();
const emit = defineEmits<{ open: [node: AppNode] }>();

const WIDE = 196;
const TALL = 56;
const BETWEEN = 18;
const EDGE = 20;

const box = useTemplateRef<HTMLElement>('box');
const { width } = useElementSize(box);
const near = ref<string | null>(null);
const over = ref<AppLink | null>(null);

/**
 * How far along each one goes: callers on the left of what they call. A
 * loop between two apps stops where it started.
 */
const ranks = computed(() => {
    const into = new Map<string, string[]>();
    for (const link of map.links) {
        into.set(link.to, [...(into.get(link.to) ?? []), link.from]);
    }
    const found = new Map<string, number>();
    const rank = (id: string, path: string[]): number => {
        const known = found.get(id);
        if (known !== undefined) return known;
        const from = (into.get(id) ?? []).filter((one) => !path.includes(one));
        const at = from.length
            ? Math.max(...from.map((one) => rank(one, [...path, id]))) + 1
            : 0;
        if (path.length === 0) found.set(id, at);

        return at;
    };
    for (const node of map.nodes) rank(node.id, []);

    return found;
});

type Spot = {
    x: number;
    y: number;
    tall: number;
    rank: number;
    node: AppNode | null;
};

const LANE = 14;

/**
 * Where everything goes. A line to something further on than the next column
 * gets a lane of its own through the ones between, so it never runs behind
 * a box and looks like it stops there.
 */
const placed = computed(() => {
    const used = [
        ...new Set(map.nodes.map((node) => ranks.value.get(node.id) ?? 0)),
    ].sort((a, b) => a - b);
    const columnOf = (id: string): number =>
        used.indexOf(ranks.value.get(id) ?? 0);

    const columns: { key: string; node: AppNode | null }[][] = used.map(
        () => [],
    );
    for (const node of map.nodes) {
        columns[columnOf(node.id)].push({ key: node.id, node });
    }
    /** Each link as the stops it makes. */
    const routes = map.links.map((link) => {
        const from = columnOf(link.from);
        const to = columnOf(link.to);
        const stops = [link.from];
        for (let i = from + 1; i < to; i++) {
            const key = `${link.from} ${link.to} ${i}`;
            columns[i].push({ key, node: null });
            stops.push(key);
        }

        return { link, stops: [...stops, link.to] };
    });

    const before = new Map<string, string[]>();
    const after = new Map<string, string[]>();
    for (const { stops } of routes) {
        for (let i = 1; i < stops.length; i++) {
            before.set(stops[i], [
                ...(before.get(stops[i]) ?? []),
                stops[i - 1],
            ]);
            after.set(stops[i - 1], [
                ...(after.get(stops[i - 1]) ?? []),
                stops[i],
            ]);
        }
    }

    // Beside what they're joined to, back and forth a few times, so lines cross as little as they can.
    const at = new Map<string, number>();
    const settle = (column: (typeof columns)[number]): void =>
        column.forEach((one, i) => at.set(one.key, (i + 0.5) / column.length));
    columns[0]?.sort((a, b) => (b.node?.calls ?? 0) - (a.node?.calls ?? 0));
    columns.forEach(settle);
    const line = (
        column: (typeof columns)[number],
        joined: Map<string, string[]>,
    ): void => {
        const middle = new Map(
            column.map((one) => {
                const to = (joined.get(one.key) ?? []).map(
                    (key) => at.get(key) ?? 0.5,
                );

                return [
                    one.key,
                    to.length
                        ? to.reduce((sum, y) => sum + y, 0) / to.length
                        : (at.get(one.key) ?? 0.5),
                ];
            }),
        );
        column.sort(
            (a, b) => (middle.get(a.key) ?? 0) - (middle.get(b.key) ?? 0),
        );
        settle(column);
    };
    for (let round = 0; round < 4; round++) {
        for (let i = 1; i < columns.length; i++) line(columns[i], before);
        for (let i = columns.length - 2; i >= 0; i--) line(columns[i], after);
    }

    const heights = columns.map((column) =>
        column.reduce(
            (sum, one) => sum + (one.node ? TALL : LANE) + BETWEEN,
            -BETWEEN,
        ),
    );
    const height = Math.max(TALL, ...heights) + EDGE * 2;
    const count = columns.length;
    const gap =
        count > 1
            ? Math.max(
                  84,
                  Math.min(
                      260,
                      (width.value - EDGE * 2 - count * WIDE) / (count - 1),
                  ),
              )
            : 0;
    const across = count * WIDE + (count - 1) * gap + EDGE * 2;
    const left = Math.max(0, (width.value - across) / 2);

    const spots = new Map<string, Spot>();
    columns.forEach((column, rank) => {
        let y = (height - heights[rank]) / 2;
        for (const { key, node } of column) {
            const tall = node ? TALL : LANE;
            spots.set(key, {
                x: left + EDGE + rank * (WIDE + gap),
                y,
                tall,
                rank,
                node,
            });
            y += tall + BETWEEN;
        }
    });

    return { spots, routes, height, across: Math.max(across, width.value) };
});

const boxes = computed(() =>
    [...placed.value.spots].flatMap(([id, spot]) =>
        spot.node ? [{ id, spot, node: spot.node }] : [],
    ),
);

const lines = computed(() => {
    const most = Math.log10(Math.max(10, ...map.links.map((one) => one.calls)));

    return placed.value.routes.map(({ link, stops }) => {
        const points = stops.map((key) => {
            const spot = placed.value.spots.get(key)!;

            return { x: spot.x, y: spot.y + spot.tall / 2 };
        });
        let path = `M${points[0].x + WIDE},${points[0].y}`;
        for (let i = 1; i < points.length; i++) {
            const last = i === points.length - 1;
            const x1 = points[i - 1].x + WIDE;
            const x2 = points[i].x - (last ? 7 : 0);
            const bend = Math.max(36, Math.abs(x2 - x1) / 2);
            path += ` C${x1 + bend},${points[i - 1].y} ${x2 - bend},${points[i].y} ${x2},${points[i].y}`;
            // Straight across the column it's only passing through.
            if (!last) path += ` H${points[i].x + WIDE}`;
        }
        const end = points[points.length - 1];
        const start = points[points.length - 2];

        return {
            key: `${link.from} ${link.to}`,
            link,
            path,
            width: 1 + (2.5 * Math.log10(Math.max(1, link.calls))) / most,
            failing: link.calls > 0 && link.errors / link.calls >= 0.01,
            x: (start.x + WIDE + end.x) / 2,
            y: (start.y + end.y) / 2,
        };
    });
});

const tip = computed(() => {
    const line = lines.value.find((one) => one.link === over.value);
    if (!line) return null;
    const { link } = line;

    return {
        x: line.x,
        y: line.y,
        title: trans(':from to :to', {
            from: nameOf(link.from),
            to: nameOf(link.to),
        }),
        calls:
            link.calls === 1
                ? trans('1 call')
                : trans(':count calls', { count: show(link.calls, 'count') }),
        errors: link.errors
            ? trans(':share failed', { share: share(link) })
            : null,
        p95: trans('95% within :time', { time: took(link.p95) }),
    };
});

function nameOf(id: string): string {
    return map.nodes.find((one) => one.id === id)?.name ?? '';
}

function share(one: { calls: number; errors: number }): string {
    return errorShare({
        requests: one.calls,
        errors: one.errors,
        p50: null,
        p95: null,
    });
}

function touches(link: AppLink): boolean {
    if (over.value) return over.value === link;

    return (
        near.value === null ||
        link.from === near.value ||
        link.to === near.value
    );
}

function lit(node: AppNode): boolean {
    if (over.value) {
        return over.value.from === node.id || over.value.to === node.id;
    }

    return (
        near.value === null ||
        near.value === node.id ||
        map.links.some(
            (link) =>
                (link.from === near.value && link.to === node.id) ||
                (link.to === near.value && link.from === node.id),
        )
    );
}
</script>

<template>
    <div ref="box" class="relative overflow-x-auto">
        <div
            class="relative"
            :style="{
                width: `${placed.across}px`,
                height: `${placed.height}px`,
            }"
        >
            <svg
                class="absolute inset-0"
                :width="placed.across"
                :height="placed.height"
                aria-hidden="true"
            >
                <defs>
                    <marker
                        v-for="kind in ['fine', 'failing']"
                        :id="`map-arrow-${kind}`"
                        :key="kind"
                        viewBox="0 0 8 8"
                        refX="2"
                        refY="4"
                        markerWidth="8"
                        markerHeight="8"
                        markerUnits="userSpaceOnUse"
                        orient="auto"
                    >
                        <path
                            d="M1 1 7 4 1 7Z"
                            :class="
                                kind === 'failing'
                                    ? 'fill-(--dash-down)'
                                    : 'fill-fg-faint'
                            "
                        />
                    </marker>
                </defs>
                <g
                    v-for="line in lines"
                    :key="line.key"
                    class="transition-opacity duration-150"
                    :class="touches(line.link) ? '' : 'opacity-20'"
                    @pointerenter="over = line.link"
                    @pointerleave="over = null"
                >
                    <path
                        :d="line.path"
                        fill="none"
                        :stroke-width="line.width"
                        stroke-linecap="round"
                        :class="
                            line.failing
                                ? 'stroke-(--dash-down)'
                                : 'stroke-fg-faint'
                        "
                        :marker-end="`url(#map-arrow-${line.failing ? 'failing' : 'fine'})`"
                    />
                    <path
                        :d="line.path"
                        fill="none"
                        stroke="transparent"
                        stroke-width="14"
                    />
                </g>
            </svg>
            <button
                v-for="{ id, spot, node } in boxes"
                :key="id"
                type="button"
                class="absolute flex cursor-pointer items-center gap-2.5 rounded-[10px] border-[0.5px] border-edge-control bg-surface-control px-3 text-left shadow-card transition-opacity duration-150 hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                :class="[
                    lit(node) ? '' : 'opacity-35',
                    app !== null && id === `app:${app}`
                        ? 'outline-1 outline-(--ds-ring)'
                        : '',
                ]"
                :style="{
                    left: `${spot.x}px`,
                    top: `${spot.y}px`,
                    width: `${WIDE}px`,
                    height: `${TALL}px`,
                }"
                @pointerenter="near = id"
                @pointerleave="near = null"
                @focus="near = id"
                @blur="near = null"
                @click="emit('open', node)"
            >
                <BrandLogo :name="node.name" :size="18" :titled="false" />
                <span class="flex min-w-0 flex-col">
                    <span
                        class="truncate text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                        :title="node.name"
                        >{{ node.name }}</span
                    >
                    <span
                        class="truncate text-[12px]/4 text-fg-tertiary tabular-nums"
                    >
                        <template v-if="node.calls"
                            >{{ show(node.calls, 'count') }} ·
                            <span
                                v-if="node.errors / node.calls >= 0.01"
                                class="text-status-down"
                                >{{
                                    $t(':share failed', {
                                        share: share(node),
                                    })
                                }}</span
                            ><template v-else>{{
                                took(node.p95)
                            }}</template></template
                        >
                        <template v-else>{{ $t('No requests in') }}</template>
                    </span>
                </span>
            </button>
            <div
                v-if="tip"
                class="explore-tip pointer-events-none"
                :style="{
                    left: `${tip.x}px`,
                    top: `${tip.y}px`,
                    transform: 'translate(-50%, calc(-100% - 10px))',
                }"
            >
                <p class="font-medium text-fg-primary">{{ tip.title }}</p>
                <p class="text-fg-secondary">{{ tip.calls }}</p>
                <p v-if="tip.errors" class="text-status-down">
                    {{ tip.errors }}
                </p>
                <p class="text-fg-secondary">{{ tip.p95 }}</p>
            </div>
        </div>
    </div>
</template>
