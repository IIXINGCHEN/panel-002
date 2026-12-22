<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, watchEffect } from 'vue';
import type { FunctionalComponent } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import type { NavLeaf } from '@/components/workspace/shell/groupedNav';
import { useFreshNav } from '@/composables/useFreshNav';

defineOptions({ inheritAttrs: false });

const { leaf, collapsed = false } = defineProps<{
    leaf: NavLeaf;
    collapsed?: boolean;
}>();

const fresh = useFreshNav();
const showNew = computed(() => !!leaf.fresh && fresh.isFresh(leaf.key));

// Opening it is what makes it not new any more.
watchEffect(() => {
    if (leaf.fresh && leaf.current) fresh.markSeen(leaf.key);
});

// Collapsed, the row is only an icon: its name shows beside it on hover and focus.
const Plain: FunctionalComponent = (_, { slots }) => slots.default?.();
</script>

<template>
    <component
        :is="collapsed ? IconTip : Plain"
        v-bind="
            collapsed
                ? { label: leaf.label, side: 'right', align: 'center' }
                : {}
        "
    >
        <component
            :is="leaf.external ? 'a' : Link"
            v-bind="$attrs"
            :href="leaf.href"
            :prefetch="leaf.external ? undefined : true"
            :target="leaf.external ? '_blank' : undefined"
            :rel="leaf.external ? 'noopener' : undefined"
            class="group/row relative flex h-8 w-full shrink-0 items-center gap-2.5 rounded-[8px] transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
            :class="[
                collapsed ? 'justify-center px-0' : 'px-2.5',
                leaf.current
                    ? 'bg-black/[0.055] dark:bg-white/[0.075]'
                    : 'hover:bg-black/[0.035] dark:hover:bg-white/[0.045]',
            ]"
            :aria-current="leaf.current ? 'page' : undefined"
            :aria-label="collapsed ? leaf.label : undefined"
        >
            <span
                class="flex size-4 shrink-0 items-center justify-center transition-colors"
                :class="
                    leaf.current
                        ? 'text-fg-primary'
                        : 'text-fg-muted group-hover/row:text-fg-secondary'
                "
            >
                <ReIcon v-if="leaf.reicon" :name="leaf.reicon" :size="16" />
                <FilledIcon
                    v-else-if="typeof leaf.icon === 'string'"
                    :name="leaf.icon"
                    :size="16"
                />
                <component
                    :is="leaf.icon"
                    v-else
                    class="size-4"
                    :stroke-width="1.7"
                />
            </span>
            <span
                v-if="!collapsed"
                class="min-w-0 flex-1 truncate text-[13.5px]/5 tracking-[-0.01em] transition-colors"
                :class="
                    leaf.current
                        ? 'font-medium text-fg-primary'
                        : 'text-fg-secondary group-hover/row:text-fg-primary'
                "
                >{{ leaf.label }}</span
            >
            <span v-if="showNew && !collapsed" class="nav-new-badge">{{
                $t('New')
            }}</span>
            <span
                v-if="showNew && collapsed"
                class="absolute top-1 right-1 size-1.5 rounded-full bg-dash-blue"
                aria-hidden="true"
            />
            <span
                v-if="leaf.badge && !collapsed"
                class="flex h-[18px] min-w-[18px] shrink-0 items-center justify-center rounded-full bg-(--dash-blue-to) px-1.5 text-[10.5px]/3 font-semibold text-(--dash-blue-text) tabular-nums"
                :aria-label="$t(':count left', { count: String(leaf.badge) })"
                >{{ leaf.badge }}</span
            >
        </component>
    </component>
</template>
