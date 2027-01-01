<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, onMounted, useTemplateRef, watch } from 'vue';
import SettingsNavIcon from '@/components/workspace/settings/SettingsNavIcon.vue';
import SettingsScope from '@/components/workspace/settings/SettingsScope.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { showChosen } from '@/lib/showChosen';
import type { Group } from '@/components/workspace/settingsNav';

const { groups } = defineProps<{ groups: Group[] }>();

const { isNew } = useDashboardDesign();

const onAccount = computed(() =>
    groups.some(
        (group) =>
            group.key === 'account' && group.items.some((item) => item.current),
    ),
);
const links = computed(() =>
    groups
        .filter(
            (group) =>
                group.inSidebar &&
                // The switch above picks between your own pages and the workspace's.
                (!isNew.value || (group.key === 'account') === onAccount.value),
        )
        .flatMap((group) => group.items),
);

const row = useTemplateRef('row');
onMounted(() => showChosen(row.value));
watch(links, () => showChosen(row.value), { flush: 'post' });

// Pages whose load changes something: GitHub App writes a one-time setup state into the session,
// so a prefetched copy could carry a state the session no longer holds.
const NO_PREFETCH = new Set([
    'workspace/settings/Domains',
    'workspace/settings/GitHubApp',
    'workspace/settings/Security',
]);
</script>

<template>
    <nav
        :aria-label="$t('Settings')"
        class="-mx-5 border-b-[0.5px] border-edge sm:-mx-10"
    >
        <SettingsScope
            v-if="isNew"
            :groups="groups"
            class="mx-5 mb-1.5 sm:mx-10"
        />
        <!-- Only the pages scroll sideways; the switch above them stays where it is. -->
        <div
            ref="row"
            class="flex h-11 [scrollbar-width:none] items-center gap-0.5 overflow-x-auto overscroll-x-contain px-5 sm:px-10 [&::-webkit-scrollbar]:hidden"
        >
            <Link
                v-for="link in links"
                :key="link.href"
                :href="link.href"
                :prefetch="!NO_PREFETCH.has(link.key) || undefined"
                :cache-for="
                    !NO_PREFETCH.has(link.key) ? ['15s', '60s'] : undefined
                "
                class="flex h-[30px] shrink-0 items-center gap-2 rounded-[8px] px-2.5 text-[13px]/5 tracking-[-0.01em] whitespace-nowrap focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                :class="
                    link.current
                        ? 'bg-surface-raised font-medium text-fg-primary'
                        : 'text-fg-tertiary hover:bg-surface-hover hover:text-fg-secondary'
                "
                :aria-current="link.current ? 'page' : undefined"
            >
                <SettingsNavIcon
                    v-if="!isNew"
                    :icon="link.icon"
                    :size="16"
                    class="text-fg-tertiary"
                />
                {{ link.label }}
            </Link>
        </div>
    </nav>
</template>
