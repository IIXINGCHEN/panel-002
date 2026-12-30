<script setup lang="ts">
import { onBeforeUnmount, onMounted, useTemplateRef, watch } from 'vue';
import { EYES_UP, ROBOTS } from '@/components/apps/deployRobots';
import type { RobotKey } from '@/components/apps/deployRobots';
import type { DeployScene } from '@/components/apps/deploySteps';

/**
 * What stands between an app and its deploy's steps: a robot busy with the step it's on, and the
 * squares that fall to it. It stands on the box below, and comes and goes from behind it.
 * Decoration only: the steps say everything this does.
 */
const { scene } = defineProps<{ scene: DeployScene }>();

const canvas = useTemplateRef<HTMLCanvasElement>('canvas');

/** The canvas goes this far behind the box above and the box below (the styles say the same). */
const ABOVE = 14;
const BELOW = 60;
/** One square of a robot. */
const CELL = 3;
const WIDE = 18 * CELL;

const PITCH = 11;
const DOT = 4;
const FALL = 2600;
const EVERY = 1500;
const FRAME = 1000 / 30;

const BLUE = '#4c5ee6';
const PERIWINKLE = '#a3b0e5';
const ICE = '#f7f8fe';
const INK = '#090915';
const DOTS = [BLUE, '#6f80ff', PERIWINKLE];

const CAST: Record<DeployScene, RobotKey> = {
    waiting: 'antennae',
    fetching: 'headphones',
    building: 'helmet',
    checking: 'beacon',
    switching: 'cap',
    live: 'antennae',
};
const PARTY: RobotKey[] = ['headphones', 'helmet', 'cap', 'beacon', 'antennae'];

type Eyes = { look: number; up: number; mood: 'open' | 'shut' | 'happy' };
type Shower = { seed: number; born: number; x: number };

let context: CanvasRenderingContext2D | null = null;
let dark = true;
let width = 0;
let ground = 0;

let playing: DeployScene = scene;
let since = 0;
let leaving: { robot: RobotKey; x: number; at: number } | null = null;
let x = 0;
let target = 0;
let restUntil = 0;
let showers: Shower[] = [];
let seed = 0;

let frame = 0;
let last = 0;
let observer: ResizeObserver | null = null;

/** A steady random number from 0 to 1. */
function hash(a: number, b: number, c = 0): number {
    const n = Math.sin(a * 127.1 + b * 311.7 + c * 74.7) * 43758.5453;

    return n - Math.floor(n);
}
const clamp = (n: number, low: number, high: number): number =>
    Math.min(high, Math.max(low, n));

function square(
    left: number,
    top: number,
    wide: number,
    high: number,
    colour: string,
): void {
    if (!context) return;
    context.fillStyle = colour;
    context.fillRect(left, top, wide, high);
}

/** `up` is how far off the ground it is, and `foot` the one in the air (-1 left, 1 right). */
function drawRobot(
    key: RobotKey,
    centre: number,
    up: number,
    foot: number,
    eyes: Eyes,
    lamp = false,
): void {
    const rows = ROBOTS[key];
    const left = Math.round(centre - WIDE / 2);
    const top = Math.round(ground - up - rows.length * CELL);
    rows.forEach((row, y) => {
        const feet = y === rows.length - 1;
        for (let at = 0; at < row.length; at++) {
            const code = row[at];
            if (code === '.') continue;
            if (feet && foot !== 0 && at < 9 === foot < 0) continue;
            let colour =
                code === 'b'
                    ? BLUE
                    : code === 'p'
                      ? PERIWINKLE
                      : code === 'k'
                        ? dark
                            ? '#05050d'
                            : INK
                        : dark
                          ? ICE
                          : '#dbe0f8';
            if (lamp && y === 0) colour = '#6f80ff';
            square(left + at * CELL, top + y * CELL, CELL, CELL, colour);
        }
    });

    const line = rows.length - 1 - EYES_UP;
    const eye = (at: number, y: number): void =>
        square(left + at * CELL, top + (line + y) * CELL, CELL, CELL, ICE);
    for (const at of [6, 10]) {
        if (eyes.mood === 'happy') {
            eye(at - 1 + (at > 8 ? 1 : 0), 1);
            eye(at + (at > 8 ? 1 : 0), 0);
            eye(at + 1 + (at > 8 ? 1 : 0), 1);
            continue;
        }
        for (const side of [0, 1]) {
            if (eyes.mood === 'open') eye(at + side + eyes.look, eyes.up);
            eye(
                at + side + eyes.look,
                1 + (eyes.mood === 'open' ? eyes.up : 0),
            );
        }
    }
}

