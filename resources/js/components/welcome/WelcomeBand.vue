<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef } from 'vue';

// The welcome steps' band, as serveros.com's sign-up draws it: 16px squares, each picking between two
// neighbouring colours on a 4x4 ordered dither, purple through to royal blue and back, drifting slowly
// at about twelve frames a second while it's on screen. Below 1024px it's hidden and never drawn.

const band = useTemplateRef<HTMLElement>('band');
const canvas = useTemplateRef<HTMLCanvasElement>('canvas');

const CELL = 16;
const B4 = [0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5];
const LOOP = [
    '#c4a8ff',
    '#a879ff',
    '#8f72fb',
    '#7668f6',
    '#5d62ea',
    '#4455d9',
    '#3a49c9',
    '#4455d9',
    '#5d62ea',
    '#7668f6',
    '#8f72fb',
    '#a879ff',
];

let drift = 0;
let on = false;
let last = 0;
let frame = 0;
let resize: ResizeObserver | undefined;
let seen: IntersectionObserver | undefined;

function paint(): void {
    const el = canvas.value;
    const context = el?.getContext('2d');
    if (!el || !context) return;

    const w = el.clientWidth;
    const h = el.clientHeight;
    if (!w || !h) return;

    const dpr = Math.min(2, window.devicePixelRatio || 1);
    if (el.width !== Math.round(w * dpr) || el.height !== Math.round(h * dpr)) {
        el.width = Math.round(w * dpr);
        el.height = Math.round(h * dpr);
    }
    context.setTransform(dpr, 0, 0, dpr, 0, 0);

    const cols = Math.ceil(w / CELL);
    const rows = Math.ceil(h / CELL);
    const n = LOOP.length;
    for (let r = 0; r < rows; r++) {
        for (let c = 0; c < cols; c++) {
            const t = (0.72 * (c / cols) + 0.28 * (r / rows)) * 0.5 + drift;
            const at = (((t % 1) + 1) % 1) * n;
            const i = Math.floor(at);
            const pick =
                at - i > (B4[(r & 3) * 4 + (c & 3)] + 0.5) / 16
                    ? (i + 1) % n
                    : i;
            context.fillStyle = LOOP[pick];
            context.fillRect(c * CELL, r * CELL, CELL, CELL);
        }
    }
}

function tick(now: number): void {
    if (!on) return;
    if (now - last > 80) {
        drift = (drift + (now - (last || now)) / 1000 / 60) % 1;
        last = now;
        paint();
    }
    frame = requestAnimationFrame(tick);
}

onMounted(() => {
    paint();
    resize = new ResizeObserver(paint);
    if (canvas.value) resize.observe(canvas.value);
    if (
        band.value &&
        !window.matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
        seen = new IntersectionObserver(([entry]) => {
            const was = on;
            on = !!entry?.isIntersecting;
            if (on && !was) {
                last = 0;
                frame = requestAnimationFrame(tick);
            }
        });
        seen.observe(band.value);
    }
});

onBeforeUnmount(() => {
    on = false;
    cancelAnimationFrame(frame);
    resize?.disconnect();
    seen?.disconnect();
});
</script>

<template>
    <div
        ref="band"
        class="sticky top-0 h-svh w-1/2 max-w-[880px] shrink-0 overflow-hidden border-l border-white/[0.09]"
        aria-hidden="true"
    >
        <canvas ref="canvas" class="absolute inset-0 size-full" />
        <slot />
    </div>
</template>
