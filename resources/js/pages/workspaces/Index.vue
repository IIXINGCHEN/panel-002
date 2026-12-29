<script setup lang="ts">
import { Head, usePage } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import CreateWorkspaceDialog from '@/components/workspace/CreateWorkspaceDialog.vue';
import WorkspaceList from '@/components/workspace/WorkspaceList.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { workspaceAddress } from '@/lib/workspaceRoute';
import { workspaceInitial, workspaceTileColor } from '@/lib/workspaceTile';
import type { Workspace } from '@/types';

// Every workspace the person is in, as a table like the dashboard's other lists: open one, or make
// another. It's the account's page, not a workspace's, so it brings its own header row.

type WorkspaceRow = Workspace & {
    switchUrl: string;
    role: string | null;
    machineCount: number;
    memberCount: number;
};

const props = defineProps<{
    workspaces: WorkspaceRow[];
}>();

const page = usePage();
const { isNew } = useDashboardDesign();
const domain = computed(() => new URL(page.props.dashboardUrl).host);
const creating = ref(false);
const search = ref('');

const shown = computed(() => {
    const term = search.value.trim().toLowerCase();
    if (!term) return props.workspaces;

    return props.workspaces.filter((workspace) =>
        [workspace.name, workspace.slug, workspaceAddress(workspace.url)].some(
            (text) => text.toLowerCase().includes(term),
        ),
    );
});

const summary = computed(() =>
    props.workspaces.length === 1
        ? trans('1 workspace')
        : trans(':count workspaces', {
              count: String(props.workspaces.length),
          }),
);

/** Whether it's open for work: a workspace that needs billing sorted is locked until it is. */
function status(workspace: WorkspaceRow): {
    status: DashStatus;
    label: string;
} {
    if (!workspace.billing.active) {
        return { status: 'pending', label: trans('Needs billing') };
    }
    if (workspace.billing.onTrial) {
        return { status: 'deploying', label: trans('Trial') };
    }

    return { status: 'live', label: trans('Active') };
}

function open(workspace: WorkspaceRow): void {
    window.location.href = workspace.switchUrl;
}
</script>

<template>
    <Head :title="$t('Workspaces')" />

    <div class="flex min-h-full flex-col font-ui">
        <header
            v-if="!isNew || workspaces.length === 0"
            class="flex h-12 shrink-0 items-center gap-2.5 border-b-[0.5px] border-edge bg-surface-main pr-4 pl-5 max-lg:pl-4"
        >
            <h1
                class="text-[13px]/5 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{ $t('Your workspaces') }}
            </h1>
            <span class="min-w-0 flex-1" />
            <DashButton
                v-if="workspaces.length"
                variant="primary"
                :icon="Plus"
                :label="$t('New workspace')"
                @click="creating = true"
            />
        </header>

        <div
            v-if="workspaces.length === 0"
            class="flex flex-1 flex-col items-center justify-center px-6 py-20 text-center"
        >
            <span
                class="flex size-10 items-center justify-center rounded-[10px] border-[0.5px] border-edge-control bg-surface-raised text-fg-tertiary shadow-tile"
                aria-hidden="true"
            >
                <FilledIcon name="layers-fill" :size="20" />
            </span>
            <h2
                class="mt-4 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
            >
                {{ $t('Create a workspace') }}
            </h2>
            <p class="mt-1 max-w-md text-[13px]/5 text-fg-tertiary">
                {{ $t('Keep machines, people and billing in one place.') }}
            </p>
            <DashButton
                class="mt-5"
                variant="primary"
                :icon="Plus"
                :label="$t('New workspace')"
                @click="creating = true"
            />
        </div>

        <WorkspaceList
            v-else-if="isNew"
            :workspaces="workspaces"
            @create="creating = true"
        />

        <template v-else>
            <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search workspaces')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <span class="min-w-0 flex-1" />
                <span class="text-[12px]/4 text-fg-muted">{{ summary }}</span>
            </div>

            <DashTable class="border-t-[0.5px] border-edge-tabs">
                <template #head>
                    <DashTh icon="layers-fill" :width="340" first>{{
                        $t('Workspace')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="150">{{
                        $t('Status')
                    }}</DashTh>
                    <DashTh icon="key-fill" :width="140">{{
                        $t('Your role')
                    }}</DashTh>
                    <DashTh icon="machines-fill" :width="120">{{
                        $t('Machines')
                    }}</DashTh>
                    <DashTh icon="user-fill" fill>{{ $t('Members') }}</DashTh>
                </template>

                <DashTr
                    v-for="workspace in shown"
                    :key="workspace.id"
                    clickable
                    @click="open(workspace)"
                >
                    <DashTd first>
                        <span class="flex min-w-0 items-center gap-2.5">
                            <span
                                class="flex size-6 shrink-0 items-center justify-center overflow-hidden rounded-[6px] text-[11px]/4 font-semibold"
                                :class="workspaceTileColor(workspace.id)"
                                aria-hidden="true"
                            >
                                <img
                                    v-if="workspace.logoUrl"
                                    :src="workspace.logoUrl"
                                    alt=""
                                    class="size-full object-cover"
                                />
                                <template v-else>{{
                                    workspaceInitial(workspace.name)
                                }}</template>
                            </span>
                            <a
                                :href="workspace.switchUrl"
                                class="max-w-[160px] shrink-0 truncate font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                @click.stop
                                >{{ workspace.name }}</a
                            >
                            <span
                                class="min-w-0 truncate text-[12px]/4 tracking-[-0.005em] text-fg-faint"
                                >{{ workspaceAddress(workspace.url) }}</span
                            >
                        </span>
                    </DashTd>
                    <DashTd>
                        <StatusBadge v-bind="status(workspace)" />
                    </DashTd>
                    <DashTd>
                        <span
                            class="truncate text-[12.5px]/4 text-fg-secondary"
                            >{{ workspace.role ?? '–' }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            class="text-[12.5px]/4 text-fg-secondary tabular-nums"
                            >{{ workspace.machineCount }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span
                            class="text-[12.5px]/4 text-fg-secondary tabular-nums"
                            >{{ workspace.memberCount }}</span
                        >
                    </DashTd>
                </DashTr>
            </DashTable>

            <p
                v-if="shown.length === 0"
                class="px-6 py-10 text-center text-[13px]/5 text-fg-muted"
            >
                {{ $t('No workspaces match that.') }}
            </p>
            <p v-else class="px-6 py-3 text-[12px]/4 text-fg-muted">
                {{ $t('One per client, team or company.') }}
            </p>
        </template>

        <CreateWorkspaceDialog v-model:open="creating" :domain="domain" />
    </div>
</template>
