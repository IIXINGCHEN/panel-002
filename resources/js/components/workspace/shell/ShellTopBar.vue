<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Menu } from '@lucide/vue';
import ServerosLogo from '@/components/dash/ServerosLogo.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import AccountMenu from '@/components/workspace/AccountMenu.vue';
import WorkspaceMenu from '@/components/workspace/WorkspaceMenu.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useMobileLayout } from '@/composables/useMobileLayout';

const emit = defineEmits<{ menu: [] }>();

const page = usePage<{
    appUrl: string;
    name: string;
}>();
const palette = useCommandPalette();
// In the phone layout the tab bar replaces the menu button, and the bar pads itself clear of the notch.
const phone = useMobileLayout();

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
            <a
                :href="page.props.appUrl"
                class="flex h-8 shrink-0 items-center justify-center rounded-[8px] px-2 text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                :aria-label="page.props.name"
            >
                <ServerosLogo />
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
                class="md:hidden"
                :class="iconButton"
                :aria-label="$t('Search')"
                aria-haspopup="dialog"
                @click="palette.show()"
            >
                <FilledIcon name="search-fill" />
            </button>
            <span class="w-1 shrink-0" aria-hidden="true" />
            <AccountMenu display="avatar" side="bottom" align="end" />
        </div>
    </header>
</template>
