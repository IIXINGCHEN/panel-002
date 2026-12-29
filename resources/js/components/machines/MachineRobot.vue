<script setup lang="ts">
import { computed } from 'vue';

const {
    seed,
    name,
    iconUrl = null,
    asleep = false,
} = defineProps<{
    /** Picks the robot, so a machine keeps the same one everywhere. */
    seed: number;
    name: string;
    /** The machine's own icon, shown in place of a robot. */
    iconUrl?: string | null;
    /** Offline: eyes shut and the colour gone. */
    asleep?: boolean;
}>();

// The robots from serveros.com, a letter a pixel: White, Periwinkle, Blue, blacK. `shut` is the same
// rows with the eyes closed. All 16 wide and standing on the same line.
type Robot = { top: number; rows: string[]; shut: Record<number, string> };

const robots: Robot[] = [
    {
        top: 3,
        rows: [
            '..WP........PW..',
            '..PPWWWWWWWWPP..',
            '...WWWWWWWWWW...',
            '..WWWWWWWWWWWW..',
            '..WKKKKKKKKKKP..',
            'PPWKKWWKKWWKKPPP',
            'PPWKKWWKKWWKKPPP',
            'PPWKKPPKKPPKKPPP',
            '..WWWWWWWWWWWP..',
            '..WPPPPPPPPPPW..',
            '...WW......WW...',
        ],
        shut: { 5: 'PPWKKKKKKKKKKPPP', 6: 'PPWKKKKKKKKKKPPP' },
    },
    {
        top: 1,
        rows: [
            '......PWWP......',
            '......BBBB......',
            '.......PP.......',
            '...PWWWPPPPPP...',
            '...BBBBBBBBBB...',
            '..PBBBBBBBBBB...',
            '..PKKKKKKKKKKP..',
            '..PKKWWKKWWKKP..',
            '..PKKWWKKWWKKP..',
            '..PKKKKKKKKKKP..',
            '..BBBBBBBBBBBP..',
            '...PPPPPPPPPP...',
            '....BB....BB....',
        ],
        shut: { 7: '..PKKKKKKKKKKP..' },
    },
    {
        top: 3,
        rows: [
            '...KKKKKKKKKK...',
            '..KWWWBBBBBBKK..',
            '.PPBBBBBBBBBBPP.',
            '.PBBBBBBBBBBBBP.',
            'KPBKKKKKKKKKKPPK',
            'KPBKKWWKKWWKKPPK',
            'KPBKKWWKKWWKKPPK',
            'KPBKKKKKKKKKKPPK',
            'PPBBBBBBBBBBBPPP',
            '..BPPPPPPPPPPB..',
            '...BB......BB...',
        ],
        shut: { 5: 'KPBKKKKKKKKKKPPK' },
    },
    {
        top: 0,
        rows: [
            '......WWWW......',
            '......WWWW......',
            '.......PP.......',
            '.....PPPPPP.....',
            '....PPPPPPPP....',
            '...PPPPPPPPPP...',
            '..PPPPPPPPPPPP..',
            '..PKKKKKKKKKKB..',
            'WWPKBPWWWWPBKBWW',
            'WWPKBPWWWWPBKBWW',
            'WWPKKKKKKKKKKBWW',
            '..PPPPPPPPPPPB..',
            '..PBBBBBBBBBBP..',
            '...PP......PP...',
        ],
        shut: { 8: 'WWPKKKKKKKKKKBWW' },
    },
    {
        top: 0,
        rows: [
            '.......KKK......',
            '....PPPKKKKK....',
            '....KKKKWKPP....',
            '........W.......',
            '....WWWWWWWW....',
            '...WWWWWWWWWW...',
            '..WWWWWWWWWWWW..',
            '..WWWKKWWKKWWK..',
            '..WWWKKWWKKWWK..',
            '..WWWKKWWKKWWK..',
            '..WWWKKWWKKWWK..',
            '..WWWWWWWWWWWK..',
            '..WKKKKKKKKKKW..',
            '...WW......WW...',
        ],
        shut: {
            7: '..WWWWWWWWWWWK..',
            8: '..WWWWWWWWWWWK..',
            9: '..WWWWWWWWWWWK..',
        },
    },
    {
        top: 2,
        rows: [
            '......BBBB......',
            '....BWWBBBBB....',
            '....WWWBBBBB....',
            '..BBBBBBBBBBBB..',
            '.WWWWWWWWWWWWWW.',
            '..PKKKKKKKKKKB..',
            'BBPKKWWKKWWKKBBB',
            'BBPKKWWKKWWKKBBB',
            'BBPKKKKKKKKKKBBB',
            '..PPPPPPPPPPPB..',
            '...PPPPPPPPPP...',
            '....PP....PP....',
        ],
        shut: { 6: 'BBPKKKKKKKKKKBBB' },
    },
    {
        top: 1,
        rows: [
            '.......PP.......',
            '.......PP.......',
            '....PPPPPPPP....',
            '...PWWWWPPPPP...',
            '...PPPPPPPPPP...',
            '..WWWWWWWWWWWW..',
            'PPPKKKKKKKKKKPPP',
            'PPWKKWWKKWWKKPPP',
            'PPWKKWWKKWWKKPPP',
            '..WKKWWKKWWKKP..',
            '..WKKKKKKKKKKP..',
            '..WPPPPPPPPPPW..',
            '...WW......WW...',
        ],
        shut: { 7: 'PPWKKKKKKKKKKPPP', 8: 'PPWKKKKKKKKKKPPP' },
    },
];

