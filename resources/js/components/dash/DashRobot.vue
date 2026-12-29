<script setup lang="ts">
// One of the ServerOS robots, for places with room for one: beside the greeting and on empty pages.
export type RobotName =
    | 'antennae'
    | 'beacon'
    | 'headphones'
    | 'beanie'
    | 'helmet'
    | 'cap';

const { name, size = 88 } = defineProps<{ name: RobotName; size?: number }>();

const files: Record<RobotName, string> = {
    antennae: '1',
    beacon: '2',
    headphones: '3',
    beanie: '5',
    helmet: '8',
    cap: '10',
};
</script>

<template>
    <img
        :src="`/images/dash/robots/${files[name]}.png`"
        alt=""
        :width="size"
        :height="size"
        class="pointer-events-none shrink-0 select-none"
        draggable="false"
    />
</template>
