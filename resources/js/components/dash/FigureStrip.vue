<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import DashTray from '@/components/dash/DashTray.vue';
import GaugeDial from '@/components/dash/GaugeDial.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';

export type Figure = {
    key: string;
    label: string;
    value: string | number;
    detail?: string | null;
    title?: string;
    tone?: string;
    href?: string;
    onSelect?: () => void;
};

export type Dial = {
    key: string;
    label: string;
    /** How full it is, 0 to 100. */
    value: number;
    readout: string;
    tone: 'blue' | 'sky' | 'green' | 'teal' | 'amber' | 'red';
};

// One box of figures at the top of a page, instead of a row of cards. Each says something the
// table under it doesn't. The two that matter most can be dials, as on a machine's page.
const { icon = 'machines-fill', dials = [] } = defineProps<{
    figures: Figure[];
    dials?: Dial[];
    label: string;
    icon?: FilledIconName;
}>();
</script>

<template>
    <DashTray class="shrink-0" :icon="icon" :title="label">
        <div
            :class="
                dials.length
                    ? 'flex flex-wrap items-center gap-x-[18px] gap-y-3 px-[18px] py-3'
                    : 'contents'
            "
        >
            <GaugeDial
                v-for="dial in dials"
                :key="dial.key"
                :value="dial.value"
                :readout="dial.readout"
                :label="dial.label"
                :tone="dial.tone"
            />
            <dl
                class="grid"
                :class="
                    dials.length
                        ? 'min-w-[min(100%,260px)] flex-1 grid-cols-[repeat(auto-fit,minmax(120px,1fr))] gap-y-1'
                        : 'figure-strip shrink-0 grid-cols-[repeat(auto-fit,minmax(136px,1fr))]'
                "
            >
                <div
                    v-for="figure in figures"
                    :key="figure.key"
                    class="relative flex min-w-0 flex-col gap-0.5 rounded-[8px] px-4 py-3"
                    :class="{
                        'rounded-none!': !dials.length,
                        'transition-colors hover:bg-surface-hover':
                            figure.href || figure.onSelect,
                    }"
                    :title="figure.title"
                >
                    <dt class="truncate text-[12px]/4 text-fg-tertiary">
                        <Link
                            v-if="figure.href"
                            :href="figure.href"
                            class="after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-(--ds-ring)"
                            >{{ figure.label }}</Link
                        >
                        <button
                            v-else-if="figure.onSelect"
                            type="button"
                            class="cursor-pointer after:absolute after:inset-0 focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-(--ds-ring)"
                            @click="figure.onSelect"
                        >
                            {{ figure.label }}
                        </button>
                        <template v-else>{{ figure.label }}</template>
                    </dt>
                    <dd class="min-w-0">
                        <span class="flex min-w-0 items-baseline gap-1.5">
                            <span
                                class="shrink-0 text-[17px]/6 font-medium tracking-[-0.015em] whitespace-nowrap tabular-nums"
                                :class="figure.tone ?? 'text-fg-primary'"
                                >{{ figure.value }}</span
                            >
                            <span
                                v-if="figure.detail"
                                class="truncate text-[12px]/4 text-fg-tertiary"
                                :title="figure.detail"
                                >{{ figure.detail }}</span
                            >
                        </span>
                    </dd>
                </div>
            </dl>
        </div>
    </DashTray>
</template>

<style scoped>
/* A hairline between cells whichever way they wrap: each draws its right and bottom edge, and
   the panel clips the outer ones. */
.figure-strip > div {
    box-shadow: 0.5px 0.5px 0 0 var(--dash-edge-row);
}
</style>
