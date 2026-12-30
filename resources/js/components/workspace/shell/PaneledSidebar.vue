<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { nextTick, onMounted, useTemplateRef, watch } from 'vue';
import {
    useGroupedNav,
    useOpenRows,
} from '@/components/workspace/shell/groupedNav';
import PaneledNavRow from '@/components/workspace/shell/PaneledNavRow.vue';
import SidebarNewDashboard from '@/components/workspace/shell/SidebarNewDashboard.vue';
import { warmPages } from '@/lib/warmPages';

const { collapsed = false } = defineProps<{ collapsed?: boolean }>();

const page = usePage();
const nav = useGroupedNav();
const rows = useOpenRows(nav);
const list = useTemplateRef<HTMLElement>('list');

// Keep the page you're on in view when the list is longer than the window.
function showCurrent(): void {
    void nextTick(() =>
        list.value
            ?.querySelector('[aria-current="page"]')
            ?.scrollIntoView({ block: 'nearest' }),
    );
}

onMounted(() => {
    showCurrent();
    // Open the pages people go to most, quietly, so the first click on each is instant.
    warmPages(
        [...nav.value.top, ...nav.value.groups.flatMap((group) => group.items)]
            .filter((leaf) => !leaf.external)
            .map((leaf) => leaf.href),
    );
});
watch(() => page.component, showCurrent);
</script>

<template>
    <nav
        class="flex h-full flex-col font-ui text-fg-primary"
        :aria-label="$t('Workspace')"
    >
        <div
            ref="list"
            class="flex min-h-0 grow [scrollbar-width:none] flex-col gap-4 overflow-x-hidden overflow-y-auto px-3 pb-3"
        >
            <div
                v-for="group in nav.rows"
                :key="group[0].key"
                class="flex shrink-0 flex-col gap-0.5"
            >
                <template v-for="row in group" :key="row.key">
                    <PaneledNavRow
                        :leaf="row"
                        :collapsed="collapsed"
                        :open="
                            row.children.length ? rows.isOpen(row) : undefined
                        "
                        :inside="row.children.some((leaf) => leaf.current)"
                        :folder="row.key === 'monitoring'"
                        @toggle="rows.toggle(row)"
                    />
                    <div
                        v-if="row.children.length"
                        class="-mt-0.5 grid shrink-0 transition-[grid-template-rows] duration-200 ease-[cubic-bezier(0.32,0.72,0,1)] motion-reduce:transition-none"
                        :class="
                            rows.isOpen(row)
                                ? 'grid-rows-[1fr]'
                                : 'grid-rows-[0fr]'
                        "
                        :inert="!rows.isOpen(row)"
                    >
                        <div class="relative min-h-0 overflow-hidden">
                            <span
                                class="absolute top-1.5 bottom-1.5 left-[18px] w-px bg-edge-strong transition-opacity duration-150 motion-reduce:transition-none"
                                :class="{ 'opacity-0': collapsed }"
                                aria-hidden="true"
                            />
                            <div class="flex flex-col gap-0.5 pt-0.5">
                                <PaneledNavRow
                                    v-for="leaf in row.children"
                                    :key="leaf.key"
                                    :leaf="leaf"
                                    :collapsed="collapsed"
                                    nested
                                />
                            </div>
                        </div>
                    </div>
                </template>
            </div>
        </div>

        <SidebarNewDashboard v-if="!collapsed" />

        <div class="flex shrink-0 flex-col gap-0.5 px-3 pt-2 pb-1">
            <PaneledNavRow
                v-if="nav.setup"
                :leaf="nav.setup"
                :collapsed="collapsed"
            />
            <PaneledNavRow
                v-if="nav.ai"
                :leaf="nav.ai"
                :collapsed="collapsed"
            />
            <PaneledNavRow
                v-if="nav.settings"
                :leaf="nav.settings"
                :collapsed="collapsed"
            />
            <PaneledNavRow
                v-if="nav.help"
                :leaf="nav.help"
                :collapsed="collapsed"
            />
        </div>
    </nav>
</template>
