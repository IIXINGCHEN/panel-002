<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import ReIcon from '@/components/icons/ReIcon.vue';
import { useMobileTabs } from '@/components/workspace/shell/mobile/mobileTabs';
import { haptic } from '@/native/bridge';

// The phone layout's tab bar, under 768px. It sits under the page rather than over it, so
// nothing scrolls behind it, and it pads itself clear of the home indicator.

const { moreOpen = false } = defineProps<{ moreOpen?: boolean }>();

const emit = defineEmits<{ more: [] }>();

const tabs = useMobileTabs();

const tabClass =
    'flex h-14 min-w-0 cursor-pointer flex-col items-center justify-center gap-[5px] transition-colors duration-150 select-none focus-visible:outline-2 focus-visible:-outline-offset-4 focus-visible:outline-(--ds-ring) active:opacity-60 [-webkit-tap-highlight-color:transparent]';
</script>

<template>
    <nav
        class="relative z-20 shrink-0 border-t-[0.5px] border-edge bg-surface-main/90 pb-[env(safe-area-inset-bottom)] font-ui backdrop-blur-xl md:hidden"
        :aria-label="$t('Workspace')"
        data-test="mobile-tabbar"
    >
        <ul class="grid grid-cols-5">
            <li v-for="tab in tabs" :key="tab.key" class="min-w-0">
                <Link
                    v-if="tab.href"
                    :href="tab.href"
                    prefetch
                    :class="[
                        tabClass,
                        tab.current ? 'text-fg-primary' : 'text-fg-muted',
                    ]"
                    :aria-current="tab.current ? 'page' : undefined"
                    @click="haptic('selection')"
                >
                    <ReIcon :name="tab.reicon" :size="22" />
                    <span
                        class="max-w-full truncate px-1 text-[10.5px]/3 font-medium tracking-[-0.005em]"
                        >{{ tab.label }}</span
                    >
                </Link>
                <button
                    v-else
                    type="button"
                    class="w-full"
                    :class="[
                        tabClass,
                        tab.current || moreOpen
                            ? 'text-fg-primary'
                            : 'text-fg-muted',
                    ]"
                    aria-haspopup="dialog"
                    :aria-expanded="moreOpen"
                    @click="
                        haptic('selection');
                        emit('more');
                    "
                >
                    <ReIcon :name="tab.reicon" :size="22" />
                    <span
                        class="max-w-full truncate px-1 text-[10.5px]/3 font-medium tracking-[-0.005em]"
                        >{{ tab.label }}</span
                    >
                </button>
            </li>
        </ul>
    </nav>
</template>
