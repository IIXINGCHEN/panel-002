<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, ref, watch } from 'vue';
import serverosMark from '@/components/dash/assets/serveros-mark.svg?raw';
import {
    holdsUnsavedInput,
    installPanelRestart,
    usePanelRestart,
} from '@/composables/usePanelRestart';
import { appButtonClasses } from '@/lib/appButton';
import { formatElapsed, reloadHref } from '@/lib/panelHealth';
import { editionAllows, screenShown } from '@/lib/restartDriver';

// Shown over everything while the panel is away for a restart. It's a modal
// dialog, so it sits in the browser's top layer (above even the error dialog
// Inertia opens for a proxy's error page), the page behind it is out of reach
// of the keyboard and screen readers, and it reloads by itself.
const { state, retry } = usePanelRestart();

// Only where this is mounted, and only on a self-hosted panel. serveros.com
// deploys with a quick reload, and it keeps its proxy's real error pages.
const page = usePage<{ selfHostedEdition?: boolean }>();
let uninstall: (() => void) | undefined;
const installed = ref(false);

watch(
    () => editionAllows(page.props),
    () => {
        uninstall?.();
        uninstall = installPanelRestart(page.props);
        installed.value = uninstall !== undefined;
    },
    { immediate: true },
);

// Never up where its listeners are not on, whoever started a watch.
const shown = computed(() => screenShown(installed.value, state.value.phase));
const back = computed(() => state.value.phase === 'back');

// Asked when the screen comes up: nothing can be typed behind it.
const keeps = ref(false);

const now = ref(Date.now());
const elapsed = computed(() =>
    formatElapsed(now.value - (state.value.since ?? now.value)),
);

// Where the page is now, not where it was first opened: Inertia moves on without a reload.
const here = ref(reloadHref(window.location.href));
const root = ref<HTMLDialogElement | null>(null);
let ticker: ReturnType<typeof setInterval> | undefined;

watch(
    shown,
    async (on) => {
        clearInterval(ticker);
        if (!on) return;
        keeps.value = holdsUnsavedInput();
        now.value = Date.now();
        here.value = reloadHref(window.location.href);
        ticker = setInterval(() => (now.value = Date.now()), 1000);
        await nextTick();
        open();
    },
    { immediate: true },
);

// The dialog itself takes the focus, not "Reload": someone still typing when
// it comes up would otherwise press Enter and reload, losing what they typed.
function open(): void {
    if (!root.value || root.value.open) return;
    root.value.showModal();
    root.value.focus();
}

function reload(): void {
    window.location.reload();
}

// Chrome lets a second Esc close a modal dialog whatever @cancel does.
function reopen(): void {
    if (shown.value) open();
}

onBeforeUnmount(() => {
    clearInterval(ticker);
    uninstall?.();
    installed.value = false;
});
</script>

<template>
    <dialog
        v-if="shown"
        ref="root"
        tabindex="-1"
        aria-labelledby="restart-screen-title"
        class="ds-root restart-screen m-0 h-full max-h-none w-full max-w-none flex-col items-center justify-center gap-7 overflow-y-auto border-0 bg-(--ds-frame) p-6 text-center font-ui text-(--ds-text) outline-none open:flex"
        data-test="restart-screen"
        @cancel.prevent
        @close="reopen"
    >
        <div class="flex flex-col items-center gap-5" aria-hidden="true">
            <span
                class="flex h-[36px] w-[32px] text-(--ds-text) [&_svg]:size-full"
                v-html="serverosMark"
            />
            <span class="restart-px flex gap-1">
                <i v-for="n in 8" :key="n" />
            </span>
        </div>

        <div
            role="status"
            aria-live="polite"
            class="flex max-w-sm flex-col items-center gap-2"
        >
            <h2
                id="restart-screen-title"
                class="text-lg/7 font-semibold tracking-tight text-balance"
            >
                {{
                    back ? $t('ServerOS is back') : $t('ServerOS is restarting')
                }}
            </h2>
            <p class="text-[13px]/5 text-pretty text-(--ds-text-muted)">
                {{
                    back
                        ? $t('Reloading this page.')
                        : keeps
                          ? $t(
                                'This usually takes a minute. What you typed stays on this page.',
                            )
                          : $t(
                                'This usually takes a minute. This page reloads by itself.',
                            )
                }}
            </p>
            <p
                v-if="state.slow && !back"
                class="mt-1 text-[13px]/5 text-pretty text-(--ds-text-muted)"
            >
                {{
                    $t(
                        'This is taking longer than usual. The server may still be starting. This page keeps checking.',
                    )
                }}
            </p>
            <p
                v-if="state.retryFailed && !back"
                class="text-[13px]/5 text-(--ds-text-muted)"
            >
                {{ $t('Not answering yet.') }}
            </p>
        </div>

        <p
            v-if="!back"
            class="flex items-baseline gap-2 font-ui-mono text-xs/4 text-(--ds-text-faint)"
        >
            <span>{{ $t('Elapsed') }}</span>
            <span
                role="timer"
                aria-live="off"
                class="text-(--ds-text-muted) tabular-nums"
                data-test="restart-elapsed"
                >{{ elapsed }}</span
            >
        </p>

        <div v-if="!back" class="flex items-center gap-2">
            <button
                v-if="state.slow"
                type="button"
                :class="appButtonClasses('secondary', 'md')"
                :disabled="state.checking"
                @click="retry"
            >
                {{ state.checking ? $t('Checking…') : $t('Try again') }}
            </button>
            <!-- A plain link: it still works when the checks can't tell the panel is back. -->
            <a
                :href="here"
                @click.prevent="reload"
                :class="appButtonClasses('quiet', state.slow ? 'md' : 'sm')"
                data-test="restart-reload"
            >
                {{ $t('Reload') }}
            </a>
        </div>
    </dialog>
</template>

<style scoped>
.restart-screen[open] {
    animation: restart-in 220ms ease;
}

@keyframes restart-in {
    from {
        opacity: 0;
    }
}

.restart-px i {
    width: 7px;
    height: 7px;
    border-radius: 1.5px;
    opacity: 0.16;
    animation: restart-px 1400ms ease-in-out infinite;
}

.restart-px i:nth-child(1) {
    background: #ff7cc4;
    animation-delay: 0ms;
}
.restart-px i:nth-child(2) {
    background: #ff5fa8;
    animation-delay: 90ms;
}
.restart-px i:nth-child(3) {
    background: #e264e6;
    animation-delay: 180ms;
}
.restart-px i:nth-child(4) {
    background: #b072ff;
    animation-delay: 270ms;
}
.restart-px i:nth-child(5) {
    background: #8a82ff;
    animation-delay: 360ms;
}
.restart-px i:nth-child(6) {
    background: #5fa6ff;
    animation-delay: 450ms;
}
.restart-px i:nth-child(7) {
    background: #5cc8ff;
    animation-delay: 540ms;
}
.restart-px i:nth-child(8) {
    background: #5fa6ff;
    animation-delay: 630ms;
}

@keyframes restart-px {
    0%,
    70%,
    100% {
        opacity: 0.16;
    }
    25%,
    45% {
        opacity: 1;
    }
}

@media (prefers-reduced-motion: reduce) {
    .restart-screen[open] {
        animation: none;
    }

    .restart-px i {
        animation: none;
        opacity: 0.7;
    }
}
</style>
