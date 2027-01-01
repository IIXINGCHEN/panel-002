<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { computed, nextTick, onBeforeUnmount, onMounted, provide } from 'vue';
import DashCustomSidebar from '@/components/dash/DashCustomSidebar.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import SettingsMobileNav from '@/components/workspace/settings/SettingsMobileNav.vue';
import SettingsSidebar from '@/components/workspace/settings/SettingsSidebar.vue';
import {
    SETTINGS_PAGE,
    SETTINGS_SECTIONS,
} from '@/components/workspace/settings/sections';
import { backHref, useSettingsNav } from '@/components/workspace/settingsNav';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import type { DashCrumb } from '@/composables/useDashShell';
import type { Workspace } from '@/types';

const page = usePage<{ workspace: Workspace }>();
const groups = useSettingsNav();
// In the new dashboard the settings menu is WorkspaceLayout's, so it stays put between pages.
const { isNew } = useDashboardDesign();

provide(SETTINGS_SECTIONS, true);

const current = computed(() => {
    for (const group of groups.value) {
        const item = group.items.find((entry) => entry.current);

        if (item) {
            return { group, item };
        }
    }

    return null;
});

provide(
    SETTINGS_PAGE,
    computed(() => (isNew.value ? (current.value?.item.label ?? null) : null)),
);

const ownSidebar = computed(() => current.value?.group.inSidebar !== false);

const settingsHref = computed(() => groups.value[0]?.items[0]?.href);

const crumbs = computed<DashCrumb[] | undefined>(() => {
    if (!current.value) {
        return undefined;
    }

    const { group, item } = current.value;

    return [
        group.inSidebar
            ? { label: trans('Settings'), href: settingsHref.value }
            : { label: group.label, href: group.href },
        { label: item.label },
    ];
});

function revealHash(): void {
    const id = window.location.hash.slice(1);
    const target = id ? document.getElementById(id) : null;

    if (!target) {
        return;
    }

    target.scrollIntoView({ block: 'start', behavior: 'smooth' });
    target.classList.remove('settings-found');
    void target.offsetWidth;
    target.classList.add('settings-found');
}

let stopNavigate: (() => void) | undefined;

onMounted(() => {
    void nextTick(revealHash);
    stopNavigate = router.on('navigate', () => {
        void nextTick(revealHash);
    });
});

onBeforeUnmount(() => stopNavigate?.());
</script>

<template>
    <DashHeader :crumbs="crumbs" />

    <DashCustomSidebar v-if="ownSidebar && !isNew">
        <SettingsSidebar
            :groups="groups"
            :back-href="backHref(page.props.workspace.slug)"
            :back-label="
                $t('Back to :name', { name: String(page.props.workspace.name) })
            "
        />
    </DashCustomSidebar>

    <div
        data-theme-part="page"
        class="workspace-panel mx-auto flex min-h-full w-full font-ui text-fg-secondary"
        :class="
            isNew
                ? 'max-w-[800px] px-5 pt-6 pb-20 sm:px-10 lg:pt-12'
                : 'max-w-[940px] flex-col px-5 pt-5 pb-16 sm:px-10 lg:pt-9'
        "
    >
        <div
            class="flex min-w-0 flex-1 flex-col"
            :class="{ 'settings-plain': isNew }"
        >
            <SettingsMobileNav
                v-if="ownSidebar"
                class="mb-6 lg:hidden"
                :groups="groups"
            />

            <header
                v-if="current"
                data-theme-part="page-header"
                class="flex flex-col gap-1 pb-2"
            >
                <h1
                    data-theme-part="page-title"
                    :class="
                        isNew
                            ? 'text-[24px]/8 tracking-[-0.03em]'
                            : 'text-[20px]/7 tracking-[-0.015em]'
                    "
                    class="font-medium text-fg-primary"
                >
                    {{ current.item.label }}
                </h1>
                <p
                    v-if="current.item.description"
                    class="text-[13px]/5 tracking-[-0.005em] text-fg-tertiary"
                >
                    {{ current.item.description }}
                </p>
            </header>

            <div class="settings-body flex min-w-0 flex-col">
                <slot />
            </div>
        </div>
    </div>
</template>

<style>
/* The new dashboard: a section is its name, a line about it, then one card. The tray around the card,
   its icon and the rules between sections all said the same thing the space already says. */
.settings-plain .settings-section {
    padding-block: 20px;
    border-top: 0;
}

.settings-plain .dash-tray {
    padding: 0;
    border: 0;
    border-radius: 0;
    background: none;
    box-shadow: none;
}

.settings-plain .dash-tray-head {
    align-items: flex-end;
    min-height: 0;
    padding: 0 0 12px;
}

