<script setup lang="ts">
import { computed } from 'vue';
import DeployScene from '@/components/apps/DeployScene.vue';
import { currentStep, deploySteps } from '@/components/apps/deploySteps';
import type { SteppedDeploy } from '@/components/apps/deploySteps';
import DotSpinner from '@/components/apps/DotSpinner.vue';

/** The steps a running deploy goes through, with a robot busy on top of them. */
const { row, line = null } = defineProps<{
    row: SteppedDeploy;
    /** The newest line of its log, beside the step it's on. */
    line?: string | null;
}>();

const steps = computed(() => deploySteps(row));
const at = computed(() => currentStep(row));
const stateOf = (index: number): 'waiting' | 'running' | 'done' =>
    index < at.value
        ? 'done'
        : index === at.value && row.state !== 'stale'
          ? 'running'
          : 'waiting';
const scene = computed(() => {
    if (row.state === 'succeeded') return 'live';

    return row.state === 'stale' || row.state === 'queued'
        ? 'waiting'
        : steps.value[at.value].scene;
});
</script>

<template>
    <div class="deploy-steps">
        <DeployScene :scene="scene" />

        <div class="deploy-progress-box">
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
    </div>
</template>

<style scoped>
.deploy-steps {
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
@media (prefers-reduced-motion: reduce) {
    .deploy-progress-wash {
        display: none;
    }
}
</style>
