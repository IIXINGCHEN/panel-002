<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { nextTick, onMounted, ref, useTemplateRef, watch } from 'vue';
import { useAdminNav } from '@/components/admin/adminNav';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import PaneledNavRow from '@/components/workspace/shell/PaneledNavRow.vue';

// The admin's sidebar, drawn like the new dashboard's: every page in sight, grouped under quiet
// headings you can fold away. Folded groups are remembered on this device.

const page = usePage<{ auth: { user: { email: string } | null } }>();
const nav = useAdminNav();
const list = useTemplateRef<HTMLElement>('list');

const FOLDED_KEY = 'admin-sidebar-folded';
const folded = ref<string[]>([]);

onMounted(() => {
    try {
        folded.value = JSON.parse(
            window.localStorage.getItem(FOLDED_KEY) ?? '[]',
        ) as string[];
    } catch {}
    showCurrent();
});

function isOpen(key: string): boolean {
    // The group you're in stays open, so the page you're on is always in the list.
    const current = nav.value.groups
        .find((group) => group.key === key)
        ?.items.some((leaf) => leaf.current);

    return current || !folded.value.includes(key);
}

function toggle(key: string): void {
    folded.value = isOpen(key)
        ? [...folded.value, key]
        : folded.value.filter((k) => k !== key);
    try {
        window.localStorage.setItem(FOLDED_KEY, JSON.stringify(folded.value));
    } catch {}
}

// Keep the page you're on in view when the list is longer than the window.
function showCurrent(): void {
    void nextTick(() =>
        list.value
            ?.querySelector('[aria-current="page"]')
            ?.scrollIntoView({ block: 'nearest' }),
    );
}
watch(() => page.component, showCurrent);
</script>

<template>
    <nav
        class="flex h-full flex-col font-ui text-fg-primary"
        aria-label="Admin"
    >
        <div
            ref="list"
            class="flex min-h-0 grow [scrollbar-width:none] flex-col overflow-x-hidden overflow-y-auto px-3 pt-1 pb-4"
        >
            <div class="flex w-full flex-col gap-px">
                <PaneledNavRow
                    v-for="leaf in nav.top"
                    :key="leaf.key"
                    :leaf="leaf"
                />
            </div>

            <section
                v-for="group in nav.groups"
                :key="group.key"
                class="flex w-full flex-col"
                :aria-label="group.label"
            >
                <button
                    type="button"
                    class="group/head mt-4 mb-0.5 flex h-7 w-full shrink-0 cursor-pointer items-center gap-1.5 rounded-[7px] px-2.5 text-left transition-colors hover:bg-surface-ground-hover focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                    :aria-expanded="isOpen(group.key)"
                    @click="toggle(group.key)"
                >
                    <span
                        class="min-w-0 flex-1 truncate text-[12px]/4 font-medium text-fg-muted transition-colors group-hover/head:text-fg-secondary"
                        >{{ group.label }}</span
                    >
                    <span
                        v-if="
                            !isOpen(group.key) &&
                            group.items.some((leaf) => leaf.badge)
                        "
                        class="size-1.5 rounded-full bg-dash-blue"
                        aria-label="Something new inside"
                    />
                    <ChevronRight
                        class="size-3.5 shrink-0 text-fg-muted transition-transform duration-200 ease-out motion-reduce:transition-none"
                        :class="{ 'rotate-90': isOpen(group.key) }"
                        :stroke-width="1.8"
                        aria-hidden="true"
                    />
                </button>
                <div
                    class="grid transition-[grid-template-rows] duration-200 ease-[cubic-bezier(0.32,0.72,0,1)] motion-reduce:transition-none"
                    :class="
                        isOpen(group.key)
                            ? 'grid-rows-[1fr]'
                            : 'grid-rows-[0fr]'
                    "
                    :inert="!isOpen(group.key)"
                >
                    <div class="flex min-h-0 flex-col gap-px overflow-hidden">
                        <PaneledNavRow
                            v-for="leaf in group.items"
                            :key="leaf.key"
                            :leaf="leaf"
                        />
                    </div>
                </div>
            </section>
        </div>

        <div
            class="flex shrink-0 flex-col gap-2 border-t-[0.5px] border-edge-strong/70 px-3 pt-2 pb-2"
        >
            <div v-if="nav.tools.length" class="flex items-center gap-0.5 px-1">
                <IconTip
                    v-for="tool in nav.tools"
                    :key="tool.key"
                    :label="tool.label"
                    side="top"
                >
                    <a
                        :href="tool.href"
                        target="_blank"
                        rel="noopener"
                        :aria-label="`${tool.label}, opens in a new tab`"
                        class="flex size-8 items-center justify-center rounded-[8px] text-fg-muted transition-colors hover:bg-black/[0.035] hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) dark:hover:bg-white/[0.045]"
                    >
                        <component
                            :is="tool.icon"
                            class="size-4"
                            :stroke-width="1.7"
                        />
                    </a>
                </IconTip>
            </div>
            <a
                href="/dashboard"
                class="group/row flex h-8 items-center gap-2.5 rounded-[8px] px-2.5 text-fg-secondary transition-colors hover:bg-black/[0.035] hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring) dark:hover:bg-white/[0.045]"
            >
                <ReIcon
                    name="sidebar-left"
                    :size="16"
                    class="shrink-0 text-fg-muted group-hover/row:text-fg-secondary"
                />
                <span
                    class="min-w-0 flex-1 truncate text-[13.5px]/5 tracking-[-0.01em]"
                    >Back to your workspace</span
                >
            </a>
        </div>
    </nav>
</template>