.settings-plain .dash-tray-head > span:first-child:not(.grow) {
    display: none;
}

.settings-plain .dash-tray-head [data-guide] {
    margin-block: 0;
}

/* With no icon to line up with, what's under the title on a phone starts where the title does. */
.settings-plain .dash-tray-side {
    padding-left: 0;
}

.settings-plain .dash-tray-head > div:has(> h2) {
    flex: 1 1 0%;
    flex-direction: column;
    align-items: flex-start;
    gap: 2px;
}

.settings-plain .dash-tray-head > .grow {
    display: none;
}

.settings-plain .dash-tray-head h2 {
    font-size: 15px;
    letter-spacing: -0.015em;
}

.settings-plain .dash-tray-head h2 + span {
    max-width: 84ch;
    overflow: visible;
    color: var(--dash-fg-tertiary);
    white-space: normal;
    text-wrap: pretty;
}

/* The page's first section is what its title already names, so it starts with the card. */
.settings-plain
    .settings-section:not(.settings-section ~ .settings-section)
    .settings-lead
    > .dash-tray-head
    h2 {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip-path: inset(50%);
}

.settings-plain
    .settings-section:not(.settings-section ~ .settings-section):has(
        > .settings-lead
    ) {
    padding-top: 0;
}

.settings-plain:has(> header > p)
    .settings-section:not(.settings-section ~ .settings-section)
    .settings-lead
    > .dash-tray-head:not(:has(button, a)) {
    display: none;
}

.settings-plain:has(> header > p)
    .settings-section:not(.settings-section ~ .settings-section):has(
        > .settings-lead
    ) {
    padding-top: 16px;
}

/* On a phone too the line stays under the title, not in the card. */
.settings-plain .dash-tray-head h2 + span > span {
    display: inline;
}

.settings-plain .settings-note {
    display: none;
}

.settings-plain .dash-tray-panel {
    padding-top: 0;
    border: 1px solid var(--dash-edge);
    border-radius: 12px;
    background-color: var(--dash-bg-card);
    box-shadow: none;
    --ds-divider: var(--dash-edge-row);
}

/* Sections that lay themselves out in two columns read top to bottom here, like the rest. */
.settings-plain
    :is(.settings-body, .settings-body > div, .settings-body > form)
    > section:not(.settings-section) {
    display: flex;
    border-top: 0;
    gap: 14px;
    padding-block: 20px;
}

.settings-plain section:not(.settings-section) .ds-tile {
    border-color: var(--dash-edge);
    background: var(--dash-bg-card);
    box-shadow: none;
}

:is(.settings-body, .settings-body > div, .settings-body > form)
    > section:not(.settings-section) {
    gap: 16px;
    padding-block: 28px;
    border-top: 0.5px solid var(--dash-edge-tabs);
    scroll-margin-top: 24px;
}

:is(.settings-body, .settings-body > div, .settings-body > form)
    > section:not(.settings-section)
    > :first-child
    h2 {
    color: var(--dash-fg-primary);
    font-size: 14px;
    font-weight: 500;
    line-height: 20px;
}

/* Like lg: in a template (page-widths.ts). */
@media (width >= 64rem) {
    :is(.settings-body, .settings-body > div, .settings-body > form):where(
            :not(.under-lg *)
        )
        > section:not(.settings-section, .settings-wide) {
        display: grid;
        grid-template-columns: 240px minmax(0, 1fr);
        align-items: start;
        column-gap: 48px;
        row-gap: 0;
    }

    :is(.settings-body, .settings-body > div, .settings-body > form):where(
            :not(.under-lg *)
        )
        > section:not(.settings-section, .settings-wide)
        > :first-child {
        grid-row: 1 / span 8;
        grid-column: 1;
    }

    :is(.settings-body, .settings-body > div, .settings-body > form):where(
            :not(.under-lg *)
        )
        > section:not(.settings-section, .settings-wide)
        > :not(:first-child) {
        grid-column: 2;
    }

    :is(.settings-body, .settings-body > div, .settings-body > form):where(
            :not(.under-lg *)
        )
        > section:not(.settings-section, .settings-wide)
        > :nth-child(n + 3) {
        margin-top: 12px;
    }
}

/* One secondary button in settings, whichever component drew it. */
.settings-plain .app-button-secondary {
    border-color: transparent;
    background: linear-gradient(
        180deg,
        var(--dash-button-from),
        var(--dash-button-to)
    );
    color: var(--dash-button-text);
    box-shadow: var(--dash-button-inset), var(--dash-button-shadow);
}

.settings-plain .app-button-secondary:hover {
    background: linear-gradient(
        180deg,
        var(--dash-button-hover-from),
        var(--dash-button-hover-to)
    );
}
</style>
