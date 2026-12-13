<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { nextTick, onMounted, useTemplateRef, watch } from 'vue';
import PaneledNavRow from '@/components/workspace/shell/PaneledNavRow.vue';
import { warmPages } from '@/lib/warmPages';
import {
    useGroupedNav,
    useOpenGroups,
} from '@/components/workspace/shell/groupedNav';

const { collapsed = false } = defineProps<{ collapsed?: boolean }>();

const page = usePage();
const nav = useGroupedNav();
const groups = useOpenGroups(nav);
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
        [
            ...nav.value.top,
            ...nav.value.groups
                .filter((group) => !group.collapsible)
                .flatMap((group) => group.items),
        ]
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
            class="flex min-h-0 grow [scrollbar-width:none] flex-col overflow-x-hidden overflow-y-auto pt-1 pb-4"
            :class="collapsed ? 'items-center px-3' : 'px-3'"
        >
            <div class="flex w-full flex-col gap-px">
                <PaneledNavRow
                    v-for="leaf in nav.top"
                    :key="leaf.key"
                    :leaf="leaf"
                    :collapsed="collapsed"
                    :class="{ 'mx-auto w-8!': collapsed }"
                />
            </div>

            <section
                v-for="group in nav.groups"
                :key="group.key"
                class="flex w-full flex-col"
                :aria-label="group.label"
            >
                <div
                    v-if="collapsed"
                    class="mx-auto my-2.5 h-[0.5px] w-5 shrink-0 bg-edge-strong"
                    aria-hidden="true"
                />
                <button
                    v-else-if="group.collapsible"
                    type="button"
                    class="group/head mt-4 mb-0.5 flex h-7 w-full shrink-0 cursor-pointer items-center gap-1.5 rounded-[7px] px-2.5 text-left transition-colors hover:bg-surface-ground-hover focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                    :aria-expanded="groups.isOpen(group)"
                    @click="groups.toggle(group.key)"
                >
                    <span
                        class="min-w-0 flex-1 truncate text-[12px]/4 font-medium text-fg-muted transition-colors group-hover/head:text-fg-secondary"
                        >{{ group.label }}</span
                    >
                    <ChevronRight
                        class="size-3.5 shrink-0 text-fg-muted transition-transform duration-200 ease-out motion-reduce:transition-none"
                        :class="{ 'rotate-90': groups.isOpen(group) }"
                        :stroke-width="1.8"
                        aria-hidden="true"
                    />
                </button>
                <h3
                    v-else
                    class="mt-4 mb-0.5 flex h-7 items-center px-2.5 text-[12px]/4 font-medium text-fg-muted"
                >
                    {{ group.label }}
                </h3>
                <div
                    class="grid transition-[grid-template-rows] duration-200 ease-[cubic-bezier(0.32,0.72,0,1)] motion-reduce:transition-none"
                    :class="
                        collapsed || groups.isOpen(group)
                            ? 'grid-rows-[1fr]'
                            : 'grid-rows-[0fr]'
                    "
                    :inert="!collapsed && !groups.isOpen(group)"
                >
                    <div class="flex min-h-0 flex-col gap-px overflow-hidden">
                        <PaneledNavRow
                            v-for="leaf in group.items"
                            :key="leaf.key"
                            :leaf="leaf"
                            :collapsed="collapsed"
                            :class="{ 'mx-auto w-8!': collapsed }"
                        />
                    </div>
                </div>
            </section>

            <div
                class="mt-5 flex w-full flex-col gap-0.5"
                :class="{ 'items-center': collapsed }"
            >
                <div
                    v-if="collapsed"
                    class="mx-auto mb-2.5 h-[0.5px] w-6 shrink-0 bg-edge-strong"
                    aria-hidden="true"
                />
                <PaneledNavRow
                    v-for="leaf in nav.more"
                    :key="leaf.key"
                    :leaf="leaf"
                    :collapsed="collapsed"
                    :class="{ 'mx-auto w-9!': collapsed }"
                />
            </div>
        </div>

        <div
            class="flex shrink-0 flex-col border-t-[0.5px] border-edge-strong/70 pt-2 pb-2"
            :class="collapsed ? 'items-center px-3' : ''"
        >
            <div
                class="flex w-full flex-col gap-px"
                :class="collapsed ? 'items-center' : 'px-3'"
            >
                <PaneledNavRow
                    v-if="nav.setup"
                    :leaf="nav.setup"
                    :collapsed="collapsed"
                    :class="{ 'w-8!': collapsed }"
                />
                <PaneledNavRow
                    v-if="nav.help"
                    :leaf="nav.help"
                    :collapsed="collapsed"
                    :class="{ 'w-8!': collapsed }"
                />
            </div>
        </div>
    </nav>
</template>
