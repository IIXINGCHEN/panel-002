<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { Menu } from '@lucide/vue';
import type { Component } from 'vue';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { useAdminCurrent, useAdminNav } from '@/components/admin/adminNav';
import AdminSearch from '@/components/admin/AdminSearch.vue';
import AdminSidebar from '@/components/admin/AdminSidebar.vue';
import serverosMark from '@/components/dash/assets/serveros-mark.svg?raw';
import DashBreadcrumb from '@/components/dash/DashBreadcrumb.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import AccountMenu from '@/components/workspace/AccountMenu.vue';
import NotchToaster from '@/components/workspace/NotchToaster.vue';
import ShellPixels from '@/components/workspace/shell/ShellPixels.vue';
import type { DashCrumb } from '@/composables/useDashShell';
import { useDashShell } from '@/composables/useDashShell';

// The admin, in the new dashboard's frame: the pixel corner and a top bar with search, a sidebar with
// every admin page in sight, and each page in the panel under a header with its breadcrumb. Pages
// put their buttons in that header with <DashHeader>, as a workspace's pages do.

const page = usePage();
const nav = useAdminNav();
const current = useAdminCurrent(nav);
const shell = useDashShell();

const slotParts = import.meta.glob<Component>(
    '../../../vendor/serveroshq/*/resources/js/slots/layouts/AdminLayout/**/*.vue',
    { eager: true, import: 'default' },
);

const crumbs = computed<DashCrumb[]>(() => {
    if (shell.crumbs.value) return shell.crumbs.value;
    if (!current.value) return [{ label: 'Admin', href: '/admin' }];

    return [
        ...(current.value.group ? [{ label: current.value.group }] : []),
        { label: current.value.leaf.label, href: current.value.leaf.href },
    ];
});

const searching = ref(false);
const mobileOpen = ref(false);

watch(
    () => page.url,
    () => (mobileOpen.value = false),
);
function onKey(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    const typing =
        target?.closest('input, textarea, select, [contenteditable]') != null;
    if (
        (event.key === 'k' && (event.metaKey || event.ctrlKey)) ||
        (event.key === '/' && !typing)
    ) {
        event.preventDefault();
        searching.value = !searching.value;
    }
}

// The new dashboard's colours hang off this class, as on a workspace's pages.
onMounted(() => {
    document.documentElement.classList.add('dash-new');
    window.addEventListener('keydown', onKey);
});
onBeforeUnmount(() => {
    document.documentElement.classList.remove('dash-new');
    window.removeEventListener('keydown', onKey);
});

const iconButton =
    'flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <div
        class="ds-root admin-shell relative flex h-dvh flex-col overflow-hidden bg-surface-ground font-ui text-fg-primary antialiased"
    >
        <a
            href="#main"
            class="sr-only z-50 rounded-[6px] bg-surface-raised px-3 py-1.5 text-xs focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:outline-2 focus:outline-(--ds-ring)"
        >
            Skip to content
        </a>

        <ShellPixels />

        <header
            class="relative z-10 grid h-12 shrink-0 grid-cols-[1fr_auto_1fr] items-center gap-4 pr-2 pl-3 max-md:grid-cols-[1fr_auto]"
        >
            <div class="flex min-w-0 items-center gap-1">
                <button
                    type="button"
                    class="lg:hidden"
                    :class="iconButton"
                    aria-label="Open navigation"
                    @click="mobileOpen = true"
                >
                    <Menu class="size-[18px]" :stroke-width="1.6" />
                </button>
                <a
                    href="/admin"
                    class="flex size-8 shrink-0 items-center justify-center rounded-[8px] text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                    aria-label="Admin overview"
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
                <span
                    class="truncate text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >Admin</span
                >
            </div>

            <button
                type="button"
                class="group flex h-8 w-[min(460px,38vw)] cursor-pointer items-center gap-2 rounded-[10px] border-[0.5px] border-edge-control bg-surface-main px-2.5 text-left shadow-[0_1px_2px_rgb(16_18_40/0.05)] transition-colors hover:border-edge-strong focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) max-md:hidden dark:border-white/12 dark:bg-surface-raised dark:shadow-none dark:hover:border-white/20"
                aria-haspopup="dialog"
                @click="searching = true"
            >
                <FilledIcon
                    name="search-fill"
                    :size="14"
                    class="text-fg-muted"
                />
                <span
                    class="min-w-0 flex-1 truncate text-[13px]/5 tracking-[-0.005em] text-fg-muted transition-colors group-hover:text-fg-tertiary"
                    >Search pages, people and workspaces…</span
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
                    class="mr-1 flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] bg-surface-main text-fg-tertiary shadow-panel ring-[0.5px] ring-edge-panel hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) md:hidden"
                    aria-label="Search"
                    aria-haspopup="dialog"
                    @click="searching = true"
                >
                    <FilledIcon name="search-fill" />
                </button>
                <AccountMenu display="avatar" side="bottom" align="end" />
            </div>
        </header>

        <div class="relative z-10 flex min-h-0 flex-1 pr-2 pb-2 max-lg:p-0">
            <aside class="hidden w-[248px] shrink-0 lg:block">
                <AdminSidebar />
            </aside>

            <div
                class="relative isolate flex min-h-0 min-w-0 flex-1 flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-panel bg-surface-main shadow-panel max-lg:rounded-none max-lg:border-x-0 max-lg:border-b-0"
            >
                <header
                    class="flex h-12 shrink-0 items-center gap-2.5 border-b-[0.5px] border-edge bg-surface-main pr-4 pl-5 font-ui max-lg:pl-4 max-sm:h-auto max-sm:min-h-12 max-sm:flex-wrap max-sm:gap-y-2 max-sm:py-2"
                >
                    <nav
                        aria-label="Breadcrumb"
                        class="flex min-w-0 items-center gap-2.5 overflow-hidden"
                    >
                        <DashBreadcrumb :crumbs="crumbs" :leading="false" />
                    </nav>
                    <div
                        id="dash-header-meta"
                        class="flex min-w-0 items-center gap-2 empty:hidden max-md:hidden"
                    />
                    <span class="min-w-0 flex-1" />
                    <div
                        id="dash-header-actions"
                        class="flex shrink-0 items-center gap-2 empty:hidden max-sm:min-w-0 max-sm:shrink max-sm:flex-wrap"
                    />
                </header>

                <!-- scroll-region: Inertia resets (or keeps) its scroll between pages, as it does the window's. -->
                <main
                    id="main"
                    scroll-region
                    class="relative min-h-0 min-w-0 flex-1 overflow-y-auto overscroll-contain"
                >
                    <slot />
                    <ExtensionSlot
                        name="layouts/AdminLayout/main-end"
                        :parts="slotParts"
                    />
                </main>
            </div>
            <ExtensionSlot
                name="layouts/AdminLayout/after-main"
                :parts="slotParts"
            />
        </div>

        <Sheet v-model:open="mobileOpen">
            <SheetContent
                side="left"
                class="w-[264px] gap-0 border-edge bg-surface-ground p-0 pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] font-ui text-fg-primary [&>button]:hidden"
            >
                <SheetTitle class="sr-only">Navigation</SheetTitle>
                <SheetDescription class="sr-only">Admin pages</SheetDescription>
                <AdminSidebar class="pt-2" />
            </SheetContent>
        </Sheet>

        <AdminSearch v-model:open="searching" />
        <NotchToaster />
    </div>
</template>
