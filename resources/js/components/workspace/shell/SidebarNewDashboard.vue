<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, onMounted, ref } from 'vue';
import close from '@/components/dash/assets/close-small.svg?raw';
import DashButton from '@/components/dash/DashButton.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import type { Auth } from '@/types';

// A card at the foot of the sidebar. On the original dashboard it offers the new one, and
// dismissing it hides it on this browser for a month. Someone we moved to the new one is told
// so, with a way back, until they dismiss it.
const DISMISS_DAYS = 30;
const PROMPT_KEY = 'new-dashboard-prompt-dismissed';
const MOVED_KEY = 'moved-to-new-dashboard-dismissed';

const { design, isNew, setDesign } = useDashboardDesign();
const page = usePage<{ auth: Auth }>();
const promptDismissedAt = ref<number | null>(null);
const movedDismissedAt = ref<number | null>(null);
const mounted = ref(false);

function read(key: string): number | null {
    try {
        const saved = window.localStorage.getItem(key);

        return saved ? Number(saved) : null;
    } catch {
        return null;
    }
}

onMounted(() => {
    promptDismissedAt.value = read(PROMPT_KEY);
    movedDismissedAt.value = read(MOVED_KEY);
    mounted.value = true;
});

const card = computed<'prompt' | 'moved' | null>(() => {
    if (!mounted.value) return null;
    if (!isNew.value) {
        return promptDismissedAt.value === null ||
            Date.now() - promptDismissedAt.value >= DISMISS_DAYS * 86_400_000
            ? 'prompt'
            : null;
    }

    return design.value === 'new' &&
        page.props.auth.user?.moved_to_new_dashboard_at &&
        movedDismissedAt.value === null
        ? 'moved'
        : null;
});

function dismiss(): void {
    const moved = card.value === 'moved';
    const now = Date.now();
    (moved ? movedDismissedAt : promptDismissedAt).value = now;
    try {
        window.localStorage.setItem(
            moved ? MOVED_KEY : PROMPT_KEY,
            String(now),
        );
    } catch {}
}
</script>

<template>
    <div v-if="card" class="shrink-0 px-3 pt-1 pb-3">
        <div
            class="relative flex w-full flex-col overflow-clip rounded-[9px] border-[0.5px] border-edge-row bg-surface-main shadow-card"
            :data-test="
                card === 'moved'
                    ? 'moved-to-new-dashboard'
                    : 'new-dashboard-prompt'
            "
        >
            <div class="flex flex-col gap-0.5 px-3 pt-2.5 pb-3">
                <p
                    class="text-[13px]/[18px] font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{
                        card === 'moved'
                            ? $t('This is the new dashboard')
                            : $t('Try the new dashboard')
                    }}
                </p>
                <p class="text-[12px]/4 tracking-[-0.005em] text-fg-muted">
                    {{
                        card === 'moved'
                            ? $t(
                                  'We’ve moved your account over. Your old one is in Settings, under Appearance, until 31 March.',
                              )
                            : $t(
                                  'The pages you use most first, a shorter sidebar and less on each page. You can switch back any time.',
                              )
                    }}
                </p>
                <div class="pt-2.5">
                    <DashButton
                        size="sm"
                        block
                        :label="
                            card === 'moved' ? $t('Switch back') : $t('Try it')
                        "
                        @click="
                            setDesign(card === 'moved' ? 'original' : 'new')
                        "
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
