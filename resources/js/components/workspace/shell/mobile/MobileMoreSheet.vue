<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { useGroupedNav } from '@/components/workspace/shell/groupedNav';
import type { NavLeaf } from '@/components/workspace/shell/groupedNav';
import { TAB_KEYS } from '@/components/workspace/shell/mobile/mobileTabs';
import { haptic } from '@/native/bridge';

// More, in the phone layout: the rest of the new sidebar, grouped the way the sidebar groups it,
// leaving out the pages that already have a tab.

const open = defineModel<boolean>('open', { required: true });

const nav = useGroupedNav();

type Section = { key: string; label: string | null; items: NavLeaf[] };

const sections = computed<Section[]>(() => {
    const keep = (items: NavLeaf[]): NavLeaf[] =>
        items.filter((leaf) => !TAB_KEYS.includes(leaf.key));

    return [
        { key: 'top', label: null, items: keep(nav.value.top) },
        ...nav.value.groups.map((group) => ({
            key: group.key,
            label: group.label,
            items: keep(group.items),
        })),
        {
            key: 'more',
            label: null,
            items: keep(
                [
                    ...nav.value.more,
                    nav.value.setup,
                    nav.value.ai,
                    nav.value.help,
                ].filter((leaf): leaf is NavLeaf => !!leaf),
            ),
        },
    ].filter((section) => section.items.length > 0);
});

function chose(): void {
    haptic('selection');
    open.value = false;
}

const rowClass =
    'flex min-h-12 w-full items-center gap-3 px-4 text-left transition-colors focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) active:bg-surface-hover [-webkit-tap-highlight-color:transparent]';
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent
            side="bottom"
            class="max-h-[88dvh] gap-0 overflow-y-auto overscroll-contain rounded-t-[16px] border-edge bg-surface-ground p-0 pb-[calc(env(safe-area-inset-bottom)+16px)] font-ui text-fg-primary data-[state=open]:duration-300 md:hidden [&>button]:hidden"
            data-test="mobile-more"
        >
            <div
                class="sticky top-0 z-10 flex justify-center bg-surface-ground pt-2.5 pb-1"
                aria-hidden="true"
            >
                <span class="h-[5px] w-9 rounded-full bg-edge-strong" />
            </div>
            <SheetTitle
                class="px-5 pt-2 pb-1 text-[20px]/7 font-semibold tracking-[-0.02em]"
                >{{ $t('More') }}</SheetTitle
            >
            <SheetDescription class="sr-only">{{
                $t('Every page in this workspace')
            }}</SheetDescription>

            <section
                v-for="section in sections"
                :key="section.key"
                class="px-3 pt-4"
                :aria-label="section.label ?? undefined"
            >
                <h3
                    v-if="section.label"
                    class="px-2 pb-2 text-[13px]/4 font-medium text-fg-muted"
                >
                    {{ section.label }}
                </h3>
                <ul
                    class="divide-y-[0.5px] divide-edge-row overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                >
                    <li v-for="leaf in section.items" :key="leaf.key">
                        <component
                            :is="leaf.external ? 'a' : Link"
                            :href="leaf.href"
                            :target="leaf.external ? '_blank' : undefined"
                            :rel="leaf.external ? 'noopener' : undefined"
                            :class="rowClass"
                            :aria-current="leaf.current ? 'page' : undefined"
                            @click="chose"
                        >
                            <span
                                class="flex size-[18px] shrink-0 items-center justify-center"
                                :class="
                                    leaf.current
                                        ? 'text-fg-primary'
                                        : 'text-fg-muted'
                                "
                            >
                                <ReIcon
                                    v-if="leaf.reicon"
                                    :name="leaf.reicon"
                                    :size="18"
                                />
                                <FilledIcon
                                    v-else-if="typeof leaf.icon === 'string'"
                                    :name="leaf.icon"
                                    :size="18"
                                />
                                <component
                                    :is="leaf.icon"
                                    v-else
                                    class="size-[18px]"
                                    :stroke-width="1.7"
                                />
                            </span>
                            <span
                                class="min-w-0 flex-1 truncate text-[15px]/5 tracking-[-0.01em]"
                                :class="{ 'font-medium': leaf.current }"
                                >{{ leaf.label }}</span
                            >
                            <span
                                v-if="leaf.badge"
                                class="rounded-full bg-surface-badge px-2 font-ui-mono text-[12px]/5 text-fg-secondary"
                                >{{ leaf.badge }}</span
                            >
                            <ChevronRight
                                class="size-4 shrink-0 text-fg-faint"
                                :stroke-width="1.8"
                                aria-hidden="true"
                            />
                        </component>
                    </li>
                </ul>
            </section>
        </SheetContent>
    </Sheet>
</template>
