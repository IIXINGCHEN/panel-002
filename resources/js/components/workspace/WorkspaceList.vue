<script setup lang="ts">
import { ChevronRight, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import WorkspaceIcon from '@/components/workspace/WorkspaceIcon.vue';
import { workspaceAddress } from '@/lib/workspaceRoute';
import type { Workspace } from '@/types';

// Pick a workspace, in the new dashboard: its icon, its name and what's in it. A row only says more
// when something is out of the ordinary (it needs billing, you're not the owner).

type WorkspaceRow = Workspace & {
    switchUrl: string;
    role: string | null;
    machineCount: number;
    memberCount: number;
};

const { workspaces } = defineProps<{ workspaces: WorkspaceRow[] }>();
const emit = defineEmits<{ create: [] }>();

/** From here on, finding one by eye gets slow. */
const SEARCH_FROM = 8;
const search = ref('');

const shown = computed(() => {
    const term = search.value.trim().toLowerCase();

    return term
        ? workspaces.filter((workspace) =>
              [workspace.name, workspaceAddress(workspace.url)].some((text) =>
                  text.toLowerCase().includes(term),
              ),
          )
        : workspaces;
});

const repeated = computed(() => {
    const names = workspaces.map(({ name }) => name.toLowerCase());

    return new Set(names.filter((name, i) => names.indexOf(name) !== i));
});

function facts(workspace: WorkspaceRow): string {
    const { machineCount, memberCount, role } = workspace;

    return [
        // Two with the same name are told apart by their address.
        repeated.value.has(workspace.name.toLowerCase())
            ? workspaceAddress(workspace.url)
            : null,
        machineCount === 0
            ? trans('No machines yet')
            : trans(machineCount === 1 ? ':count machine' : ':count machines', {
                  count: String(machineCount),
              }),
        memberCount > 1
            ? trans(':count people', { count: String(memberCount) })
            : null,
        role && role !== 'Owner' ? trans(role) : null,
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>

<template>
    <div class="mx-auto w-full max-w-[640px] px-5 pt-20 pb-16 max-sm:pt-8">
        <div class="flex items-center justify-between gap-4">
            <h1
                class="text-[24px]/8 font-medium tracking-[-0.03em] text-fg-primary"
            >
                {{ $t('Your workspaces') }}
            </h1>
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('New workspace')"
                @click="emit('create')"
            />
        </div>

        <SearchWell
            v-if="workspaces.length >= SEARCH_FROM"
            v-model="search"
            :placeholder="$t('Search workspaces')"
            class="mt-6 w-full!"
        />

        <ul
            v-if="shown.length"
            class="overflow-hidden rounded-[14px] border border-edge bg-surface-card"
            :class="workspaces.length >= SEARCH_FROM ? 'mt-3' : 'mt-6'"
        >
            <li
                v-for="workspace in shown"
                :key="workspace.id"
                class="border-t border-edge first:border-t-0"
            >
                <a
                    :href="workspace.switchUrl"
                    class="group flex items-center gap-3.5 px-4 py-3.5 transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                >
                    <span
                        class="flex size-10 shrink-0 overflow-hidden rounded-[10px]"
                        aria-hidden="true"
                    >
                        <WorkspaceIcon :workspace="workspace" />
                    </span>
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span
                            class="truncate text-[15px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ workspace.name }}</span
                        >
                        <span
                            class="mt-0.5 truncate text-[13px]/5 text-fg-tertiary"
                            >{{ facts(workspace) }}</span
                        >
                    </span>
                    <span
                        v-if="!workspace.billing.active"
                        class="shrink-0 text-[13px]/5 text-(--ds-amber)"
                        >{{ $t('Needs billing') }}</span
                    >
                    <span
                        v-else-if="workspace.billing.onTrial"
                        class="shrink-0 text-[13px]/5 text-fg-tertiary"
                        >{{ $t('Trial') }}</span
                    >
                    <ChevronRight
                        class="size-4 shrink-0 text-fg-muted transition-colors group-hover:text-fg-primary"
                        :stroke-width="1.75"
                        aria-hidden="true"
                    />
                </a>
            </li>
        </ul>
        <p v-else class="py-14 text-center text-[13.5px]/5 text-fg-tertiary">
            {{ $t('No workspaces match that.') }}
        </p>
    </div>
</template>
