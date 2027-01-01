<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { ChevronLeft, Menu, Search } from '@lucide/vue';
import { computed } from 'vue';
import DashBreadcrumb from '@/components/dash/DashBreadcrumb.vue';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import WorkspaceMenu from '@/components/workspace/WorkspaceMenu.vue';
import { useAutoCrumbs } from '@/components/workspace/shell/useAutoCrumbs';
import { useAssistant } from '@/composables/useAssistant';
import { useCommandPalette } from '@/composables/useCommandPalette';
import { useDashShell } from '@/composables/useDashShell';
import { useMobileLayout } from '@/composables/useMobileLayout';
import { pageGuides } from '@/lib/guides';

const {
    menu = true,
    inPanel = false,
    collapsed = false,
} = defineProps<{
    menu?: boolean;
    /** In the new dashboard: the sidebar has the workspace and search. */
    inPanel?: boolean;
    /** The new dashboard's sidebar is closed: the button that opens it is here. */
    collapsed?: boolean;
}>();

const emit = defineEmits<{ menu: []; toggle: [] }>();

const shell = useDashShell();
const auto = useAutoCrumbs();
const palette = useCommandPalette();
const assistant = useAssistant();

const crumbs = computed(() => shell.crumbs.value ?? auto.value);

const page = usePage();
const guide = computed(
    () => shell.guide.value ?? pageGuides[page.component] ?? '/',
);

// The phone layout, under 768px: the page's name with a way back to the page above it, as a
// phone app's header has, in place of the breadcrumb trail.
const phone = useMobileLayout();
const title = computed(() => crumbs.value.at(-1)?.label ?? '');
const back = computed(
    () => crumbs.value.slice(0, -1).findLast((crumb) => !!crumb.href) ?? null,
);

const iconButton =
    'flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-secondary focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)';
</script>

<template>
    <header
        class="flex shrink-0 items-center gap-2.5 border-b-[0.5px] border-edge bg-surface-main pr-4 font-ui"
        :class="
            inPanel
                ? 'h-12 pl-5 max-lg:pl-4 max-sm:h-auto max-sm:min-h-12 max-sm:flex-wrap max-sm:gap-y-2 max-sm:py-2 lg:pr-3'
                : 'h-14 pl-5 max-lg:pl-3 max-sm:h-auto max-sm:min-h-14 max-sm:py-2'
        "
    >
        <button
            v-if="menu && !inPanel"
            type="button"
            class="-ml-1 window-lg:hidden"
            :class="iconButton"
            :aria-label="$t('Open navigation')"
            @click="emit('menu')"
        >
            <Menu class="size-[18px]" :stroke-width="1.6" />
        </button>
        <button
            v-if="inPanel && collapsed"
            type="button"
            class="-ml-2 max-window-lg:hidden"
            :class="iconButton"
            :aria-label="$t('Expand sidebar')"
            aria-expanded="false"
            @click="emit('toggle')"
        >
            <ReIcon name="sidebar-open" :size="17" />
        </button>
        <div
            v-if="phone && inPanel && title"
            class="-ml-2 flex min-w-0 items-center gap-0.5 window-md:hidden"
            data-test="mobile-header"
        >
            <Link
                v-if="back?.href"
                :href="back.href"
                class="flex size-9 shrink-0 items-center justify-center rounded-full text-fg-secondary transition-colors focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) active:bg-surface-hover"
                :aria-label="$t('Back to :page', { page: back.label })"
            >
                <ChevronLeft class="size-5" :stroke-width="1.9" />
            </Link>
            <span
                class="min-w-0 truncate font-semibold tracking-[-0.02em] text-fg-primary"
                :class="back?.href ? 'text-[17px]/6' : 'pl-2 text-[21px]/7'"
                >{{ title }}</span
            >
        </div>
        <nav
            :aria-label="$t('Breadcrumb')"
            class="flex min-w-0 items-center gap-2.5 overflow-hidden"
            :class="{ 'max-window-md:hidden': phone && inPanel && title }"
        >
            <WorkspaceMenu v-if="!inPanel" variant="crumb" class="shrink-0" />
            <DashBreadcrumb
                :crumbs="crumbs"
                :leading="!inPanel"
                :class="{ 'max-sm:hidden': !inPanel }"
            />
        </nav>
        <div
            id="dash-header-meta"
            class="flex min-w-0 items-center gap-2 empty:hidden max-md:hidden"
        />
        <span class="min-w-0 flex-1" />
        <!-- On a phone they go last, so where there's no room for both the guide stays beside the title,
             and it keeps its word where there are none. -->
        <div
            id="dash-header-actions"
            class="peer flex shrink-0 items-center gap-2 empty:hidden max-sm:order-1 max-sm:min-w-0 max-sm:shrink max-sm:flex-wrap"
        />
        <GuideButton
            :to="guide"
            :label="guide === '/' ? $t('Docs') : undefined"
            size="md"
            class="max-sm:peer-[:not(:empty)]:w-8 max-sm:peer-[:not(:empty)]:justify-center max-sm:peer-[:not(:empty)]:px-0 max-sm:peer-[:not(:empty)]:[&>span:last-child]:sr-only"
            data-test="header-guide"
        />
        <IconTip v-if="inPanel" :label="$t('Ask AI')" hint="⌘J">
            <button
                type="button"
                class="max-window-lg:hidden"
                :class="[
                    iconButton,
                    assistant.open.value && 'bg-surface-hover text-fg-primary!',
                ]"
                :aria-label="$t('Ask AI')"
                :aria-pressed="assistant.open.value"
                data-test="header-ask-ai"
                @click="assistant.toggle()"
            >
                <AssistantRobot small still class="-mt-px size-7 shrink-0" />
            </button>
        </IconTip>
        <button
            v-if="!inPanel"
            type="button"
            class="window-md:hidden"
            :class="iconButton"
            :aria-label="$t('Search')"
            aria-haspopup="dialog"
            @click="palette.show()"
        >
            <Search class="size-4" :stroke-width="1.6" />
        </button>
    </header>
</template>
