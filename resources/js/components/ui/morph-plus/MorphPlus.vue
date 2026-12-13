<script setup lang="ts">
import { onBeforeUnmount, onMounted, ref, useTemplateRef, watch } from 'vue';

// A plus for "create" rows in menus. While its row is highlighted (hover or
// keyboard), a badge behind it keeps changing shape and colour.

type Props = {
    /** Matches the stroke of the Lucide icons next to it while idle. */
    strokeWidth?: number;
    /** Forces the highlighted state; by default it follows the menu row. */
    active?: boolean;
};

const { strokeWidth = 1.6, active = undefined } = defineProps<Props>();

const POINTS = 72;
const HOLD = 720;
const MORPH = 340;
const SPIN = 0.00042; // radians per ms

// Each shape is its radius at POINTS evenly spaced angles, so morphing is a
// straight blend of two arrays.
function polygon(sides: number, corner: number): number[] {
    const an = Math.PI / sides;
    const distance = (x: number, y: number) => {
        const bn = (((Math.atan2(x, y) % (2 * an)) + 2 * an) % (2 * an)) - an;
        const length = Math.hypot(x, y);
        const px = length * Math.cos(bn) - Math.cos(an);
        let py = length * Math.abs(Math.sin(bn)) - Math.sin(an);
        py += Math.min(Math.max(-py, 0), Math.sin(an));
        return Math.hypot(px, py) * Math.sign(px) - corner;
    };

    return Array.from({ length: POINTS }, (_, i) => {
        const angle = (i / POINTS) * Math.PI * 2;
        let low = 0;
        let high = 2;
        for (let step = 0; step < 24; step++) {
            const mid = (low + high) / 2;
            if (distance(Math.cos(angle) * mid, Math.sin(angle) * mid) > 0) {
                high = mid;
            } else {
                low = mid;
            }
        }
        return low;
    });
}

function cookie(lobes: number, depth: number): number[] {
    return Array.from(
        { length: POINTS },
        (_, i) => 1 + depth * Math.cos(lobes * (i / POINTS) * Math.PI * 2),
    );
}

function fit(radii: number[]): number[] {
    const max = Math.max(...radii);
    return radii.map((r) => r / max);
}

const shapes = [
    { radii: fit(polygon(5, 0.28)), fill: '#3b7bff' },
    { radii: fit(cookie(9, 0.07)), fill: '#f04438' },
    { radii: fit(polygon(6, 0.24)), fill: '#12b76a' },
    { radii: fit(polygon(4, 0.32)), fill: '#7a5af8' },
];

const root = useTemplateRef<SVGSVGElement>('root');
const highlighted = ref(false);
const on = ref(false);
const path = ref('');
const fill = ref(shapes[0].fill);

let observer: MutationObserver | null = null;
let frame = 0;
let started = 0;
let last = 0;
let spin = 0;

const reduced = () =>
    typeof window !== 'undefined' &&
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

// Slight overshoot, so each new shape lands with a little give.
function ease(t: number): number {
    const s = 1.4;
    const u = t - 1;
    return 1 + (s + 1) * u * u * u + s * u * u;
}

function draw(radii: number[], rotation: number) {
    const size = 11;
    const points = radii.map((r, i) => {
        const angle = (i / POINTS) * Math.PI * 2 + rotation;
        return [12 + Math.cos(angle) * r * size, 12 + Math.sin(angle) * r * size];
    });
    const mid = (a: number[], b: number[]) =>
        `${((a[0] + b[0]) / 2).toFixed(2)} ${((a[1] + b[1]) / 2).toFixed(2)}`;

    let d = `M${mid(points[POINTS - 1], points[0])}`;
    points.forEach((point, i) => {
        d += `Q${point[0].toFixed(2)} ${point[1].toFixed(2)} ${mid(point, points[(i + 1) % POINTS])}`;
    });
    path.value = `${d}Z`;
}

function tick(now: number) {
    // A frame's timestamp can be from just before start() ran.
    const elapsed = Math.max(0, now - started);
    spin += Math.max(0, now - last) * SPIN;
    last = Math.max(last, now);

    const cycle = HOLD + MORPH;
    const index = Math.floor(elapsed / cycle);
    const into = elapsed - index * cycle;
    const from = shapes[index % shapes.length];
    const to = shapes[(index + 1) % shapes.length];

    if (into < HOLD) {
        draw(from.radii, spin);
        fill.value = from.fill;
    } else {
        const t = ease((into - HOLD) / MORPH);
        draw(
            from.radii.map((r, i) => r + (to.radii[i] - r) * t),
            spin,
        );
        fill.value = to.fill;
    }

    frame = requestAnimationFrame(tick);
}

function start() {
    on.value = true;
    spin = 0;
    fill.value = shapes[0].fill;
    draw(shapes[0].radii, 0);

    if (reduced()) {
        return;
    }

    started = last = performance.now();
    frame = requestAnimationFrame(tick);
}

function stop() {
    on.value = false;
    cancelAnimationFrame(frame);
}

watch(
    () => active ?? highlighted.value,
    (value) => (value ? start() : stop()),
);

draw(shapes[0].radii, 0);

onMounted(() => {
    const row = root.value?.closest('[role^="menuitem"], [role="option"]');

    if (!row) {
        return;
    }

    const read = () => {
        highlighted.value = row.hasAttribute('data-highlighted');
    };
    observer = new MutationObserver(read);
    observer.observe(row, {
        attributes: true,
        attributeFilter: ['data-highlighted'],
    });
    read();
});

onBeforeUnmount(() => {
    observer?.disconnect();
    cancelAnimationFrame(frame);
});
</script>

<template>
    <svg
        ref="root"
        viewBox="0 0 24 24"
        fill="none"
        aria-hidden="true"
        class="morph-plus shrink-0 overflow-visible"
        :class="{ 'morph-plus--on': on }"
    >
        <path class="morph-plus__badge" :d="path" :style="{ fill }" />
        <g
            class="morph-plus__plus"
            stroke="currentColor"
            :stroke-width="strokeWidth"
            stroke-linecap="round"
        >
            <path d="M5 12h14M12 5v14" />
        </g>
    </svg>
</template>

<style scoped>
.morph-plus__badge {
    opacity: 0;
    transform: scale(0.4);
    transform-origin: 12px 12px;
    transition:
        opacity 160ms ease-out,
        transform 220ms cubic-bezier(0.34, 1.56, 0.64, 1),
        fill 260ms ease-out;
}

.morph-plus__plus {
    transform-origin: 12px 12px;
    transition:
        transform 220ms cubic-bezier(0.34, 1.56, 0.64, 1),
        stroke-width 220ms ease-out,
        color 160ms ease-out;
}

.morph-plus--on .morph-plus__badge {
    opacity: 1;
    transform: scale(1);
}

.morph-plus--on .morph-plus__plus {
    color: #fff;
    transform: scale(0.6);
    stroke-width: 3.4px;
}

@media (prefers-reduced-motion: reduce) {
    .morph-plus__badge,
    .morph-plus__plus {
        transition-duration: 0ms;
    }
}
</style>
