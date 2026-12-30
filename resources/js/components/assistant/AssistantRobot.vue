<script setup lang="ts">
// Murphy, the robot in Ask AI: the same one as in the corner of serveros.com. His eyes follow the pointer, look about
// while he works, and turn into a smile when `mood` says so.
import { onBeforeUnmount, onMounted, useTemplateRef, watch } from 'vue';

const {
    small = false,
    mood = 'calm',
    still = false,
} = defineProps<{
    /** The small pictures, for one under 80px. */
    small?: boolean;
    mood?: 'calm' | 'thinking' | 'happy';
    /** Doesn't follow the pointer or blink. */
    still?: boolean;
}>();

type Look = { x: number; y: number };
const REST: Look = { x: 4, y: 2 };
/** Up and about, as if he's reading through something. */
const READING: Look[] = [
    { x: 8, y: -3 },
    { x: -5, y: -2 },
    { x: 3, y: 5 },
    { x: 11, y: 1 },
];
const eyes = [-49, 49];

const robot = useTemplateRef<HTMLElement>('robot');
let calm: MediaQueryList | undefined;
const at = { ...REST };
let to = { ...REST };
let frame = 0;
let last = 0;
let blinking: ReturnType<typeof setInterval> | undefined;
let reading: ReturnType<typeof setInterval> | undefined;

function step(now: number) {
    const part = 1 - Math.exp(-Math.min(40, now - (last || now - 16)) / 60);
    last = now;
    at.x += (to.x - at.x) * part;
    at.y += (to.y - at.y) * part;
    const done = Math.abs(at.x - to.x) + Math.abs(at.y - to.y) < 0.05;
    if (done) Object.assign(at, to);
    robot.value?.querySelectorAll('.pupil').forEach((pupil) => {
        pupil.setAttribute('cx', at.x.toFixed(2));
        pupil.setAttribute('cy', at.y.toFixed(2));
    });
    frame = done ? 0 : requestAnimationFrame(step);
    if (done) last = 0;
}

function look(next: Look) {
    to = next;
    frame ||= requestAnimationFrame(step);
}

function follow(event: PointerEvent) {
    if (mood === 'thinking' || calm?.matches || event.pointerType === 'touch')
        return;
    const box = robot.value?.getBoundingClientRect();
    if (!box?.width) return;
    const x = (event.clientX - box.left) / box.width - 0.4;
    const y = (event.clientY - box.top) / box.width - 0.6;
    // Straightened, because the screen he looks out of sits at an angle.
    const across = x + 0.09 * y;
    const down = y - 0.15 * x;
    const far = Math.hypot(across, down, 0.2);
    look({ x: (13 * across) / far, y: 3 + (8 * down) / far });
}

function blink() {
    if (calm?.matches || document.hidden) return;
    robot.value?.classList.add('is-blinking');
    setTimeout(() => robot.value?.classList.remove('is-blinking'), 130);
}

watch(
    () => mood === 'thinking',
    (thinking) => {
        clearInterval(reading);
        reading = undefined;
        if (!thinking) return look({ ...REST });
        let turn = 0;
        look(READING[0]);
        if (calm?.matches) return;
        reading = setInterval(
            () => look(READING[++turn % READING.length]),
            1100,
        );
    },
);

onMounted(() => {
    calm = window.matchMedia('(prefers-reduced-motion: reduce)');
    if (still) return;
    window.addEventListener('pointermove', follow, { passive: true });
    blinking = setInterval(blink, 4200);
});
onBeforeUnmount(() => {
    window.removeEventListener('pointermove', follow);
    clearInterval(blinking);
    clearInterval(reading);
    cancelAnimationFrame(frame);
});
</script>

<template>
    <span
        ref="robot"
        class="robot"
        :class="{ 'is-happy': mood === 'happy' }"
        aria-hidden="true"
    >
        <img
            :src="`/images/assistant/robot-${small ? 200 : 560}.webp`"
            alt=""
            draggable="false"
            decoding="async"
        />
        <img
            class="halo"
            :src="`/images/assistant/halo-${small ? 200 : 560}.webp`"
            alt=""
            draggable="false"
            decoding="async"
        />
        <svg viewBox="0 0 1000 1000">
            <g transform="matrix(1.828 .31068 -.15371 1.9417 397.519 597.113)">
                <g class="bored">
                    <g
                        v-for="x in eyes"
                        :key="x"
                        :transform="`translate(${x} 0)`"
                    >
                        <g class="lid">
                            <path
                                d="M-30 -8 A30 30 0 1 0 30 -8Z"
                                fill="#ebf8ff"
                            />
                            <g class="white">
                                <circle
                                    class="pupil"
                                    cx="4"
                                    cy="2"
                                    r="13"
                                    fill="#020718"
                                />
                            </g>
                        </g>
                        <rect
                            x="-26"
                            y="-23"
                            width="52"
                            height="7"
                            rx="3"
                            fill="#82b6ff"
                        />
                    </g>
                </g>
                <g
                    class="smile"
                    fill="none"
                    stroke="#ebf8ff"
                    stroke-width="12"
                    stroke-linecap="round"
                >
                    <path
                        v-for="x in eyes"
                        :key="x"
                        :transform="`translate(${x} 0)`"
                        d="M-24 11 A24 27 0 0 1 24 11"
                    />
                </g>
            </g>
        </svg>
    </span>
</template>

<style scoped>
.robot {
    position: relative;
    display: block;
    aspect-ratio: 1;
    pointer-events: none;
    user-select: none;
}
img,
svg {
    position: absolute;
    inset: 0;
    width: 100%;
    height: 100%;
    max-width: none;
}
.halo,
.smile {
    opacity: 0;
}
.halo {
    transition: opacity 350ms;
}
.smile {
    transform: translateY(8px);
    transition: transform 350ms cubic-bezier(0.34, 1.7, 0.6, 1);
}
.white {
    clip-path: path('M-30 -8 A30 30 0 1 0 30 -8Z');
}
.lid {
    transform-origin: 0 -8px;
    transition: transform 90ms;
}
.is-blinking .lid {
    transform: scaleY(0.08);
}
.is-happy .halo,
.is-happy .smile {
    opacity: 1;
}
.is-happy .smile {
    transform: none;
}
.is-happy .bored {
    opacity: 0;
}
@media (prefers-reduced-motion: reduce) {
    .smile,
    .lid {
        transition: none;
    }
}
</style>
