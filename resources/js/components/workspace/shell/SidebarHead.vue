<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import ServerosLogo from '@/components/dash/ServerosLogo.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import ReIcon from '@/components/icons/ReIcon.vue';
import IconTip from '@/components/workspace/IconTip.vue';
import WorkspaceMenu from '@/components/workspace/WorkspaceMenu.vue';
import { useCommandPalette } from '@/composables/useCommandPalette';

// The top of the new dashboard's sidebar: the logo, the workspace you're in and search. Closed, each
// keeps its place and only its icon shows, so nothing moves while the sidebar opens or closes.
const { collapsed = false } = defineProps<{ collapsed?: boolean }>();

const emit = defineEmits<{ toggle: [] }>();

const page = usePage<{ appUrl: string; name: string }>();
const palette = useCommandPalette();
</script>

<template>
    <div class="flex shrink-0 flex-col px-3 pb-0.5 font-ui">
        <div class="flex h-12 items-center justify-between overflow-hidden">
            <a
                :href="page.props.appUrl"
                class="flex h-8 items-center rounded-[8px] px-2.5 text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                :aria-label="page.props.name"
            >
                <!-- Closed, only the symbol, which is the start of the same drawing. -->
                <span
                    class="flex overflow-hidden transition-[width] duration-200 ease-out motion-reduce:transition-none"
                    :class="collapsed ? 'w-[17px]' : 'w-[125px]'"
                >
                    <ServerosLogo class="shrink-0" />
                </span>
            </a>
            <button
                v-if="!collapsed"
                type="button"
                class="flex size-8 shrink-0 cursor-pointer items-center justify-center rounded-[8px] text-fg-muted transition-colors hover:bg-black/[0.03] hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) dark:hover:bg-white/[0.04]"
                :aria-label="$t('Collapse sidebar')"
                aria-expanded="true"
                @click="emit('toggle')"
            >
                <ReIcon name="sidebar-close" :size="17" />
            </button>
        </div>
        <WorkspaceMenu variant="row" :collapsed="collapsed" />
        <IconTip :label="$t('Search')" side="right" :disabled="!collapsed">
            <button
                type="button"
                class="group mt-0.5 flex h-8 w-full cursor-pointer items-center gap-2.5 overflow-hidden rounded-[8px] px-2.5 text-left transition-colors hover:bg-black/[0.035] focus-visible:outline-2 focus-visible:outline-(--ds-ring) dark:hover:bg-white/[0.045]"
                :aria-label="$t('Search')"
                aria-haspopup="dialog"
                data-test="sidebar-search"
                @click="palette.show()"
            >
                <span class="flex size-4 shrink-0 items-center justify-center">
                    <FilledIcon
                        name="search-fill"
                        class="text-fg-tertiary transition-colors group-hover:text-fg-secondary"
                    />
                </span>
                <span
                    class="min-w-0 flex-1 truncate text-[13.5px]/5 tracking-[-0.01em] text-fg-secondary transition-[color,opacity] duration-150 group-hover:text-fg-primary motion-reduce:transition-none"
                    :class="{ 'opacity-0': collapsed }"
                    >{{ $t('Search') }}</span
                >
                <kbd
                    class="shrink-0 font-ui text-[12px]/4 text-fg-muted opacity-0 transition-opacity duration-150 motion-reduce:transition-none pointer-coarse:hidden"
                    :class="{
                        'group-hover:opacity-100 group-focus-visible:opacity-100':
                            !collapsed,
                    }"
                    aria-hidden="true"
                    >⌘K</kbd
                >
            </button>
        </IconTip>
    </div>
</template>
