<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef } from 'vue';

// The new dashboard's corner: square pixels in the website's colours (the band on serveros.com's
// "How it works", pink through violet to cyan), solid in the top right corner of the ground and
// breaking up into loose squares as they go. Drawn once, the same picture every time.

const canvas = useTemplateRef<HTMLCanvasElement>('canvas');

const CELL = 12;
const LOOP = [
    '#ff7cc4',
    '#ff5fa8',
    '#e264e6',
    '#b072ff',
    '#8a82ff',
    '#5fa6ff',
    '#5cc8ff',
    '#5fa6ff',
    '#8a82ff',
    '#b072ff',
    '#e264e6',
    '#ff5fa8',
];
const B4 = [0, 8, 2, 10, 12, 4, 14, 6, 3, 11, 1, 9, 15, 7, 13, 5];

/** A fixed number in [0, 1) for each square, so the loose squares fall the same way every time. */
function hash(x: number, y: number): number {
    let h = (x * 374761393 + y * 668265263) | 0;
    h = Math.imul(h ^ (h >>> 13), 1274126177);

    return ((h ^ (h >>> 16)) >>> 0) / 4294967296;
}

// Where on the palette the field starts: pink at its far edge, violet down the side, blue in the corner.
const OFFSET = 0.92;

let observer: ResizeObserver | undefined;

function paint(): void {
    const el = canvas.value;
    const context = el?.getContext('2d');

    if (!el || !context) {
        return;
    }

    const w = el.clientWidth;
    const h = el.clientHeight;

    if (!w || !h) {
        return;
    }

    const dpr = Math.min(2, window.devicePixelRatio || 1);

    if (el.width !== Math.round(w * dpr) || el.height !== Math.round(h * dpr)) {
        el.width = Math.round(w * dpr);
        el.height = Math.round(h * dpr);
    }

    context.setTransform(dpr, 0, 0, dpr, 0, 0);
    context.clearRect(0, 0, w, h);

    const cols = Math.ceil(w / CELL);
    const rows = Math.ceil(h / CELL);
    const reachX = w;
    const reachY = Math.min(h, 820);
    const n = LOOP.length;

    for (let row = 0; row < rows; row++) {
        for (let col = 0; col < cols; col++) {
            // How near the top right corner this square is: 1 in the corner, 0 at the edge of the field.
            const near =
                1 -
                Math.hypot(
                    ((cols - 1 - col) * CELL) / reachX,
                    (row * CELL) / reachY,
                );

            if (near <= 0) {
                continue;
            }

            const order = (B4[(row & 3) * 4 + (col & 3)]! + 0.5) / 16;

            if (near ** 1.35 * 1.6 < 0.35 * order + 0.65 * hash(col, row)) {
                continue;
            }

            // Half the palette across the field; each square picks one of two neighbouring colours
            // on the dither, so the gradient runs in steps.
            const t =
                (0.7 * (col / cols) + 0.3 * (1 - row / rows)) * 0.5 + OFFSET;
            const at = (((t % 1) + 1) % 1) * n;
            const i = Math.floor(at);

            context.fillStyle = LOOP[at - i > order ? (i + 1) % n : i]!;
            context.fillRect(col * CELL, row * CELL, CELL, CELL);
        }
    }
}

onMounted(() => {
    paint();
    observer = new ResizeObserver(() => paint());

    if (canvas.value) {
        observer.observe(canvas.value);
    }
});

onBeforeUnmount(() => observer?.disconnect());
</script>

<template>
    <canvas
        ref="canvas"
        class="pointer-events-none absolute top-0 right-0 h-full w-[min(600px,60vw)] dark:opacity-90"
        aria-hidden="true"
    />
</template>