/** Its hammer, up or on the box, and the sparks as it lands. */
function drawHammer(centre: number, swing: number): void {
    const left = Math.round(centre + WIDE / 2 - CELL);
    if (swing < 0.6) {
        square(left, ground - 10 * CELL, CELL, 6 * CELL, PERIWINKLE);
        square(left - CELL, ground - 12 * CELL, 4 * CELL, 2 * CELL, BLUE);

        return;
    }
    square(left, ground - 3 * CELL, 4 * CELL, CELL, PERIWINKLE);
    square(left + 4 * CELL, ground - 4 * CELL, 2 * CELL, 4 * CELL, BLUE);
    const age = (swing - 0.6) / 0.4;
    if (!context) return;
    context.globalAlpha = 1 - age;
    for (const [dx, dy] of [
        [4, 6],
        [9, 9],
        [13, 4],
        [-3, 8],
    ]) {
        square(
            Math.round(left + 5 * CELL + dx * age * 1.8),
            Math.round(ground - CELL - dy * Math.sin(age * Math.PI) * 1.8),
            CELL,
            CELL,
            PERIWINKLE,
        );
    }
    context.globalAlpha = 1;
}

/** The new version, held over its head. */
function drawCrate(centre: number, up: number): void {
    const left = Math.round(centre - 3.5 * CELL);
    const top = Math.round(ground - up - 19 * CELL);
    square(left, top, 7 * CELL, 5 * CELL, BLUE);
    square(left + CELL, top + CELL, 5 * CELL, 3 * CELL, '#6f80ff');
    square(left + 3 * CELL, top, CELL, 5 * CELL, PERIWINKLE);
}

function drawShower(shower: Shower, now: number): void {
    if (!context) return;
    const age = (now - shower.born) / FALL;
    const front = -0.2 + age * 1.4;
    const columns = Math.floor(width / PITCH);
    const rows = Math.ceil(ground / PITCH);
    const other = hash(shower.seed, 5) * width;
    for (let column = 0; column < columns; column++) {
        const at = (column + 0.5) * PITCH;
        const near = Math.max(
            Math.exp(-((at - shower.x) ** 2) / (2 * 75 ** 2)),
            0.6 * Math.exp(-((at - other) ** 2) / (2 * 130 ** 2)),
        );
        if (near < 0.05) continue;
        for (let row = 0; row < rows; row++) {
            const pick = hash(column, row, shower.seed);
            if (pick < 0.45) continue;
            const y = (row + 0.5) / rows;
            const lag = hash(column, 7, shower.seed) * 0.2;
            const alpha =
                near *
                Math.exp(-((y - front + lag) ** 2) / 0.05) *
                (0.1 + pick * 1.05);
            if (alpha < 0.03) continue;
            context.globalAlpha = Math.min(1, alpha);
            square(
                column * PITCH + 3,
                row * PITCH + 3,
                DOT,
                DOT,
                DOTS[Math.floor(hash(row, column, shower.seed) * 3)],
            );
        }
    }
    context.globalAlpha = 1;
}

/** All of them, jumping, with squares coming down like confetti. */
function drawParty(age: number, still: boolean): void {
    const gap = Math.min(76, (width - 24) / PARTY.length);
    if (!still && context) {
        for (let index = 0; index < 70; index++) {
            const start = hash(index, 1) * 1500;
            const fall = (age - start) / (900 + hash(index, 2) * 900);
            if (fall < 0 || fall > 1) continue;
            context.globalAlpha = 1 - fall ** 3;
            square(
                Math.round(
                    width / 2 +
                        (hash(index, 3) - 0.5) * Math.min(width, 720) +
                        Math.sin(fall * 6 + index) * 5,
                ),
                Math.round(fall * ground),
                DOT,
                DOT,
                DOTS[index % 3],
            );
        }
        context.globalAlpha = 1;
    }
    PARTY.forEach((key, index) => {
        const centre = width / 2 + (index - (PARTY.length - 1) / 2) * gap;
        const own = age - 260 - index * 90;
        const jump = still
            ? 0
            : Math.abs(Math.sin(Math.max(0, own - 320) / 210)) * 13;
        drawRobot(key, centre, rise(own, still) + jump, 0, {
            look: 0,
            up: 0,
            mood: 'happy',
        });
    });
}

/** From behind the box to standing on it, a little too far at first. */
function rise(age: number, still = false): number {
    if (still) return 0;
    const t = clamp(age / 320, 0, 1) - 1;

    return (1 + 2.7 * t ** 3 + 1.7 * t ** 2 - 1) * BELOW;
}

