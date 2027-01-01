<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import { useMobileTabs } from '@/components/workspace/shell/mobile/mobileTabs';
import { useAssistant } from '@/composables/useAssistant';
import { haptic } from '@/native/bridge';

// The phone layout's tab bar, under 768px: a notch that comes up out of the bottom edge, like the
// Ask AI tab on serveros.com, with Murphy standing over the middle of it. It's dark on both the light
// and the dark dashboard (white on dark looked odd), and the page fades out behind it. The tabs sit
// low, just above the home indicator; the thin strip under them keeps the notch's curves inside the
// phone's round corners.

const { moreOpen = false } = defineProps<{ moreOpen?: boolean }>();

const emit = defineEmits<{ more: [] }>();

const tabs = useMobileTabs();
const assistant = useAssistant();

// Null is Murphy, between the second tab and the third.
const slots = computed(() => [
    ...tabs.value.slice(0, 2),
    null,
    ...tabs.value.slice(2),
]);

const mood = computed(() => {
    if (assistant.activity.value === 'working') {
        return 'thinking';
    }

    return assistant.open.value ? 'happy' : 'calm';
});

const labelClass =
    'max-w-full shrink-0 truncate text-[10.5px]/3 font-medium tracking-[-0.005em]';

function ask(): void {
    haptic('light');
    assistant.toggle();
}
</script>

<template>
    <nav
        class="pointer-events-none absolute inset-x-0 bottom-0 z-20 font-ui md:hidden"
        :aria-label="$t('Workspace')"
        data-test="mobile-tabbar"
    >
        <div class="fade" aria-hidden="true" />
        <div class="bar">
            <ul class="notch pointer-events-auto">
                <li
                    v-for="tab in slots"
                    :key="tab?.key ?? 'murphy'"
                    class="relative min-w-0"
                >
                    <button
                        v-if="!tab"
                        type="button"
                        class="tab murphy is-current"
                        aria-haspopup="dialog"
                        :aria-expanded="assistant.open.value"
                        data-test="mobile-ask-ai"
                        @click="ask"
                    >
                        <AssistantRobot
                            small
                            :mood="mood"
                            class="-mb-3 w-[74px] shrink-0"
                        />
                        <span :class="labelClass">{{ $t('Ask AI') }}</span>
                    </button>
                    <Link
                        v-else-if="tab.href"
                        :href="tab.href"
                        prefetch
                        class="tab"
                        :class="{ 'is-current': tab.current }"
                        :aria-current="tab.current ? 'page' : undefined"
                        @click="haptic('selection')"
                    >
                        <ReIcon :name="tab.reicon" :size="22" />
                        <span :class="labelClass">{{ tab.label }}</span>
                    </Link>
                    <button
                        v-else
                        type="button"
                        class="tab"
                        :class="{ 'is-current': tab.current || moreOpen }"
                        aria-haspopup="dialog"
                        :aria-expanded="moreOpen"
                        @click="
                            haptic('selection');
                            emit('more');
                        "
                    >
                        <ReIcon :name="tab.reicon" :size="22" />
                        <span :class="labelClass">{{ tab.label }}</span>
                    </button>
                </li>
            </ul>
            <div class="strip pointer-events-auto" aria-hidden="true" />
        </div>
    </nav>
</template>

<style scoped>
/* The page behind the notch, faded into its own colour. */
.fade {
    position: absolute;
    inset: -56px 0 0;
    background: linear-gradient(
        to top,
        var(--color-surface-main) 56%,
        transparent
    );
}

.bar {
    --bar-bg: var(--color-fg-primary);
    --bar-text: var(--color-surface-main);
    --bar-muted: color-mix(in srgb, var(--bar-text) 62%, var(--bar-bg));
    --shoulder: 22px;

    position: relative;
}

.dark .bar {
    --bar-bg: var(--dash-bg-tile);
    --bar-text: var(--color-fg-primary);
}

.notch {
    position: relative;
    display: grid;
    grid-auto-columns: minmax(0, 1fr);
    grid-auto-flow: column;
    max-width: 480px;
    margin: 0 calc(var(--shoulder) + 10px);
    padding: 0 4px;
    border-radius: 26px 26px 0 0;
    background: var(--bar-bg);
}

/* Room for "Deployments" on every phone but the widest. */
@media (max-width: 429px) {
    .bar {
        --shoulder: 18px;
    }

    .notch {
        margin-inline: calc(var(--shoulder) + 5px);
        padding-inline: 2px;
    }
}

/* Between a big phone and 768px the notch stays the size of a phone's. */
@media (min-width: 545px) {
    .notch {
        margin-inline: auto;
    }
}

.notch::before,
.notch::after {
    content: '';
    position: absolute;
    bottom: 0;
    width: var(--shoulder);
    height: var(--shoulder);
    background: var(--bar-bg);
}

/* Half a pixel under the notch, so no line shows where they meet. */
.notch::before {
    right: calc(100% - 0.5px);
    mask: radial-gradient(
        circle at 0 0,
        transparent calc(var(--shoulder) - 0.5px),
        black var(--shoulder)
    );
}

.notch::after {
    left: calc(100% - 0.5px);
    mask: radial-gradient(
        circle at 100% 0,
        transparent calc(var(--shoulder) - 0.5px),
        black var(--shoulder)
    );
}

.strip {
    height: max(0px, env(safe-area-inset-bottom, 0px) - 22px);
    margin-top: -0.5px;
    background: var(--bar-bg);
}

.tab {
    display: flex;
    width: 100%;
    height: 54px;
    min-width: 0;
    flex-direction: column;
    align-items: center;
    justify-content: center;
    gap: 4px;
    color: var(--bar-muted);
    cursor: pointer;
    user-select: none;
    transition:
        color 150ms,
        scale 150ms cubic-bezier(0.23, 1, 0.32, 1);
    -webkit-tap-highlight-color: transparent;
}

.tab.is-current {
    color: var(--bar-text);
}

.tab:active {
    scale: 0.94;
}

.tab:focus-visible {
    border-radius: 14px;
    outline: 2px solid var(--ds-ring);
    outline-offset: -4px;
}

/* Taller than the bar, so a tap on Murphy counts wherever he's touched. */
.murphy {
    position: absolute;
    inset: auto 0 0;
    height: 82px;
    justify-content: flex-end;
    gap: 0;
    padding-bottom: 8px;
}

@media (prefers-reduced-motion: reduce) {
    .tab {
        transition: color 150ms;
    }

    .tab:active {
        scale: none;
    }
}
</style>