const colours: Record<string, string> = {
    W: '#f7f8fe',
    P: '#a3b0e5',
    B: '#4c5ee6',
    K: '#090915',
};

type Run = { x: number; y: number; width: number; fill: string };

/** A row of letters as one rectangle for each stretch of the same colour. */
function runs(row: string, y: number): Run[] {
    return [...row.matchAll(/([WPBK])\1*/g)].map((match) => ({
        x: match.index,
        y,
        width: match[0].length,
        fill: colours[match[1]],
    }));
}

const robot = computed(() => robots[Math.abs(seed) % robots.length]);
const closed = computed(() =>
    robot.value.rows.flatMap((row, i) =>
        runs(robot.value.shut[i] ?? row, robot.value.top + i),
    ),
);
const eyes = computed(() =>
    Object.keys(robot.value.shut).flatMap((i) =>
        runs(robot.value.rows[Number(i)], robot.value.top + Number(i)),
    ),
);
/** Each blinks in its own time. */
const delay = computed(() => `-${(Math.abs(seed) * 2.3) % 7}s`);
</script>

<template>
    <span
        class="flex size-9 shrink-0 items-center justify-center overflow-hidden rounded-[9px] bg-[#1b1c2d]"
        aria-hidden="true"
    >
        <img
            v-if="iconUrl"
            :src="iconUrl"
            :alt="name"
            class="size-full object-cover"
            :class="asleep && 'opacity-45 grayscale'"
        />
        <svg
            v-else
            viewBox="0 0 16 16"
            width="32"
            height="32"
            shape-rendering="crispEdges"
            :class="asleep && 'opacity-45 grayscale'"
        >
            <rect v-for="(run, i) in closed" :key="i" v-bind="run" height="1" />
            <g
                v-if="!asleep"
                class="machine-robot-eyes"
                :style="{ animationDelay: delay }"
            >
                <rect
                    v-for="(run, i) in eyes"
                    :key="i"
                    v-bind="run"
                    height="1"
                />
            </g>
        </svg>
    </span>
</template>

<style scoped>
.machine-robot-eyes {
    animation: machine-robot-blink 7s step-end infinite;
}

@keyframes machine-robot-blink {
    0%,
    100% {
        opacity: 1;
    }

    96% {
        opacity: 0;
    }

    98% {
        opacity: 1;
    }
}

@media (prefers-reduced-motion: reduce) {
    .machine-robot-eyes {
        animation: none;
    }
}
</style>