function drawActor(now: number, step: number, still: boolean): void {
    const age = now - since - (leaving ? 260 : 0);
    const walks = playing !== 'waiting';
    if (!still && walks && age > 400) {
        const away = target - x;
        if (Math.abs(away) > 2) {
            x += Math.sign(away) * Math.min(Math.abs(away), step * 0.075);
            restUntil = now + (playing === 'building' ? 7000 : 1700);
        } else if (now > restUntil) {
            target = clamp(
                (0.2 + 0.6 * hash(seed++, 9)) * width,
                x - 240,
                x + 240,
            );
            restUntil = now + 500;
        }
    }
    const going = !still && walks && age > 400 && Math.abs(target - x) > 2;
    const pace = Math.floor(now / 130) % 2;
    const falling = showers.some((one) => now - one.born < FALL * 0.45);
    const blink = !still && now % 3400 < 130;
    const eyes: Eyes = {
        look: going
            ? Math.sign(target - x)
            : playing === 'checking' && !still
              ? [-1, 0, 1, 0][Math.floor(now / 420) % 4]
              : 0,
        up: playing === 'fetching' && !going && falling ? -1 : 0,
        mood: playing === 'waiting' || blink ? 'shut' : 'open',
    };
    const up = rise(age, still) + (going && pace ? 1 : 0);
    const carrying = playing === 'switching';
    if (carrying) drawCrate(x, up);
    drawRobot(
        CAST[playing],
        x,
        up,
        going ? (pace ? 1 : -1) : 0,
        eyes,
        playing === 'checking' && !still && Math.floor(now / 420) % 2 === 0,
    );
    if (playing === 'building' && !going && age > 400) {
        drawHammer(x, still ? 0 : (now % 760) / 760);
    }
    if (playing === 'waiting' && context) {
        for (const index of still ? [0] : [0, 1]) {
            const t = ((now / 2600 + index / 2) % 1) * (still ? 0 : 1);
            context.globalAlpha = still ? 1 : Math.sin(t * Math.PI);
            const left = Math.round(x + 24 + t * 14);
            const top = Math.round(ground - 38 - t * 16);
            for (const [zx, zy] of [
                [0, 0],
                [1, 0],
                [2, 0],
                [1, 1],
                [0, 2],
                [1, 2],
                [2, 2],
            ]) {
                square(left + zx * 2, top + zy * 2, 2, 2, PERIWINKLE);
            }
        }
        context.globalAlpha = 1;
    }
}

function draw(now: number, step: number, still = false): void {
    const el = canvas.value;
    context = el?.getContext('2d') ?? null;
    if (!el || !context || el.clientWidth === 0) return;
    const scale = window.devicePixelRatio || 1;
    const wide = Math.round(el.clientWidth * scale);
    const high = Math.round(el.clientHeight * scale);
    if (el.width !== wide) el.width = wide;
    if (el.height !== high) el.height = high;
    context.setTransform(scale, 0, 0, scale, 0, 0);
    context.clearRect(0, 0, el.clientWidth, el.clientHeight);
    dark = document.documentElement.classList.contains('dark');
    ground = el.clientHeight - BELOW;
    if (width === 0) x = target = el.clientWidth * 0.36;
    width = el.clientWidth;
    x = clamp(x, WIDE / 2, width - WIDE / 2);
    target = clamp(target, WIDE / 2, width - WIDE / 2);

    const working = playing !== 'waiting' && playing !== 'live';
    showers = showers.filter((one) => now - one.born < FALL);
    if (working && (showers.at(-1)?.born ?? -Infinity) < now - EVERY) {
        showers.push({ seed: ++seed, born: still ? now - FALL / 2 : now, x });
    }
    for (const shower of showers) drawShower(shower, now);

    if (leaving) {
        const age = now - leaving.at;
        if (age > 260 || still) {
            leaving = null;
            since = now;
        } else {
            drawRobot(
                leaving.robot,
                leaving.x,
                -((age / 260) ** 2) * BELOW,
                0,
                {
                    look: 0,
                    up: 0,
                    mood: 'shut',
                },
            );
        }
    }
    if (playing === 'live') drawParty(now - since, still);
    else if (!leaving) drawActor(now, step, still);
}

function tick(now: number): void {
    frame = requestAnimationFrame(tick);
    if (now - last < FRAME - 2) return;
    const step = Math.min(100, now - last);
    last = now;
    draw(now, step);
}

const calm = (): boolean =>
    window.matchMedia('(prefers-reduced-motion: reduce)').matches;

watch(
    () => scene,
    (next, before) => {
        const now = performance.now();
        leaving = { robot: CAST[before], x, at: now };
        playing = next;
        since = now;
        target = x;
        restUntil = now + 2500;
        if (calm()) draw(now, 0, true);
    },
);

onMounted(() => {
    since = performance.now();
    if (!calm()) frame = requestAnimationFrame(tick);
    if (canvas.value) {
        observer = new ResizeObserver(() => {
            if (calm()) draw(performance.now(), 0, true);
        });
        observer.observe(canvas.value);
    }
});
onBeforeUnmount(() => {
    cancelAnimationFrame(frame);
    observer?.disconnect();
});
</script>

<template>
    <div
        class="deploy-scene"
        :style="{ '--above': `${ABOVE}px`, '--below': `${BELOW}px` }"
    >
        <canvas ref="canvas" aria-hidden="true" />
    </div>
</template>

<style scoped>
.deploy-scene {
    position: relative;
    z-index: -1;
    height: 78px;
    pointer-events: none;
}
.deploy-scene canvas {
    position: absolute;
    top: calc(var(--above) * -1);
    left: 0;
    width: 100%;
    height: calc(100% + var(--above) + var(--below));
}
</style>
