<script setup lang="ts">
import { computed, onMounted, ref } from 'vue';
import close from '@/components/dash/assets/close-small.svg?raw';
import DashButton from '@/components/dash/DashButton.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';

// On the classic dashboard, a card at the foot of the sidebar offers the new one. Dismissing it
// hides it on this browser for a month; switching happens at once, and Settings › Appearance
// switches back.
const DISMISS_DAYS = 30;
const STORAGE_KEY = 'new-dashboard-prompt-dismissed';

const { isNew, setDesign } = useDashboardDesign();
const dismissedAt = ref<number | null>(null);
const mounted = ref(false);

onMounted(() => {
    try {
        const saved = window.localStorage.getItem(STORAGE_KEY);
        dismissedAt.value = saved ? Number(saved) : null;
    } catch {}
    mounted.value = true;
});

const shown = computed(
    () =>
        mounted.value &&
        !isNew.value &&
        (dismissedAt.value === null ||
            Date.now() - dismissedAt.value >= DISMISS_DAYS * 86_400_000),
);

function dismiss(): void {
    dismissedAt.value = Date.now();
    try {
        window.localStorage.setItem(STORAGE_KEY, String(dismissedAt.value));
    } catch {}
}
</script>

<template>
    <div v-if="shown" class="shrink-0 px-3 pt-1 pb-3">
        <div
            class="relative flex w-full flex-col overflow-clip rounded-[9px] border-[0.5px] border-edge-row bg-surface-main shadow-card"
            data-test="new-dashboard-prompt"
        >
            <div class="flex flex-col gap-0.5 px-3 pt-2.5 pb-3">
                <p
                    class="text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('Try the new dashboard') }}
                </p>
                <p class="text-[12px]/4 tracking-[-0.005em] text-fg-muted">
                    {{
                        $t(
                            'The pages you use most first, a shorter sidebar and less on each page. You can switch back any time.',
                        )
                    }}
                </p>
                <div class="pt-2.5">
                    <DashButton
                        size="sm"
                        block
                        :label="$t('Try it')"
                        @click="setDesign('new')"
                    />
                </div>
            </div>
            <button
                type="button"
                class="absolute top-[5.5px] right-[5.5px] flex size-5 cursor-pointer items-center justify-center rounded-[5px] text-fg-faint transition-colors hover:bg-surface-raised hover:text-fg-tertiary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                :aria-label="$t('Dismiss')"
                @click="dismiss"
            >
                <span class="flex size-3" aria-hidden="true" v-html="close" />
            </button>
        </div>
    </div>
</template>
