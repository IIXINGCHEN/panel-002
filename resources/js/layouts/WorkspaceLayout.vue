<script setup lang="ts">
import SubscriptionBanner from '@/components/workspace/SubscriptionBanner.vue';
import { useSubscriptionNotice } from '@/composables/useSubscriptionNotice';
import { usePage } from '@inertiajs/vue3';
import {
    computed,
    defineAsyncComponent,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import NotchToaster from '@/components/workspace/NotchToaster.vue';
import type AssistantPanelComponent from '@/components/workspace/AssistantPanel.vue';
import PageLoadingSkeleton from '@/components/workspace/PageLoadingSkeleton.vue';
import WorkspacePageSkeleton from '@/components/workspace/WorkspacePageSkeleton.vue';
import AppHeader from '@/components/workspace/shell/AppHeader.vue';
import AppSidebar from '@/components/workspace/shell/AppSidebar.vue';
import DropToDeploy from '@/components/workspace/shell/DropToDeploy.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import type { Component } from 'vue';
import AccountMenu from '@/components/workspace/AccountMenu.vue';
import SidebarHead from '@/components/workspace/shell/SidebarHead.vue';
import SettingsSidebar from '@/components/workspace/settings/SettingsSidebar.vue';
import { backHref, useSettingsNav } from '@/components/workspace/settingsNav';
import PaneledSidebar from '@/components/workspace/shell/PaneledSidebar.vue';
import ShellTopBar from '@/components/workspace/shell/ShellTopBar.vue';
import ConnectionBar from '@/components/workspace/shell/mobile/ConnectionBar.vue';
import MobileMoreSheet from '@/components/workspace/shell/mobile/MobileMoreSheet.vue';
import MobileTabBar from '@/components/workspace/shell/mobile/MobileTabBar.vue';
import PullIndicator from '@/components/workspace/shell/mobile/PullIndicator.vue';
import { usePullToRefresh } from '@/components/workspace/shell/mobile/usePullToRefresh';
import ThemeDraftBar from '@/components/workspace/ThemeDraftBar.vue';
import { useAssistant } from '@/composables/useAssistant';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { useKeyboardInset } from '@/composables/useKeyboardInset';
import { useMobileLayout } from '@/composables/useMobileLayout';
import { useDashShell } from '@/composables/useDashShell';
import { usePageWidth } from '@/composables/usePageWidth';
import { useWorkspaceSwitch } from '@/composables/useWorkspaceSwitch';
import { usePageLoading } from '@/composables/usePageLoading';
import { usePanelUpdates } from '@/composables/usePanelUpdates';
import { focusWhenReady } from '@/lib/focusWhenReady';
import { preloadWorkspacePages } from '@/lib/pages';

// Dialogs and panels an extension shows over any workspace page (opened from its menu items).
const overlayParts = import.meta.glob<Component>(
    '../../../vendor/serveroshq/*/resources/js/slots/layouts/WorkspaceLayout/**/*.vue',
    { eager: true, import: 'default' },
);

const AgentsSidebar = defineAsyncComponent(
    () => import('@/components/agents/AgentsSidebar.vue'),
);
const AssistantPanel = defineAsyncComponent(
    () => import('@/components/workspace/AssistantPanel.vue'),
);
const CommandPalette = defineAsyncComponent(
    () => import('@/components/workspace/CommandPalette.vue'),
);
const WhatsNewDialog = defineAsyncComponent(
    () => import('@/components/workspace/WhatsNewDialog.vue'),
);

const subscriptionNotice = useSubscriptionNotice();
usePanelUpdates();

const NO_SIDEBAR = ['workspace/WorkflowEditor'];
const OWN_HEADER = ['workspace/AgentTaskShow'];

const page = usePage<{ workspace?: { slug: string; name: string } }>();
const shell = useDashShell();
const { isNew: paneled } = useDashboardDesign();
const { switchingTo } = useWorkspaceSwitch();
const { loading: pageLoading, shape: pageShape } = usePageLoading();
const { open: searching } = useCommandPalette();
const mobileOpen = ref(false);
const pageWidths = usePageWidth(
    useTemplateRef<HTMLElement>('content'),
    useTemplateRef<HTMLElement>('panel'),
);

// The phone layout (SERVEROS_MOBILE), under 768px: a tab bar with More for the rest of the
// sidebar, pull to refresh on the page, and a line when the panel can't be reached.
const phone = useMobileLayout();
const moreOpen = ref(false);
const scroller = useTemplateRef<HTMLElement>('scroller');
const {
    distance: pullDistance,
    refreshing: pullRefreshing,
    dragging: pullDragging,
} = usePullToRefresh(scroller, phone);
useKeyboardInset(phone);

// On <html>, so dialogs, which open outside the layout, turn into bottom sheets too (app.css).
watch(
    phone,
    (on) => document.documentElement.classList.toggle('mobile-ui', on),
    { immediate: true },
);

// A task's own page keeps the agents sidebar (its other tasks, like threads). The Agents
// overview is a page of the workspace like any other, on the workspace's sidebar.
const inAgents = computed(() => page.component === 'workspace/AgentTaskShow');

const sidebarMode = computed(() => {
    const mode =
        shell.sidebar.value ??
        (NO_SIDEBAR.includes(page.component) ? 'none' : 'app');

    // The new dashboard keeps one sidebar on every page: Settings' own list is part of it.
    return paneled.value && mode === 'custom' ? 'app' : mode;
});

// On a settings page the new dashboard's sidebar is the settings menu, with a way back, so there's
// only ever one menu. Pages of their own that the menu lists (Partners) keep it too.
const settingsNav = useSettingsNav();
const inSettings = computed(
    () =>
        paneled.value &&
        settingsNav.value.some((group) =>
            group.items.some((item) => item.current),
        ),
);

const ownHeader = computed(() => OWN_HEADER.includes(page.component));

const COLLAPSED_KEY = 'workspace-sidebar-collapsed';
const collapsed = ref(savedCollapsed());

// Read before the first paint, so a sidebar left closed doesn't open and slide shut on every load.
function savedCollapsed(): boolean {
    try {
        return window.localStorage.getItem(COLLAPSED_KEY) === '1';
    } catch {
        return false;
    }
}

// The settings menu is for reading, so it's never down to icons.
const narrow = computed(() => collapsed.value && !inSettings.value);

function toggleCollapsed(): void {
    collapsed.value = !collapsed.value;

    try {
        window.localStorage.setItem(COLLAPSED_KEY, collapsed.value ? '1' : '0');
    } catch {}
}

const {
    open: assistantOpen,
    expanded: assistantExpanded,
    toggle: toggleAssistant,
    activity: assistantActivity,
} = useAssistant();

const assistantLoaded = ref(assistantOpen.value);
const paletteLoaded = ref(searching.value);

const isDesktop = ref(false);
let desktopQuery: MediaQueryList | undefined;
function syncDesktop(): void {
    isDesktop.value = desktopQuery?.matches ?? false;
}
const assistantPanel =
    useTemplateRef<InstanceType<typeof AssistantPanelComponent>>(
        'assistantPanel',
    );
const assistantSheet =
    useTemplateRef<InstanceType<typeof AssistantPanelComponent>>(
        'assistantSheet',
    );

function onShortcut(event: KeyboardEvent): void {
    if (!event.metaKey && !event.ctrlKey) {
        return;
    }

    const key = event.key.toLowerCase();

    if (key === 'j') {
        event.preventDefault();
        toggleAssistant();
    } else if (key === 'k') {
        event.preventDefault();
        searching.value = !searching.value;
    }
}

// On first open the panel's code may still be loading when the slide-in ends, so focus
// waits for whichever comes last instead of a fixed timer.
let cancelAssistantFocus: (() => void) | undefined;

watch(assistantOpen, (open) => {
    cancelAssistantFocus?.();
    cancelAssistantFocus = undefined;

    if (open) {
        assistantLoaded.value = true;
        mobileOpen.value = false;
        moreOpen.value = false;
        cancelAssistantFocus = focusWhenReady(
            () => assistantPanel.value ?? assistantSheet.value,
            220,
        );
    }
});

watch(searching, (open) => {
    if (open) {
        paletteLoaded.value = true;
        mobileOpen.value = false;
        moreOpen.value = false;
    }
});

// The new dashboard's colours live on <html>, so menus and dialogs outside the layout get them too.
function markDesign(on: boolean): void {
    document.documentElement.classList.toggle('dash-new', on);
}

watch(paneled, markDesign);

onMounted(() => {
    markDesign(paneled.value);
    window.addEventListener('keydown', onShortcut);
    desktopQuery = window.matchMedia('(min-width: 64rem)');
    syncDesktop();
    desktopQuery.addEventListener('change', syncDesktop);

    preloadWorkspacePages();
});
onBeforeUnmount(() => {
    cancelAssistantFocus?.();
    markDesign(false);
    document.documentElement.classList.remove('mobile-ui');
    window.removeEventListener('keydown', onShortcut);
    desktopQuery?.removeEventListener('change', syncDesktop);
});

watch(
    () => page.url,
    () => {
        mobileOpen.value = false;
        moreOpen.value = false;
    },
);
</script>

<template>
    <div
        class="ds-root flex h-dvh flex-col overflow-hidden"
        :style="
            phone
                ? {
                      paddingLeft: 'env(safe-area-inset-left)',
                      paddingRight: 'env(safe-area-inset-right)',
                      // The tab bar with Murphy standing over it.
                      '--mobile-tabbar':
                          'calc(84px - min(22px, env(safe-area-inset-bottom, 0px)))',
                  }
                : undefined
        "
        :class="
            paneled
                ? 'bg-surface-ground'
                : subscriptionNotice?.tone === 'urgent'
                  ? 'bg-(--ds-amber-bg)'
                  : 'bg-surface-sidebar'
        "
    >
        <SubscriptionBanner
            v-if="!paneled || subscriptionNotice?.tone === 'brand'"
        />
        <div
            class="relative flex min-h-0 flex-1 overflow-hidden font-ui text-fg-primary antialiased"
            :class="paneled ? 'flex-col bg-surface-ground' : 'bg-surface-main'"
            :style="{ '--rail-offset': '3.5rem' }"
        >
            <a
                href="#main"
                class="sr-only z-50 rounded-[6px] bg-surface-raised px-3 py-1.5 text-xs focus:not-sr-only focus:fixed focus:top-2 focus:left-2 focus:outline-2 focus:outline-(--ds-ring)"
            >
                {{ ' ' + $t('Skip to content') + ' ' }}
            </a>

            <!-- Under 1024px the sidebar is out of view, so its logo, workspace, search and account
                 sit in a bar at the top instead. -->
            <ShellTopBar
                v-if="paneled"
                data-theme-part="topbar"
                class="lg:hidden"
                @menu="mobileOpen = true"
            />

            <div
                :class="
                    paneled ? 'relative z-10 flex min-h-0 flex-1' : 'contents'
                "
            >
                <aside
                    v-show="sidebarMode !== 'none'"
                    data-theme-part="sidebar"
                    class="relative hidden shrink-0 transition-[width] duration-200 ease-out motion-reduce:transition-none"
                    :class="[
                        paneled
                            ? 'lg:flex lg:flex-col'
                            : 'border-r-[0.5px] border-edge bg-surface-sidebar lg:block',
                        narrow && sidebarMode === 'app'
                            ? paneled
                                ? 'w-[60px]'
                                : 'w-14'
                            : paneled
                              ? 'w-[248px]'
                              : 'w-[224px]',
                    ]"
                >
                    <SidebarHead
                        v-if="paneled && sidebarMode === 'app' && !inSettings"
                        :collapsed="collapsed"
                        @toggle="toggleCollapsed"
                    />
                    <div
                        v-show="sidebarMode === 'custom'"
                        id="dash-sidebar-custom"
                        class="h-full overflow-hidden"
                    />
                    <div
                        v-if="sidebarMode === 'app'"
                        class="relative min-h-0 grow overflow-hidden"
                        :class="{ 'h-full': !paneled }"
                    >
                        <Transition
                            :name="
                                inAgents || inSettings
                                    ? 'side-to-agents'
                                    : 'side-to-servers'
                            "
                        >
                            <AgentsSidebar
                                v-if="inAgents"
                                key="agents"
                                class="absolute inset-0"
                                :collapsed="collapsed"
                                collapsible
                                @toggle="toggleCollapsed"
                            />
                            <SettingsSidebar
                                v-else-if="inSettings"
                                key="settings"
                                class="absolute inset-0"
                                paneled
                                :groups="settingsNav"
                                :back-href="
                                    backHref(page.props.workspace?.slug ?? '')
                                "
                                :back-label="
                                    $t('Back to :name', {
                                        name: String(
                                            page.props.workspace?.name ?? '',
                                        ),
                                    })
                                "
                            />
                            <PaneledSidebar
                                v-else-if="paneled"
                                key="paneled"
                                class="absolute inset-0"
                                :collapsed="collapsed"
                            />
                            <AppSidebar
                                v-else
                                key="servers"
                                class="absolute inset-0"
                                :collapsed="collapsed"
                                collapsible
                                @toggle="toggleCollapsed"
                            />
                        </Transition>
                    </div>
                    <div
                        v-if="paneled && sidebarMode === 'app'"
                        class="shrink-0 px-3 pb-2.5"
                    >
                        <AccountMenu
                            display="row"
                            side="top"
                            :collapsed="narrow"
                        />
                    </div>
                </aside>

                <!-- It keeps the width of a phone: Ask AI, expanded, takes half the window only
                     where that leaves this much. -->
                <div
                    ref="content"
                    data-theme-part="content"
                    class="relative isolate flex min-h-0 min-w-0 flex-1 flex-col bg-surface-main lg:min-w-94"
                    :class="[
                        pageWidths,
                        paneled && [
                            'overflow-hidden border-edge-panel max-lg:border-t-[0.5px]',
                            {
                                'lg:border-l-[0.5px]': sidebarMode !== 'none',
                            },
                        ],
                    ]"
                >
                    <SubscriptionBanner
                        v-if="paneled && subscriptionNotice?.tone !== 'brand'"
                    />
                    <AppHeader
                        data-theme-part="topbar"
                        :in-panel="paneled"
                        :collapsed="sidebarMode === 'app' && narrow"
                        :class="{ 'lg:hidden': ownHeader }"
                        @menu="mobileOpen = true"
                        @toggle="toggleCollapsed"
                    />

                    <main
                        id="main"
                        data-theme-part="main"
                        class="relative isolate flex min-h-0 min-w-0 grow flex-col overflow-hidden"
                    >
                        <ConnectionBar v-if="phone" />
                        <PullIndicator
                            v-if="phone"
                            :distance="pullDistance"
                            :refreshing="pullRefreshing"
                        />
                        <div
                            class="assistant-page-glow pointer-events-none absolute inset-0 z-20 rounded-[inherit]"
                            :class="{
                                'is-on':
                                    assistantActivity === 'working' ||
                                    assistantActivity === 'waiting',
                            }"
                            :style="{
                                '--assistant-page-glow':
                                    assistantActivity === 'waiting'
                                        ? '245 158 11'
                                        : '94 113 242',
                            }"
                            aria-hidden="true"
                        />
                        <div
                            ref="scroller"
                            class="min-h-0 grow overflow-y-auto overscroll-contain"
                            :class="{
                                'max-window-md:pb-[calc(var(--mobile-tabbar)+env(safe-area-inset-bottom,0px))]':
                                    phone,
                                'transition-transform duration-300 ease-[cubic-bezier(0.23,1,0.32,1)] motion-reduce:transition-none':
                                    !pullDragging,
                            }"
                            :style="
                                pullDistance
                                    ? {
                                          transform: `translateY(${pullDistance}px)`,
                                      }
                                    : undefined
                            "
                        >
                            <WorkspacePageSkeleton v-if="switchingTo" />
                            <slot v-else />
                        </div>
                        <Transition
                            enter-active-class="transition-opacity duration-150 ease-out motion-reduce:transition-none"
                            enter-from-class="opacity-0"
                            leave-active-class="transition-opacity duration-300 ease-out motion-reduce:transition-none"
                            leave-to-class="opacity-0"
                        >
                            <PageLoadingSkeleton
                                v-if="pageLoading && !switchingTo"
                                :shape="pageShape"
                                class="absolute inset-0 z-10 overflow-hidden"
                            />
                        </Transition>
                    </main>
                </div>

                <div
                    v-if="isDesktop"
                    id="assistant-panel"
                    ref="panel"
                    data-theme-part="assistant"
                    class="hidden shrink overflow-hidden transition-[width,opacity] duration-300 ease-[cubic-bezier(0.32,0.72,0,1)] motion-reduce:transition-none lg:block"
                    :class="
                        assistantOpen
                            ? 'opacity-100'
                            : 'pointer-events-none opacity-0'
                    "
                    :style="{
                        width: assistantOpen
                            ? assistantExpanded
                                ? '50%'
                                : '400px'
                            : '0px',
                    }"
                    :inert="!assistantOpen"
                    @keydown.esc="assistantOpen = false"
                >
                    <div
                        class="h-full overflow-hidden bg-surface-main"
                        :class="[
                            assistantExpanded
                                ? 'w-full min-w-[400px]'
                                : 'w-[400px]',
                            paneled
                                ? 'border-l-[0.5px] border-edge-panel'
                                : 'border-l-[0.5px] border-edge',
                        ]"
                    >
                        <AssistantPanel
                            v-if="assistantLoaded"
                            ref="assistantPanel"
                            @close="assistantOpen = false"
                        />
                    </div>
                </div>
            </div>

            <MobileTabBar
                v-if="phone"
                :more-open="moreOpen"
                @more="moreOpen = true"
            />
            <MobileMoreSheet v-if="phone" v-model:open="moreOpen" />

            <Sheet v-model:open="mobileOpen">
                <SheetContent
                    side="left"
                    class="w-[264px] gap-0 border-edge bg-surface-sidebar p-0 pt-[env(safe-area-inset-top)] pb-[env(safe-area-inset-bottom)] font-ui text-fg-primary [&>button]:hidden"
                >
                    <SheetTitle class="sr-only">{{
                        $t('Navigation')
                    }}</SheetTitle>
                    <SheetDescription class="sr-only">
                        {{
                            ' ' +
                            $t('Workspace navigation and account menu') +
                            ' '
                        }}
                    </SheetDescription>
                    <AgentsSidebar
                        v-if="inAgents"
                        closable
                        @close="mobileOpen = false"
                    />
                    <PaneledSidebar v-else-if="paneled" class="pt-2" />
                    <AppSidebar v-else closable @close="mobileOpen = false" />
                </SheetContent>
            </Sheet>

            <Sheet
                :open="assistantOpen && !isDesktop"
                @update:open="(value) => (assistantOpen = value)"
            >
                <SheetContent
                    side="right"
                    data-assistant-sheet
                    class="w-full gap-0 border-edge bg-surface-main p-0 max-sm:border-l-0 sm:max-w-[420px] [&>button]:hidden"
                >
                    <SheetTitle class="sr-only">{{ $t('Ask AI') }}</SheetTitle>
                    <SheetDescription class="sr-only">
                        {{
                            ' ' +
                            $t(
                                'Ask questions and get things done in your workspace',
                            ) +
                            ' '
                        }}
                    </SheetDescription>
                    <AssistantPanel
                        v-if="assistantLoaded"
                        ref="assistantSheet"
                        @close="assistantOpen = false"
                    />
                </SheetContent>
            </Sheet>

            <DropToDeploy v-if="paneled" />
            <ExtensionSlot
                name="layouts/WorkspaceLayout/overlays"
                :parts="overlayParts"
            />
            <CommandPalette
                v-if="paletteLoaded"
                v-model:open="searching"
                :manage-shortcut="false"
            />
            <WhatsNewDialog />
            <NotchToaster />
            <ThemeDraftBar />
        </div>
    </div>
</template>

<style scoped>
.side-to-agents-enter-active,
.side-to-agents-leave-active,
.side-to-servers-enter-active,
.side-to-servers-leave-active {
    transition:
        transform 320ms cubic-bezier(0.32, 0.72, 0, 1),
        opacity 220ms ease;
}
.side-to-agents-enter-from,
.side-to-servers-leave-to {
    transform: translateX(28%);
    opacity: 0;
}
.side-to-agents-leave-to,
.side-to-servers-enter-from {
    transform: translateX(-28%);
    opacity: 0;
}
@media (prefers-reduced-motion: reduce) {
    .side-to-agents-enter-active,
    .side-to-agents-leave-active,
    .side-to-servers-enter-active,
    .side-to-servers-leave-active {
        transition: opacity 150ms ease;
    }
    .side-to-agents-enter-from,
    .side-to-agents-leave-to,
    .side-to-servers-enter-from,
    .side-to-servers-leave-to {
        transform: none;
    }
}
</style>
