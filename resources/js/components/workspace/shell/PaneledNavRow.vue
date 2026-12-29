<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronRight } from '@lucide/vue';
import { computed, watchEffect } from 'vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import type { NavLeaf } from '@/components/workspace/shell/groupedNav';
import { useFreshNav } from '@/composables/useFreshNav';

defineOptions({ inheritAttrs: false });

const {
    leaf,
    collapsed = false,
    open = undefined,
    inside = false,
    folder = false,
    nested = false,
} = defineProps<{
    leaf: NavLeaf;
    collapsed?: boolean;
    /** Whether the pages under it show; undefined when it has none. */
    open?: boolean | undefined;
    /** You're on one of the pages under it. */
    inside?: boolean;
    /** Only holds other pages, so pressing it opens and closes it. */
    folder?: boolean;
    /** One of the pages under another row. */
    nested?: boolean;
}>();

const emit = defineEmits<{ toggle: [] }>();

const fresh = useFreshNav();

// Closed, a row stands for the page inside it that you're on.
const lit = computed(() => leaf.current || (inside && open === false));
const button = computed(() => folder && !collapsed);

// Opening it is what makes it not new any more.
watchEffect(() => {
    if (leaf.fresh && leaf.current) fresh.markSeen(leaf.key);
});
</script>

<template>
    <!-- Collapsed, the row is only an icon and its name shows beside it on hover and focus. The rest
         fades where it is, so the icon never moves while the sidebar opens or closes. -->
    <div class="group/row relative h-8 w-full shrink-0">
        <IconTip
            :label="leaf.alert ? `${leaf.label}, ${leaf.alert}` : leaf.label"
            side="right"
            :disabled="!collapsed"
        >
            <component
                :is="button ? 'button' : leaf.external ? 'a' : Link"
                v-bind="$attrs"
                :type="button ? 'button' : undefined"
                :href="button ? undefined : leaf.href"
                :prefetch="
                    button || leaf.external || leaf.prefetch === false
                        ? undefined
                        : true
                "
                :target="leaf.external ? '_blank' : undefined"
                :rel="leaf.external ? 'noopener' : undefined"
                class="absolute inset-y-0 right-0 flex cursor-pointer items-center overflow-hidden rounded-[8px] text-left transition-[background-color,left] duration-150 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) motion-reduce:transition-none"
                :class="[
                    nested && !collapsed ? 'left-[27px]' : 'left-0',
                    lit
                        ? 'bg-black/[0.055] dark:bg-white/[0.08]'
                        : 'hover:bg-black/[0.03] dark:hover:bg-white/[0.04]',
                    open !== undefined && !collapsed ? 'pr-8' : 'pr-2.5',
                ]"
                :aria-current="leaf.current ? 'page' : undefined"
                :aria-expanded="button ? open : undefined"
                :aria-label="collapsed ? leaf.label : undefined"
                @click="button && emit('toggle')"
            >
                <span
                    class="flex h-4 shrink-0 items-center justify-center transition-[color,opacity,width,margin] duration-150 motion-reduce:transition-none"
                    :class="[
                        nested && !collapsed
                            ? 'mr-0 ml-0 w-2.5 opacity-0'
                            : 'mr-2.5 ml-2.5 w-4',
                        lit
                            ? 'text-fg-primary'
                            : 'text-fg-tertiary group-hover/row:text-fg-secondary',
                    ]"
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
                        class="size-[17px] shrink-0"
                        :stroke-width="1.6"
                    />
                </span>
                <span
                    class="min-w-0 flex-1 truncate text-[13.5px]/5 tracking-[-0.01em] transition-[color,opacity] duration-150 motion-reduce:transition-none"
                    :class="[
                        lit
                            ? 'text-fg-primary'
                            : 'text-fg-secondary group-hover/row:text-fg-primary',
                        { 'opacity-0': collapsed },
                    ]"
                    >{{ leaf.label }}</span
                >
                <span
                    v-if="leaf.alert || leaf.badge"
                    class="shrink-0 text-[12px]/4 tabular-nums transition-opacity duration-150 motion-reduce:transition-none"
                    :class="[
                        leaf.alert ? 'text-status-down' : 'text-fg-muted',
                        { 'opacity-0': collapsed },
                    ]"
                    :aria-label="
                        leaf.alert
                            ? undefined
                            : $t(':count left', { count: String(leaf.badge) })
                    "
                    >{{ leaf.alert ?? leaf.badge }}</span
                >
            </component>
        </IconTip>
        <!-- Beside the link, not in it: a page that has others under it opens on its name. -->
        <button
            v-if="open !== undefined"
            type="button"
            class="absolute inset-y-0 right-0 flex w-8 cursor-pointer items-center justify-center rounded-[8px] text-fg-muted transition-[color,opacity] duration-150 hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) motion-reduce:transition-none"
            :class="{ 'opacity-0': collapsed }"
            :inert="collapsed"
            :tabindex="folder ? -1 : undefined"
            :aria-hidden="folder ? true : undefined"
            :aria-label="leaf.label"
            :aria-expanded="open"
            @click="emit('toggle')"
        >
            <ChevronRight
                class="size-3.5 transition-transform duration-200 ease-out motion-reduce:transition-none"
                :class="{ 'rotate-90': open }"
                :stroke-width="1.7"
                aria-hidden="true"
            />
        </button>
    </div>
</template>
