<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import type { DeployRow } from '@/components/apps/appTypes';
import { seconds, shortSha } from '@/components/apps/appTypes';
import DeployScene from '@/components/apps/DeployScene.vue';
import { currentStep, deploySteps } from '@/components/apps/deploySteps';
import DotSpinner from '@/components/apps/DotSpinner.vue';

/** A deploy while it runs: the app, and the steps it's going through under it. */
const {
    row,
    name,
    branch,
    machine,
    line,
    bare = false,
} = defineProps<{
    row: DeployRow;
    name: string;
    branch: string | null;
    machine: string;
    /** The newest line of its log. */
    line: string | null;
    /** Only the robots and the steps, where the app and its state are said already. */
    bare?: boolean;
}>();
defineSlots<{ actions?: () => unknown }>();

const live = computed(() => row.state === 'succeeded');
const stale = computed(() => row.state === 'stale');
const queued = computed(() => row.state === 'queued');
const steps = computed(() => deploySteps(row));
const at = computed(() => {
    if (live.value) return steps.value.length;

    return queued.value ? -1 : currentStep(row);
});
const stateOf = (index: number): 'waiting' | 'running' | 'done' =>
    index < at.value
        ? 'done'
        : index === at.value && !stale.value
          ? 'running'
          : 'waiting';

const scene = computed(() => {
    if (live.value) return 'live';

    return stale.value || queued.value
        ? 'waiting'
        : steps.value[at.value].scene;
});

const now = ref(Date.now());
let clock: ReturnType<typeof setInterval> | undefined;
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 1000)));
onBeforeUnmount(() => clearInterval(clock));
const took = computed(() => {
    if (row.durationSecs !== null) return seconds(row.durationSecs);
    if (!row.createdAt) return null;

    return seconds(
        Math.max(
            0,
            Math.floor((now.value - new Date(row.createdAt).getTime()) / 1000),
        ),
    );
});
const version = computed(() =>
    [row.image ? null : branch, shortSha(row.commit) ?? row.image]
        .filter(Boolean)
        .join(' · '),
);
</script>

<template>
    <section class="deploy-progress">
        <div v-if="!bare" class="deploy-progress-box deploy-progress-app">
            <div class="flex min-h-12 items-center gap-3 px-4 py-2">
                <DotSpinner
                    :state="live ? 'done' : stale ? 'waiting' : 'running'"
                />
                <p
                    class="flex min-w-0 flex-1 flex-wrap items-baseline gap-x-2 text-[13.5px]/5"
                >
                    <span class="truncate font-medium text-fg-primary">{{
                        name
                    }}</span>
                    <Transition name="deploy-word" mode="out-in">
                        <span
                            :key="`${row.state}-${at}`"
                            class="text-fg-secondary"
                            role="status"
                        >
                            {{
                                live
                                    ? $t('Live')
                                    : stale
                                      ? $t('No answer')
                                      : queued
                                        ? $t('Waiting for :machine…', {
                                              machine,
                                          })
                                        : `${steps[at].now}…`
                            }}
                        </span>
                    </Transition>
                    <span
                        v-if="version"
                        class="truncate font-ui-mono text-[12px] text-fg-muted max-sm:hidden"
                        >{{ version }}</span
                    >
                </p>
                <span
                    v-if="took"
                    class="text-[12.5px]/5 text-fg-muted tabular-nums"
                    >{{ took }}</span
                >
                <slot name="actions" />
            </div>
        </div>

        <DeployScene :scene="scene" />

        <div class="deploy-progress-box deploy-progress-steps">
            <!-- A wash of blue over the box each time a step is done. -->
            <span
                v-if="at > 0"
                :key="at"
                class="deploy-progress-wash"
                aria-hidden="true"
            />
            <ol class="flex flex-col py-1.5">
                <li
                    v-for="(step, index) in steps"
                    :key="step.label"
                    class="flex h-9 min-w-0 items-center gap-3 px-4 text-[13.5px]/5"
                    :aria-current="index === at ? 'step' : undefined"
                >
                    <DotSpinner :state="stateOf(index)" />
                    <span
                        class="shrink-0 transition-colors duration-300"
                        :class="
                            index > at ? 'text-fg-muted' : 'text-fg-primary'
                        "
                        >{{ step.label }}</span
                    >
                    <span
                        v-if="index === at && line"
                        class="ml-auto min-w-0 truncate pl-6 text-right font-ui-mono text-[12px]/5 text-fg-muted max-sm:hidden"
                        :title="line"
                        >{{ line }}</span
                    >
                </li>
            </ol>
        </div>
    </section>
</template>

<style scoped>
.deploy-progress {
    position: relative;
    isolation: isolate;
    display: flex;
    flex-direction: column;
}
.deploy-progress-box {
    position: relative;
    border: 5px solid var(--dash-bg-tray);
    border-radius: 14px;
    background: var(--dash-bg-tray-panel);
    box-shadow: 0 0 0 0.5px var(--dash-edge-tray);
}
.deploy-progress-wash {
    position: absolute;
    z-index: -1;
    inset: -44px 0 auto;
    height: 60px;
    background: radial-gradient(
        60% 100% at 50% 100%,
        rgb(76 94 230 / 0.6),
        rgb(76 94 230 / 0.2) 55%,
        transparent
    );
    opacity: 0;
    pointer-events: none;
    animation: deploy-wash 1.8s ease-out;
}
@keyframes deploy-wash {
    0% {
        opacity: 0;
    }
    25% {
        opacity: 1;
    }
    100% {
        opacity: 0;
    }
}
.deploy-word-enter-active,
.deploy-word-leave-active {
    transition:
        opacity 0.18s ease,
        transform 0.18s ease,
        filter 0.18s ease;
}
.deploy-word-enter-from {
    opacity: 0;
    filter: blur(3px);
    transform: translateY(5px);
}
.deploy-word-leave-to {
    opacity: 0;
    filter: blur(3px);
    transform: translateY(-5px);
}
@media (prefers-reduced-motion: reduce) {
    .deploy-progress-wash {
        display: none;
    }
    .deploy-word-enter-active,
    .deploy-word-leave-active {
        transition: none;
    }
}
</style>
