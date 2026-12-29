<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronDown } from '@lucide/vue';
import {
    PopoverContent,
    PopoverPortal,
    PopoverRoot,
    PopoverTrigger,
} from 'reka-ui';
import { computed } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import LogoStack from '@/components/dash/LogoStack.vue';
import { nodeName, nodeLogo } from './format';
import type { NodeLink } from './types';

const { name, links } = defineProps<{ name: string; links: NodeLink[] }>();

const apps = computed(() => links.flatMap(({ other }) => other ?? []));
</script>

<template>
    <span v-if="!apps.length" class="text-[13px]/5 text-fg-faint">–</span>
    <span
        v-else-if="apps.length === 1"
        class="flex items-center gap-1.5 pr-3 text-[13px]/5"
    >
        <span class="shrink-0 whitespace-nowrap text-fg-tertiary">{{
            $t('Used by')
        }}</span>
        <BrandLogo :name="nodeLogo(apps[0])" :src="apps[0].icon" />
        <span
            class="truncate font-medium text-fg-secondary sm:w-0 sm:grow"
            :title="nodeName(apps[0])"
            >{{ nodeName(apps[0]) }}</span
        >
    </span>
    <PopoverRoot v-else>
        <PopoverTrigger
            class="group -ml-1.5 flex h-8 cursor-pointer items-center gap-1.5 rounded-[7px] px-1.5 text-[13px]/5 font-medium whitespace-nowrap text-fg-secondary hover:bg-surface-hover focus-visible:outline-2 focus-visible:outline-(--ds-ring) data-[state=open]:bg-surface-hover"
        >
            <span class="sr-only">{{ name }}</span>
            <LogoStack
                :names="apps.map(nodeLogo)"
                :icons="apps.map((app) => app.icon)"
                aria-hidden="true"
            />
            {{ $t('Used by :count apps', { count: String(apps.length) }) }}
            <ChevronDown
                class="size-3.5 shrink-0 text-fg-tertiary group-data-[state=open]:rotate-180"
                :stroke-width="1.75"
                aria-hidden="true"
            />
        </PopoverTrigger>
        <PopoverPortal>
            <PopoverContent
                align="start"
                :side-offset="4"
                :collision-padding="12"
                class="ds-modal z-50 max-h-[min(18rem,var(--reka-popover-content-available-height))] w-[min(17rem,calc(100vw-1.5rem))] overflow-y-auto p-1 font-ui text-[13px]/5 text-(--ds-text)"
            >
                <ul :tabindex="apps.some((app) => app.href) ? undefined : 0">
                    <li v-for="app in apps" :key="app.id">
                        <component
                            :is="app.href ? Link : 'span'"
                            :href="app.href ?? undefined"
                            class="flex items-center gap-2 rounded-[7px] px-2 py-1.5"
                            :class="
                                app.href &&
                                'hover:bg-(--ds-hover) focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)'
                            "
                        >
                            <BrandLogo
                                :name="nodeLogo(app)"
                                :src="app.icon"
                                :titled="false"
                            />
                            <span class="wrap-anywhere">{{
                                nodeName(app)
                            }}</span>
                        </component>
                    </li>
                </ul>
            </PopoverContent>
        </PopoverPortal>
    </PopoverRoot>
</template>
