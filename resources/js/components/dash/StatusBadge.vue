<script setup lang="ts">
import {
    CircleCheck,
    CircleDashed,
    CirclePause,
    CircleX,
    TriangleAlert,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

export type DashStatus = 'live' | 'deploying' | 'pending' | 'down' | 'stopped';

const {
    status,
    label,
    muted = false,
} = defineProps<{
    status: DashStatus;
    label?: string;
    /** Over and done with: its icon and words without the colour that asks for a look. */
    muted?: boolean;
}>();

const look = {
    live: { icon: CircleCheck, colour: 'var(--dash-live)', text: 'Live' },
    deploying: {
        icon: CircleDashed,
        colour: 'var(--dash-deploying)',
        text: 'Deploying',
    },
    pending: {
        icon: TriangleAlert,
        colour: 'var(--dash-pending)',
        text: 'Pending',
    },
    down: { icon: CircleX, colour: 'var(--dash-down)', text: 'Down' },
    stopped: {
        icon: CirclePause,
        colour: 'var(--dash-stopped)',
        text: 'Stopped',
    },
} as const;

// The new dashboard says it with the icon and the words alone: a box round every status in a table
// is a lot of boxes. The icon has the colour, and the words too when something needs a look.
const { isNew } = useDashboardDesign();
const quiet = computed(
    () => muted || status === 'live' || status === 'stopped',
);

const current = computed(() => look[status]);
</script>

<template>
    <span
        class="inline-flex h-6 shrink-0 items-center text-[12.5px]/4 tracking-[-0.005em] whitespace-nowrap"
        :class="
            isNew
                ? ['gap-1.5', quiet ? 'text-fg-secondary' : 'text-(--badge)']
                : 'gap-[5px] rounded-[7px] border border-[color-mix(in_srgb,var(--badge)_16%,transparent)] bg-[color-mix(in_srgb,var(--badge)_12%,transparent)] pr-2 pl-1.5 font-medium text-(--badge) shadow-badge'
        "
        :style="{ '--badge': muted ? 'var(--dash-stopped)' : current.colour }"
    >
        <component
            :is="current.icon"
            class="size-3.5 shrink-0 text-(--badge)"
            :class="{
                'animate-[spin_4s_linear_infinite] motion-reduce:animate-none':
                    status === 'deploying',
            }"
            :stroke-width="2.3"
            aria-hidden="true"
        />
        {{ label ?? trans(current.text) }}
    </span>
</template>
