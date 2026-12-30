<script setup lang="ts">
import { Link, router } from '@inertiajs/vue3';
import { DatabaseBackup, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import {
    nodeName,
    ago,
    kindLabels,
    linkSettings,
    nodeLogo,
    nodeSoftware,
    softwareName,
} from './format';
import NodeMenuItems from './NodeMenuItems.vue';
import type {
    MachineGroup,
    NodeKind,
    NodeLink,
    ProjectLink,
    ProjectNode,
} from './types';

const {
    groups,
    links,
    canManage = false,
    busy = false,
    resourceKinds = [],
    canDeploy = true,
    emptyTitle,
} = defineProps<{
    groups: MachineGroup[];
    links: ProjectLink[];
    canManage?: boolean;
    busy?: boolean;
    resourceKinds?: { kind: Exclude<NodeKind, 'app'>; template: string }[];
    canDeploy?: boolean;
    emptyTitle: string;
}>();

const emit = defineEmits<{
    settings: [node: ProjectNode];
    connect: [app: ProjectNode, resource: ProjectNode];
    disconnect: [link: ProjectLink];
    remove: [node: ProjectNode];
    delete: [node: ProjectNode];
    addApp: [];
    addExisting: [];
    addResource: [kind: Exclude<NodeKind, 'app'>];
}>();

const { isNew } = useDashboardDesign();

const nodes = computed(() => groups.flatMap((g) => g.nodes));
const nodeById = computed(() => new Map(nodes.value.map((n) => [n.id, n])));
const left = computed(() =>
    groups.filter((g) => g.nodes.some((n) => n.kind === 'app')),
);
const right = computed(() =>
    groups.filter((g) => !g.nodes.some((n) => n.kind === 'app')),
);
const resources = computed(() => nodes.value.filter((n) => n.kind !== 'app'));

const summary = computed(() => {
    const services =
        nodes.value.length === 1
            ? trans('1 service')
            : trans(':count services', { count: String(nodes.value.length) });
    const machines =
        groups.length === 1
            ? trans('1 machine')
            : trans(':count machines', { count: String(groups.length) });

    return trans(':services on :machines', { services, machines });
});

function linksOf(node: ProjectNode): NodeLink[] {
    return links
        .filter((l) =>
            node.kind === 'app' ? l.app === node.id : l.resource === node.id,
        )
        .map((link) => ({
            link,
            other: nodeById.value.get(
                node.kind === 'app' ? link.resource : link.app,
            ),
        }));
}

function unlinked(app: ProjectNode): ProjectNode[] {
    if (app.kind !== 'app') return [];
    const used = new Set(
        links.filter((l) => l.app === app.id).map((l) => l.resource),
    );

    return resources.value.filter((r) => !used.has(r.id));
}

function linked(a: ProjectNode, b: ProjectNode): boolean {
    return links.some(
        (l) =>
            (l.app === a.id && l.resource === b.id) ||
            (l.app === b.id && l.resource === a.id),
    );
}

function gapBefore(group: MachineGroup, index: number): string | undefined {
    if (index === 0) return undefined;

    return linked(group.nodes[index - 1], group.nodes[index]) ? '54px' : '16px';
}

function sub(node: ProjectNode): string {
    const software = nodeSoftware(node);
    if (node.kind === 'app') {
        return node.domain ? `${software} · ${node.domain}` : software;
    }

    return node.port ? `${software} · :${node.port}` : software;
}

// A card says what it is, or what's wrong with it. An offline machine says so itself, once.
function troubled(node: ProjectNode): boolean {
    return !node.machine.offline && node.state !== 'live';
}

function cardLine(node: ProjectNode): string {
    if (!troubled(node)) return sub(node);
    const labels = {
        live: 'Running',
        deploying: 'Deploying',
        pending: 'Not running yet',
        stopped: 'Stopped',
        down: 'Its deploy failed',
    } as const;

    return trans(labels[node.state]);
}

function cardTone(node: ProjectNode): string {
    if (!troubled(node) || node.state === 'stopped') return 'text-fg-tertiary';

    return node.state === 'down'
        ? 'text-status-down'
        : node.state === 'deploying'
          ? 'text-status-deploying'
          : 'text-status-pending';
}

function dataLabel(node: ProjectNode): string {
    if (!node.data) return '';
    if (node.data.state === 'copied') {
        return trans('Data copied :when', { when: ago(node.data.at) });
    }
    if (node.data.state === 'copying') return trans('Copying data…');
    if (node.data.state === 'waiting') return trans('Data copy waiting');

    return node.data.error ?? trans('Couldn’t copy data');
}

function memberTitle(group: MachineGroup): string | undefined {
    if (!group.member) return undefined;
    const labels = {
        pending: 'Joining',
        up: 'On the network',
        failed: 'Couldn’t join',
        offline: 'Offline',
    } as const;

    return group.member.error ?? trans(labels[group.member.state]);
}

const memberTone: Record<string, string> = {
    pending: 'text-status-deploying',
    failed: 'text-status-down',
    offline: 'text-status-down',
};

const viewport = useTemplateRef<HTMLElement>('viewport');
const content = useTemplateRef<HTMLElement>('content');
const cards = new Map<number, HTMLElement>();
const scale = ref(1);
const offset = ref({ x: 0, y: 0 });
const natural = ref({ width: 0, height: 0 });
const touched = ref(false);

type Wire = {
    id: number;
    /** The two services it joins. */
    ends: [number, number];
    d: string;
    state: ProjectLink['state'];
    from: { x: number; y: number };
    to: { x: number; y: number };
    label: string;
    labelAt: { x: number; y: number };
    /** Where the label goes when it's the service being pointed at, not the database. */
    farLabelAt?: { x: number; y: number };
    start: boolean;
    error: string | null;
};
const wires = ref<Wire[]>([]);

// The setting each line carries shows when you point at one of its ends, or when it failed.
const pointed = ref<number | null>(null);
const lit = (wire: Wire) =>
    pointed.value !== null && wire.ends.includes(pointed.value);
const labelled = computed(() =>
    wires.value
        .filter((wire) => wire.label && (wire.state === 'failed' || lit(wire)))
        .map((wire) => ({
            ...wire,
            labelAt:
                wire.farLabelAt && wire.ends[0] === pointed.value
                    ? wire.farLabelAt
                    : wire.labelAt,
        })),
);
// Lines share their way, so the ones pointed at are drawn last, over the others.
const drawn = computed(() =>
    isNew.value
        ? [...wires.value].sort((a, b) => Number(lit(a)) - Number(lit(b)))
        : wires.value,
);

function cardRef(id: number) {
    return (el: unknown) => {
        if (el instanceof HTMLElement) cards.set(id, el);
        else cards.delete(id);
    };
}

type Box = {
    left: number;
    top: number;
    right: number;
    bottom: number;
    cx: number;
    cy: number;
};

function box(el: HTMLElement, origin: DOMRect): Box {
    const r = el.getBoundingClientRect();
    const s = scale.value;
    const left = (r.left - origin.left) / s;
    const top = (r.top - origin.top) / s;
    const width = r.width / s;
    const height = r.height / s;

    return {
        left,
        top,
        right: left + width,
        bottom: top + height,
        cx: left + width / 2,
        cy: top + height / 2,
    };
}

type Side = 'left' | 'right' | 'top' | 'bottom';
type Route = 'straight' | 'bracket';

/** Along, up or down the lane at x, then along again, with rounded corners. */
function lanePath(
    from: { x: number; y: number },
    x: number,
    to: { x: number; y: number },
): string {
    const dy = to.y - from.y;
    if (Math.abs(dy) < 1 && (to.x - x) * (x - from.x) > 0)
        return `M ${from.x} ${from.y} H ${to.x}`;
    const r = Math.min(10, Math.abs(dy) / 2);
    const down = dy > 0 ? r : -r;
    const on = to.x > x ? r : -r;

    return `M ${from.x} ${from.y} H ${x - r} Q ${x} ${from.y} ${x} ${from.y + down} V ${to.y - down} Q ${x} ${to.y} ${x + on} ${to.y} H ${to.x}`;
}

type Plan = {
    link: ProjectLink;
    a: Box;
    r: Box;
    from: Side;
    to: Side;
    route: Route;
};

// Databases used by the same services share one lane, so six apps on a database and a cache are one
// line that branches at each end, not twelve that cross. Neighbours on a machine join directly.
function lanes(plans: Plan[]): Wire[] {
    const direct = (plan: Plan) =>
        (plan.from === 'top' || plan.from === 'bottom') &&
        Math.abs(
            plan.from === 'top'
                ? plan.a.top - plan.r.bottom
                : plan.r.top - plan.a.bottom,
        ) <= 60;
    const users = new Map<number, number[]>();
    for (const { link } of plans.filter((plan) => !direct(plan)))
        users.set(link.resource, [
            ...(users.get(link.resource) ?? []),
            link.app,
        ]);
    const laneOf = (plan: Plan) =>
        `${plan.r.left < plan.a.right ? 'back' : 'on'}:${(users.get(plan.link.resource) ?? []).sort((a, b) => a - b).join()}`;

    const routed = plans.filter((plan) => !direct(plan));
    const keys = [...new Set(routed.map(laneOf))].sort((a, b) =>
        a.startsWith('back') === b.startsWith('back')
            ? 0
            : a.startsWith('back')
              ? -1
              : 1,
    );
    const start = Math.max(0, ...routed.map((plan) => plan.a.right)) + 24;
    const ahead = routed
        .filter((plan) => plan.r.left >= plan.a.right)
        .map((plan) => plan.r.left - 24);
    const end = Math.max(start, ahead.length ? Math.min(...ahead) : start + 60);
    const step = Math.min(18, (end - start) / Math.max(1, keys.length));
    const laneX = (key: string) =>
        (start + end) / 2 + (keys.indexOf(key) - (keys.length - 1) / 2) * step;

    const exits = new Map<number, string[]>();
    for (const key of keys)
        for (const plan of routed.filter((item) => laneOf(item) === key)) {
            const list = exits.get(plan.link.app) ?? [];
            if (!list.includes(key)) exits.set(plan.link.app, [...list, key]);
        }

    return [...plans]
        .sort(
            (p, q) =>
                Number(p.link.state === 'applied') -
                Number(q.link.state === 'applied'),
        )
        .map((plan) => {
            const { link, a, r } = plan;
            const resource = nodeById.value.get(link.resource);
            const shared = {
                id: link.id,
                ends: [link.app, link.resource] as [number, number],
                state: link.state,
                label:
                    link.env[0] ??
                    (resource?.template
                        ? linkSettings[resource.template]
                        : '') ??
                    '',
                start: false,
                error: link.error,
            };
            if (direct(plan)) {
                const from = {
                    x: a.cx,
                    y: plan.from === 'top' ? a.top : a.bottom,
                };
                const to = {
                    x: r.cx,
                    y: plan.from === 'top' ? r.bottom : r.top,
                };

                return {
                    ...shared,
                    from,
                    to,
                    d: `M ${from.x} ${from.y} L ${to.x} ${to.y}`,
                    labelAt: { x: from.x, y: (from.y + to.y) / 2 },
                };
            }
            const key = laneOf(plan);
            const own = exits.get(link.app) ?? [key];
            const gap = Math.min(
                12,
                (a.bottom - a.top - 20) / Math.max(1, own.length - 1),
            );
            const x = laneX(key);
            const from = {
                x: a.right,
                y: a.cy + (own.indexOf(key) - (own.length - 1) / 2) * gap,
            };
            const to = { x: r.left < a.right ? r.right : r.left, y: r.cy };

            return {
                ...shared,
                from,
                to,
                d: lanePath(from, x, to),
                start: true,
                labelAt: { x: from.x + 6, y: from.y },
                farLabelAt: { x: Math.min(x, to.x) + 12, y: to.y },
            };
        });
}

function measure(): void {
    const root = content.value;
    if (!root) return;
    const origin = root.getBoundingClientRect();
    natural.value = {
        width: root.offsetWidth,
        height: root.offsetHeight,
    };

    const machineOf = new Map(
        groups.flatMap((g) => g.nodes.map((n) => [n.id, g.id] as const)),
    );
    const plans = links.flatMap((link) => {
        const appEl = cards.get(link.app);
        const resEl = cards.get(link.resource);
        if (!appEl || !resEl) return [];
        const a = box(appEl, origin);
        const r = box(resEl, origin);
        let from: Side;
        let to: Side;
        let route: Route = 'straight';
        const group = groups.find((g) => g.id === machineOf.get(link.app));
        const gap = group
            ? Math.abs(
                  group.nodes.findIndex((n) => n.id === link.app) -
                      group.nodes.findIndex((n) => n.id === link.resource),
              )
            : 0;
        if (
            machineOf.get(link.app) === machineOf.get(link.resource) &&
            gap > 1
        ) {
            [from, to, route] = ['right', 'right', 'bracket'];
        } else if (
            machineOf.get(link.app) === machineOf.get(link.resource) ||
            (r.left < a.right && r.right > a.left)
        ) {
            [from, to] =
                r.top >= a.bottom ? ['bottom', 'top'] : ['top', 'bottom'];
        } else {
            [from, to] =
                r.left >= a.right ? ['right', 'left'] : ['left', 'right'];
        }

        return [{ link, a, r, from, to, route }];
    });

    if (isNew.value) {
        wires.value = lanes(plans);
        return;
    }

    const spread = new Map<string, number>();
    const ends = (
        key: (p: (typeof plans)[number]) => string,
        along: (p: (typeof plans)[number]) => number,
        tag: string,
    ) => {
        const buckets = new Map<string, typeof plans>();
        for (const plan of plans) {
            const k = key(plan);
            buckets.set(k, [...(buckets.get(k) ?? []), plan]);
        }
        for (const bucket of buckets.values()) {
            bucket
                .sort((p, q) => along(p) - along(q))
                .forEach((plan, i) =>
                    spread.set(
                        `${tag}${plan.link.id}`,
                        (i - (bucket.length - 1) / 2) * 16,
                    ),
                );
        }
    };
    ends(
        (p) => `${p.link.app}:${p.from}`,
        (p) => (p.from === 'left' || p.from === 'right' ? p.r.cy : p.r.cx),
        'a',
    );
    ends(
        (p) => `${p.link.resource}:${p.to}`,
        (p) => (p.to === 'left' || p.to === 'right' ? p.a.cy : p.a.cx),
        'r',
    );

    const point = (b: Box, side: Side, shift: number) =>
        side === 'left'
            ? { x: b.left, y: b.cy + shift }
            : side === 'right'
              ? { x: b.right, y: b.cy + shift }
              : side === 'top'
                ? { x: b.cx + shift, y: b.top }
                : { x: b.cx + shift, y: b.bottom };

    const ordered = [...plans].sort(
        (p, q) =>
            Number(p.link.state === 'applied') -
            Number(q.link.state === 'applied'),
    );
    wires.value = ordered.map(({ link, a, r, from, to, route }) => {
        const p1 = point(a, from, spread.get(`a${link.id}`) ?? 0);
        const p2 = point(r, to, spread.get(`r${link.id}`) ?? 0);
        const horizontal = from === 'left' || from === 'right';
        let d: string;
        let labelAt = { x: (p1.x + p2.x) / 2, y: (p1.y + p2.y) / 2 };
        let start = false;
        if (route === 'bracket') {
            const edge = Math.max(p1.x, p2.x) + 48;
            d = `M ${p1.x} ${p1.y} C ${edge} ${p1.y} ${edge} ${p2.y} ${p2.x} ${p2.y}`;
            labelAt = { x: Math.max(p1.x, p2.x) + 42, y: labelAt.y };
            start = true;
        } else if (horizontal) {
            const dx =
                Math.max(24, Math.abs(p2.x - p1.x) * 0.27) *
                (p2.x >= p1.x ? 1 : -1);
            d = `M ${p1.x} ${p1.y} C ${p1.x + dx} ${p1.y} ${p2.x - dx} ${p2.y} ${p2.x} ${p2.y}`;
        } else if (Math.abs(p1.x - p2.x) < 0.5) {
            d = `M ${p1.x} ${p1.y} L ${p2.x} ${p2.y}`;
        } else {
            const dy = Math.abs(p2.y - p1.y) * 0.4 * (p2.y >= p1.y ? 1 : -1);
            d = `M ${p1.x} ${p1.y} C ${p1.x} ${p1.y + dy} ${p2.x} ${p2.y - dy} ${p2.x} ${p2.y}`;
        }
        const resource = nodeById.value.get(link.resource);

        return {
            id: link.id,
            ends: [link.app, link.resource],
            d,
            state: link.state,
            from: p1,
            to: p2,
            label:
                link.env[0] ??
                (resource?.template ? linkSettings[resource.template] : '') ??
                '',
            labelAt,
            start,
            error: link.error,
        };
    });
}

const viewportHeight = computed(() =>
    isNew.value
        ? Math.min(
              720,
              Math.ceil(
                  natural.value.height *
                      (touched.value ? fitted.value : scale.value),
              ),
          )
        : Math.min(560, Math.max(279, Math.ceil(natural.value.height))),
);

// The new dashboard opens with the whole map in view, unless that would make it too small to read.
const fitted = ref(1);
const overflows = computed(
    () =>
        touched.value ||
        natural.value.height * fitted.value > 721 ||
        natural.value.width * fitted.value >
            (viewport.value?.clientWidth ?? Infinity) + 1,
);

function open(): void {
    const el = viewport.value;
    if (!el || !natural.value.width) return;
    fitted.value = Math.max(
        0.75,
        Math.min(
            1,
            el.clientWidth / natural.value.width,
            720 / natural.value.height,
        ),
    );
    scale.value = fitted.value;
    nextTick(centre);
}

function centre(): void {
    const el = viewport.value;
    if (!el) return;
    const s = scale.value;
    offset.value = {
        x: Math.round(
            Math.max(0, (el.clientWidth - natural.value.width * s) / 2),
        ),
        y: Math.round(
            Math.max(0, (el.clientHeight - natural.value.height * s) / 2),
        ),
    };
}

function fit(): void {
    const el = viewport.value;
    if (!el || !natural.value.width) return;
    scale.value = Math.max(
        0.4,
        Math.min(
            1,
            el.clientWidth / natural.value.width,
            el.clientHeight / natural.value.height,
        ),
    );
    touched.value = true;
    centre();
}

function zoom(step: number): void {
    const el = viewport.value;
    if (!el) return;
    const before = scale.value;
    const next =
        Math.round(Math.min(1.6, Math.max(0.4, before + step)) * 10) / 10;
    const cx = el.clientWidth / 2;
    const cy = el.clientHeight / 2;
    offset.value = {
        x: cx - ((cx - offset.value.x) / before) * next,
        y: cy - ((cy - offset.value.y) / before) * next,
    };
    scale.value = next;
    touched.value = true;
}

let drag: { x: number; y: number; ox: number; oy: number; id: number } | null =
    null;

function startPan(event: PointerEvent): void {
    if (event.button !== 0) return;
    if ((event.target as HTMLElement).closest('[data-map-item]')) return;
    drag = {
        x: event.clientX,
        y: event.clientY,
        ox: offset.value.x,
        oy: offset.value.y,
        id: event.pointerId,
    };
    viewport.value?.setPointerCapture(event.pointerId);
}

function pan(event: PointerEvent): void {
    if (!drag || drag.id !== event.pointerId) return;
    offset.value = {
        x: drag.ox + event.clientX - drag.x,
        y: drag.oy + event.clientY - drag.y,
    };
    touched.value = true;
}

function endPan(event: PointerEvent): void {
    if (!drag || drag.id !== event.pointerId) return;
    viewport.value?.releasePointerCapture(event.pointerId);
    drag = null;
}

function relayout(): void {
    nextTick(() => {
        measure();
        if (isNew.value && !touched.value) open();
        else if (!touched.value && scale.value === 1)
            offset.value = { x: 0, y: 0 };
    });
}

let observer: ResizeObserver | null = null;

watch(() => [groups, links], relayout, { deep: true });

onMounted(() => {
    relayout();
    observer = new ResizeObserver(relayout);
    if (viewport.value) observer.observe(viewport.value);
    watch(
        content,
        (el, old) => {
            if (old) observer?.unobserve(old);
            if (el) observer?.observe(el);
            relayout();
        },
        { immediate: true },
    );
});

onBeforeUnmount(() => observer?.disconnect());

const control =
    'flex h-6 cursor-pointer items-center justify-center rounded-[6px] border-[0.5px] border-edge-control bg-white px-2 text-[12px]/4 font-medium text-fg-tertiary transition-colors hover:text-fg-primary disabled:cursor-default disabled:opacity-50 dark:bg-(color:--dark-1d)';
const card =
    'flex h-[60px] w-[228px] items-center gap-2.5 rounded-[10px] border-[0.5px] border-(color:--light-dc) bg-white px-3 text-left shadow-[0_3px_4px_-2px_rgb(0_0_0/0.12),0_1px_2px_rgb(0_0_0/0.12)] transition-colors dark:border-(color:--dark-32) dark:bg-(color:--dark-1e) dark:shadow-[0_3px_4px_-2px_rgb(0_0_0/0.4),0_1px_2px_rgb(0_0_0/0.5)]';
const ghost =
    'flex h-[60px] w-[228px] cursor-pointer items-center justify-center gap-1.5 rounded-[10px] border border-dashed border-edge-strong text-[13px]/5 font-medium text-fg-muted transition-colors hover:border-edge-tile hover:text-fg-secondary disabled:pointer-events-none disabled:opacity-50';

defineExpose({ fit });
</script>

<template>
    <DashTray
        icon="projects-fill"
        :title="$t('Map')"
        :meta="nodes.length ? summary : null"
    >
        <template v-if="!isNew || overflows" #actions>
            <button
                type="button"
                :class="control"
                :disabled="!nodes.length"
                :aria-label="$t('Zoom out')"
                @click="zoom(-0.1)"
            >
                −
            </button>
            <button
                type="button"
                :class="control"
                :disabled="!nodes.length"
                :aria-label="$t('Zoom in')"
                @click="zoom(0.1)"
            >
                +
            </button>
            <button
                type="button"
                :class="control"
                :disabled="!nodes.length"
                @click="fit"
            >
                {{ $t('Fit') }}
            </button>
        </template>

        <div
            v-if="!nodes.length"
            class="flex min-h-[279px] flex-col items-center justify-center bg-[radial-gradient(circle,var(--map-dot)_0.75px,transparent_0.9px)] [background-size:20px_20px] px-6 py-10 text-center [--map-dot:rgb(0_0_0/0.1)] dark:[--map-dot:rgb(255_255_255/0.09)]"
        >
            <p class="text-[13px]/5 font-medium text-fg-primary">
                {{ emptyTitle }}
            </p>
            <p class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    $t(
                        'Start with an app you’ve deployed, then add a database, a cache or storage.',
                    )
                }}
            </p>
            <DashButton
                v-if="canManage"
                class="mt-4"
                :icon="Plus"
                :label="$t('Add an app')"
                @click="emit('addApp')"
            />
        </div>

        <div
            v-else
            ref="viewport"
            class="relative cursor-grab touch-none overflow-hidden select-none [--map-dot:rgb(0_0_0/0.1)] active:cursor-grabbing dark:[--map-dot:rgb(255_255_255/0.09)]"
            :style="{
                height: `${viewportHeight}px`,
                backgroundImage: isNew
                    ? undefined
                    : 'radial-gradient(circle, var(--map-dot) 0.75px, transparent 0.9px)',
                backgroundSize: `${20 * scale}px ${20 * scale}px`,
                backgroundPosition: `${offset.x}px ${offset.y}px`,
            }"
            @pointerdown="startPan"
            @pointermove="pan"
            @pointerup="endPan"
            @pointercancel="endPan"
        >
            <div
                ref="content"
                class="absolute top-0 left-0 flex w-max origin-top-left items-stretch gap-[177px] px-6 pt-[18px] pb-[17px]"
                :class="{ 'pt-6! pb-6!': isNew }"
                :style="{
                    transform: `translate(${offset.x}px, ${offset.y}px) scale(${scale})`,
                }"
            >
                <svg
                    class="pointer-events-none absolute top-0 left-0 overflow-visible"
                    :class="{ 'z-10': isNew }"
                    :width="natural.width"
                    :height="natural.height"
                    aria-hidden="true"
                >
                    <g v-for="wire in drawn" :key="wire.id">
                        <path
                            :d="wire.d"
                            fill="none"
                            stroke-width="1.2"
                            :stroke-dasharray="
                                wire.state === 'pending' ? '3 4' : undefined
                            "
                            :class="[
                                wire.state === 'failed'
                                    ? 'stroke-status-down'
                                    : wire.state === 'pending'
                                      ? 'animate-[dash-flow_1.4s_linear_infinite] stroke-status-deploying motion-reduce:animate-none'
                                      : lit(wire)
                                        ? 'stroke-dash-blue'
                                        : 'stroke-(color:--light-c4) dark:stroke-(color:--dark-4a)',
                            ]"
                        />
                        <circle
                            v-for="(p, i) in isNew ? [] : [wire.from, wire.to]"
                            :key="i"
                            :cx="p.x"
                            :cy="p.y"
                            r="2.5"
                            class="fill-[#b0b0b0] dark:fill-[#6a6a6a]"
                        />
                    </g>
                </svg>

                <div
                    v-for="(column, c) in [left, right]"
                    :key="c"
                    class="flex w-[270px] flex-col gap-5"
                    :class="{ 'justify-center': isNew }"
                >
                    <div
                        v-for="group in column"
                        :key="group.id"
                        class="relative flex flex-col justify-center rounded-[12px] px-[20.5px] pt-[35px]"
                        :class="
                            isNew
                                ? 'border-[0.5px] border-edge-tray bg-surface-tray pb-5'
                                : 'grow border border-dashed border-(color:--light-d4) bg-black/[0.01] pb-[15px] dark:border-(color:--dark-34) dark:bg-white/[0.01]'
                        "
                    >
                        <p
                            class="absolute top-2 left-[11px] flex items-center gap-1.5"
                            :title="memberTitle(group)"
                        >
                            <BrandLogo
                                :name="group.provider"
                                :size="12"
                                :fallback="false"
                            />
                            <span
                                class="text-[12px]/4 font-medium tracking-[-0.005em] text-fg-secondary"
                                >{{ group.name }}</span
                            >
                            <span
                                v-if="
                                    group.member && group.member.state !== 'up'
                                "
                                class="text-[12px]/4"
                                :class="memberTone[group.member.state]"
                                >{{ memberTitle(group) }}</span
                            >
                        </p>

                        <div
                            v-for="(node, i) in group.nodes"
                            :key="node.id"
                            :ref="cardRef(node.id)"
                            data-map-item
                            class="w-[228px]"
                            @pointerenter="pointed = node.id"
                            @pointerleave="pointed = null"
                            @focusin="pointed = node.id"
                            @focusout="pointed = null"
                            :style="{ marginTop: gapBefore(group, i) }"
                        >
                            <DropdownMenu v-if="canManage">
                                <DropdownMenuTrigger as-child>
                                    <button
                                        type="button"
                                        :class="card"
                                        class="cursor-pointer hover:border-edge-tile focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring) data-[state=open]:border-edge-tile"
                                        :aria-label="
                                            $t('Options for :name', {
                                                name: nodeName(node),
                                            })
                                        "
                                    >
                                        <span
                                            class="flex size-8 shrink-0 items-center justify-center rounded-[8px] border-[0.5px] border-(color:--light-e0) bg-(color:--light-f4) dark:border-(color:--dark-38) dark:bg-(color:--dark-26)"
                                        >
                                            <BrandLogo
                                                :name="nodeLogo(node)"
                                                :src="node.icon"
                                                :size="18"
                                            />
                                        </span>
                                        <span
                                            class="flex min-w-0 grow flex-col"
                                        >
                                            <span
                                                class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                                                >{{ nodeName(node) }}</span
                                            >
                                            <span
                                                class="truncate text-[12px]/4 tracking-[-0.005em]"
                                                :class="cardTone(node)"
                                                >{{ cardLine(node) }}</span
                                            >
                                        </span>
                                        <DatabaseBackup
                                            v-if="node.data"
                                            class="size-3 shrink-0"
                                            :class="
                                                node.data.state === 'failed'
                                                    ? 'text-status-down'
                                                    : 'text-fg-faint'
                                            "
                                            :stroke-width="1.75"
                                            :aria-label="dataLabel(node)"
                                        />
                                    </button>
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    class="ds-modal min-w-52 font-ui"
                                    align="start"
                                >
                                    <NodeMenuItems
                                        :node="node"
                                        :unlinked="unlinked(node)"
                                        :links="linksOf(node)"
                                        @open="
                                            node.href && router.visit(node.href)
                                        "
                                        @settings="emit('settings', node)"
                                        @connect="
                                            (r) => emit('connect', node, r)
                                        "
                                        @disconnect="
                                            (l) => emit('disconnect', l)
                                        "
                                        @remove="emit('remove', node)"
                                        @delete="emit('delete', node)"
                                    />
                                </DropdownMenuContent>
                            </DropdownMenu>
                            <component
                                :is="node.href ? Link : 'div'"
                                v-else
                                :href="node.href ?? undefined"
                                :class="card"
                            >
                                <span
                                    class="flex size-8 shrink-0 items-center justify-center rounded-[8px] border-[0.5px] border-(color:--light-e0) bg-(color:--light-f4) dark:border-(color:--dark-38) dark:bg-(color:--dark-26)"
                                >
                                    <BrandLogo
                                        :name="nodeLogo(node)"
                                        :src="node.icon"
                                        :size="18"
                                    />
                                </span>
                                <span class="flex min-w-0 grow flex-col">
                                    <span
                                        class="truncate text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                                        >{{ nodeName(node) }}</span
                                    >
                                    <span
                                        class="truncate text-[12px]/4 tracking-[-0.005em]"
                                        :class="cardTone(node)"
                                        >{{ cardLine(node) }}</span
                                    >
                                </span>
                            </component>
                        </div>
                    </div>

                    <template
                        v-if="
                            canManage &&
                            !column.length &&
                            (c === 0 || !resources.length)
                        "
                    >
                        <button
                            v-if="c === 0"
                            type="button"
                            data-map-item
                            :class="ghost"
                            class="mx-[21px]"
                            @click="emit('addApp')"
                        >
                            <Plus class="size-3.5" :stroke-width="1.75" />
                            {{ $t('Add an app') }}
                        </button>
                        <DropdownMenu v-else>
                            <DropdownMenuTrigger as-child>
                                <button
                                    type="button"
                                    data-map-item
                                    :class="ghost"
                                    class="mx-[21px]"
                                    :disabled="busy || !canDeploy"
                                >
                                    <Plus
                                        class="size-3.5"
                                        :stroke-width="1.75"
                                    />
                                    {{ $t('Add a database, cache or storage') }}
                                </button>
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                class="ds-modal min-w-56 font-ui"
                                align="start"
                            >
                                <DropdownMenuItem
                                    v-for="option in resourceKinds"
                                    :key="option.kind"
                                    @select="emit('addResource', option.kind)"
                                >
                                    <BrandLogo :name="option.template" />
                                    {{ $t(kindLabels[option.kind]) }}
                                    <span
                                        class="ml-auto text-xs text-fg-muted"
                                        >{{
                                            softwareName(null, option.template)
                                        }}</span
                                    >
                                </DropdownMenuItem>
                                <DropdownMenuSeparator />
                                <DropdownMenuItem @select="emit('addExisting')">
                                    <Plus class="size-4" :stroke-width="1.75" />
                                    {{ $t('A service you’ve deployed') }}
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </template>
                </div>

                <span
                    v-for="wire in labelled"
                    :key="`label-${wire.id}`"
                    class="pointer-events-none absolute z-10 -translate-y-1/2 rounded-[5px] border-[0.5px] border-edge-strong bg-white px-1.5 py-0.5 font-ui-mono text-[10.5px]/[14px] whitespace-nowrap dark:bg-(color:--dark-19)"
                    :class="[
                        wire.state === 'failed'
                            ? 'text-status-down'
                            : 'text-fg-tertiary',
                        !wire.start && '-translate-x-1/2',
                    ]"
                    :style="{
                        left: `${wire.labelAt.x}px`,
                        top: `${wire.labelAt.y}px`,
                    }"
                    :title="wire.error ?? undefined"
                    >{{ wire.label }}</span
                >
            </div>
        </div>
    </DashTray>
</template>
