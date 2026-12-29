<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import DashRobot from '@/components/dash/DashRobot.vue';
import type { RobotName } from '@/components/dash/DashRobot.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

export type EmptyArtKind =
    | 'art'
    | 'drop'
    | 'drop-blue'
    | 'project-graph'
    | 'project-graph-blue'
    | 'upload';

const {
    kind = 'art',
    chip,
    size,
} = defineProps<{
    kind?: EmptyArtKind;
    /** The classic dashboard shows this icon in a tile instead of a drawing. */
    chip?: FilledIconName;
    /** The robot's size. */
    size?: number;
}>();

const art = {
    art: { src: '/images/dash/empty-art.svg', width: 468, height: 228 },
    drop: { src: '/images/dash/empty-drop.svg', width: 317, height: 173 },
    'drop-blue': {
        src: '/images/dash/empty-drop-blue.svg',
        width: 317,
        height: 173,
    },
    'project-graph': {
        src: '/images/dash/empty-project-graph.svg',
        width: 424,
        height: 170,
    },
    'project-graph-blue': {
        src: '/images/dash/empty-project-graph-blue.svg',
        width: 424,
        height: 170,
    },
    upload: { src: '/images/dash/empty-upload.png', width: 600, height: 260 },
} as const;

// The grey drawings belong to the classic dashboard. The new one has a robot for each page, except
// beside the setup guide's steps, where the words and the button do it.
const ROBOTS: Record<string, RobotName> = {
    'workspace/Machines': 'headphones',
    'workspace/Updates': 'cap',
    'workspace/Services': 'helmet',
    'workspace/Deployments': 'beacon',
    'workspace/Projects': 'beanie',
    'workspace/Backups': 'antennae',
    'workspace/Monitors': 'beacon',
    'workspace/Workflows': 'cap',
    'workspace/Logs': 'antennae',
    'workspace/Activity': 'beanie',
};
const page = usePage();
const robot = computed(() => ROBOTS[page.component] ?? 'headphones');
const { isNew } = useDashboardDesign();

const current = computed(() => art[kind]);
</script>

<template>
    <span
        v-if="!isNew && chip"
        class="flex size-10 items-center justify-center rounded-[10px] border-[0.5px] border-edge-control bg-surface-raised text-fg-tertiary shadow-tile"
        aria-hidden="true"
    >
        <FilledIcon :name="chip" :size="20" />
    </span>
    <img
        v-else-if="!isNew || kind === 'upload'"
        :src="current.src"
        alt=""
        :width="current.width"
        :height="current.height"
        class="pointer-events-none max-w-none shrink-0 select-none"
        draggable="false"
    />
    <DashRobot
        v-else-if="kind !== 'project-graph-blue'"
        :name="robot"
        :size="size"
    />
</template>
