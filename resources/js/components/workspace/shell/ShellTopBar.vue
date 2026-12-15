<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Menu } from '@lucide/vue';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import serverosMark from '@/components/dash/assets/serveros-mark.svg?raw';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import AccountMenu from '@/components/workspace/AccountMenu.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import WorkspaceMenu from '@/components/workspace/WorkspaceMenu.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useMobileLayout } from '@/composables/useMobileLayout';
import { useShellRail } from '@/composables/useShellRail';

const { collapsed = false } = defineProps<{ collapsed?: boolean }>();

const emit = defineEmits<{ menu: []; toggle: [] }>();

const page = usePage();
const palette = useCommandPalette();
const rail = useShellRail();
// In the phone layout the tab bar replaces the menu button, and the bar pads itself clear of the notch.
const phone = useMobileLayout();
const discord = computed(
    () =>
        (page.props.brand as { discord?: string | null } | undefined)
            ?.discord ?? null,
);

// Raised buttons sit over the pixel corner, so their hover stays solid instead of a see-through tint.
const raisedButton =
    'flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] bg-surface-main text-fg-tertiary shadow-panel ring-[0.5px] ring-edge-panel transition-[color,background-color,box-shadow] hover:bg-[color-mix(in_srgb,var(--color-surface-main)_93%,var(--color-fg-primary))] hover:text-fg-primary hover:ring-edge-strong focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)';

const iconButton =
    'flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-tertiary transition-colors hover:bg-surface-ground-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <header
        class="relative z-10 grid h-12 shrink-0 grid-cols-[1fr_auto_1fr] items-center gap-4 pr-2 pl-3 font-ui max-md:grid-cols-[1fr_auto]"
        :class="{
            'max-md:h-[calc(3rem+env(safe-area-inset-top))] max-md:pt-[env(safe-area-inset-top)]':
                phone,
        }"
    >
        <div class="flex min-w-0 items-center gap-1">
            <button
                type="button"
                class="lg:hidden"
                :class="[iconButton, { 'max-md:hidden': phone }]"
                :aria-label="$t('Open navigation')"
                @click="emit('menu')"
            >
                <Menu class="size-[18px]" :stroke-width="1.6" />
            </button>
            <button
                type="button"
                class="max-lg:hidden"
                :class="iconButton"
                :aria-label="
                    collapsed ? $t('Expand sidebar') : $t('Collapse sidebar')
                "
                :aria-expanded="!collapsed"
                @click="emit('toggle')"
            >
                <FilledIcon name="sidebar" />
            </button>
            <a
                :href="page.props.appUrl"
                class="flex size-8 shrink-0 items-center justify-center rounded-[8px] text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                :aria-label="page.props.name"
            >
                <span
                    class="flex h-[18px] w-[15.93px]"
                    aria-hidden="true"
                    v-html="serverosMark"
                />
            </a>
            <span
                class="mr-1.5 ml-0.5 h-4 w-px shrink-0 rotate-[18deg] bg-edge-strong"
                aria-hidden="true"
            />
            <WorkspaceMenu variant="crumb" class="min-w-0" />
        </div>

        <button
            type="button"
            class="group flex h-8 w-[min(460px,38vw)] cursor-pointer items-center gap-2 rounded-[10px] border-[0.5px] border-edge-control bg-surface-main px-2.5 text-left shadow-[0_1px_2px_rgb(16_18_40/0.05)] transition-colors hover:border-edge-strong focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) max-md:hidden dark:border-white/12 dark:bg-surface-raised dark:shadow-none dark:hover:border-white/20"
            aria-haspopup="dialog"
            data-test="topbar-search"
            @click="palette.show()"
        >
            <FilledIcon name="search-fill" :size="14" class="text-fg-muted" />
            <span
                class="min-w-0 flex-1 truncate text-[13px]/5 tracking-[-0.005em] text-fg-muted transition-colors group-hover:text-fg-tertiary"
                >{{ $t('Search pages and workspaces…') }}</span
            >
            <kbd
                class="flex h-[18px] shrink-0 items-center rounded-[5px] border-[0.5px] border-edge-control bg-surface-badge px-[5px] font-ui-mono text-[11px]/3.5 text-fg-tertiary dark:border-white/12 dark:bg-white/[0.06] pointer-coarse:hidden"
                aria-hidden="true"
                >⌘K</kbd
            >
        </button>

        <div class="flex min-w-0 items-center justify-end gap-1">
            <button
                type="button"
                class="mr-1 md:hidden"
                :class="raisedButton"
                :aria-label="$t('Search')"
                aria-haspopup="dialog"
                @click="palette.show()"
            >
                <FilledIcon name="search-fill" />
            </button>
            <IconTip v-if="discord" :label="$t('Join the Discord')">
                <a
                    :href="discord"
                    target="_blank"
                    rel="noopener"
                    class="mr-1 max-sm:hidden"
                    :class="raisedButton"
                    :aria-label="$t('Join the Discord')"
                >
                    <BrandLogo
                        name="discord"
                        :size="16"
                        class="pointer-events-none"
                    />
                </a>
            </IconTip>
            <IconTip v-if="rail.hidden.value" :label="$t('Show the side bar')">
                <button
                    type="button"
                    class="mr-1 max-lg:hidden"
                    :class="raisedButton"
                    :aria-label="$t('Show the side bar')"
                    @click="rail.toggle()"
                >
                    <ReIcon name="sidebar-right" :size="16" />
                </button>
            </IconTip>
            <AccountMenu display="avatar" side="bottom" align="end" />
        </div>
    </header>
</template>
