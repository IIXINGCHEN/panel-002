<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import { toast } from '@/lib/toast';
import { shortSha, triggerLabel } from '@/components/apps/appTypes';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTh from '@/components/dash/DashTh.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import TablePagination from '@/components/dash/TablePagination.vue';
import DeploymentPanel from '@/components/deployments/DeploymentPanel.vue';
import DeploymentRow from '@/components/deployments/DeploymentRow.vue';
import {
    byDay,
    failingIds,
    foldTries,
    isGoing,
    newestIds,
    reason,
} from '@/components/deployments/deployments';
import type { Deployment } from '@/components/deployments/deployments';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { usePagination } from '@/composables/usePagination';
import { deployUrl } from '@/lib/deployment';
import { onWorkspace } from '@/lib/workspaceRoute';
import deploymentRoutes from '@/routes/workspace/deployments';
import type { WorkspaceAccess } from '@/types';

/** The new dashboard's deploys: day by day, what's live, what still needs fixing and why. */
const props = defineProps<{
    workspaceSlug: string;
    deploys: Deployment[];
    machines: { id: number; name: string; connection: string }[];
    deployEnabled: boolean;
}>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

type Filter = 'all' | 'going' | 'failing';
const filter = ref<Filter>('all');
const search = ref('');
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const failing = computed(() => failingIds(props.deploys));
const newest = computed(() => newestIds(props.deploys));
const pills = computed(() => [
    { value: 'all' as const, label: trans('All'), count: props.deploys.length },
    {
        value: 'failing' as const,
        label: trans('Needs fixing'),
        count: failing.value.size,
    },
    {
        value: 'going' as const,
        label: trans('In progress'),
        count: props.deploys.filter(isGoing).length,
    },
]);

const needle = computed(() => search.value.trim().toLowerCase());
const entries = computed(() =>
    foldTries(
        props.deploys.filter(
            (row) =>
                (filter.value === 'all' ||
                    (filter.value === 'going'
                        ? isGoing(row)
                        : failing.value.has(row.id))) &&
                (!needle.value ||
                    [
                        row.name,
                        row.service,
                        row.machine.name,
                        row.by,
                        row.repo,
                        row.branch,
                        row.image,
                        shortSha(row.commit),
                        triggerLabel(row.trigger, row.kind),
                        reason(row),
                    ]
                        .join(' ')
                        .toLowerCase()
                        .includes(needle.value)),
        ),
    ),
);
const {
    page: tablePage,
    pageSize,
    pages,
    paged,
    total,
} = usePagination(entries, 'deployments', [search, filter]);
const days = computed(() => byDay(paged.value));

const unfolded = ref<Set<string>>(new Set());
function toggle(id: string): void {
    const next = new Set(unfolded.value);
    if (!next.delete(id)) next.add(id);
    unfolded.value = next;
}

const dismissing = ref(false);
/** Marks failed deploys as done, so they leave Needs fixing, or puts them back. */
function dismiss(ids: string[], done = true): void {
    dismissing.value = true;
    router.post(
        onWorkspace(deploymentRoutes.dismiss(props.workspaceSlug)).url,
        { ids, done },
        {
            preserveScroll: true,
            preserveState: true,
            only: ['deploys'],
            onSuccess: () => {
                if (!done) return;
                // Out of the way of the toast's Undo.
                panelOpen.value = false;
                toast.success(trans('Marked as done'), {
                    action: {
                        label: trans('Undo'),
                        onClick: () => dismiss(ids, false),
                    },
                });
            },
            onFinish: () => (dismissing.value = false),
        },
    );
}

function clearFilters(): void {
    filter.value = 'all';
    search.value = '';
}

const panelOpen = ref(false);
const openId = ref<string | null>(null);
const openRow = computed(
    () => props.deploys.find((row) => row.id === openId.value) ?? null,
);
const reachable = computed(
    () =>
        props.deployEnabled &&
        ['online', 'degraded'].includes(
            props.machines.find(
                (machine) => machine.id === openRow.value?.machine.id,
            )?.connection ?? '',
        ),
);

function open(row: Deployment, event: MouseEvent | KeyboardEvent): void {
    if ((event.metaKey || event.ctrlKey) && row.serviceKey) {
        window.open(
            deployUrl(props.workspaceSlug, row.machine.id, row.serviceKey),
            '_blank',
        );

        return;
    }
    openId.value = row.id;
    panelOpen.value = true;
}

/** A deploy sent from the panel takes its place there once the list has it. */
function follow(jobId: string): void {
    clearFilters();
    router.reload({
        only: ['deploys'],
        onSuccess: () => (openId.value = jobId),
    });
}

function onKeydown(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    if (
        event.key !== '/' ||
        event.metaKey ||
        event.ctrlKey ||
        panelOpen.value ||
        target?.closest('input, textarea, select, [contenteditable]')
    )
        return;
    event.preventDefault();
    searchWell.value?.focus();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));
</script>

<template>
    <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
        <SearchWell
            ref="searchWell"
            v-model="search"
            :placeholder="$t('Search deploys')"
            :width="260"
            shortcut="/"
            class="max-sm:w-full!"
        />
        <FilterPills v-model="filter" :options="pills" :label="$t('Show')" />
        <DashButton
            v-if="canManage && filter === 'failing' && failing.size > 1"
            class="ml-auto max-sm:hidden!"
            icon="check"
            :label="$t('Mark all as done')"
            :disabled="dismissing"
            @click="dismiss([...failing])"
        />
    </div>

    <DashTable>
        <template #head>
            <DashTh :width="270" first>{{ $t('App') }}</DashTh>
            <DashTh shrinks fill style="min-width: 220px">{{
                $t('Result')
            }}</DashTh>
            <DashTh :drops="1" :width="120">{{ $t('Version') }}</DashTh>
            <DashTh :drops="3" :width="160">{{ $t('Started by') }}</DashTh>
            <DashTh :drops="2" :width="82">{{ $t('Took') }}</DashTh>
            <DashTh :width="78">{{ $t('Time') }}</DashTh>
        </template>
        <template v-for="day in days" :key="day.key">
            <tr>
                <th
                    colspan="6"
                    scope="rowgroup"
                    class="border-b-[0.5px] border-b-edge bg-[rgb(127_135_180/0.07)] px-5 py-2 text-left text-[12.5px]/5 font-medium text-fg-secondary max-sm:-mx-4 max-sm:-my-3 max-sm:flex-[1_1_100%] max-sm:border-0 max-sm:px-4"
                >
                    {{ day.label }}
                </th>
            </tr>
            <template v-for="{ row, tries } in day.entries" :key="row.id">
                <DeploymentRow
                    :row="row"
                    :failing="failing.has(row.id)"
                    :selected="panelOpen && openId === row.id"
                    @open="open(row, $event)"
                />
                <tr v-if="tries.length">
                    <td colspan="6" class="border-b-[0.5px] border-b-edge p-0">
                        <button
                            type="button"
                            class="flex h-9 w-full cursor-pointer items-center gap-1.5 pl-[64px] text-[12.5px]/4 text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring) max-sm:h-auto max-sm:pl-0"
                            :aria-expanded="unfolded.has(row.id)"
                            @click="toggle(row.id)"
                        >
                            <FilledIcon
                                :name="
                                    unfolded.has(row.id)
                                        ? 'chevron-down'
                                        : 'chevron-right'
                                "
                                :size="13"
                            />
                            {{
                                tries.length === 1
                                    ? $t('1 earlier try failed too')
                                    : $t(':count earlier tries failed too', {
                                          count: String(tries.length),
                                      })
                            }}
                        </button>
                    </td>
                </tr>
                <template v-if="unfolded.has(row.id)">
                    <DeploymentRow
                        v-for="attempt in tries"
                        :key="attempt.id"
                        :row="attempt"
                        :failing="false"
                        nested
                        :selected="panelOpen && openId === attempt.id"
                        @open="open(attempt, $event)"
                    />
                </template>
            </template>
        </template>
    </DashTable>
    <TablePagination
        v-model:page="tablePage"
        v-model:page-size="pageSize"
        :total="total"
        :pages="pages"
    />
    <EmptyNote
        v-if="entries.length === 0"
        :title="
            needle
                ? $t('No deploys match these filters.')
                : filter === 'failing'
                  ? $t('Nothing needs fixing.')
                  : $t('Nothing is deploying right now.')
        "
        :clearable="needle !== ''"
        @clear="clearFilters"
    />

    <DeploymentPanel
        v-model:open="panelOpen"
        :workspace-slug="workspaceSlug"
        :row="openRow"
        :newest="openRow !== null && newest.has(openRow.id)"
        :can-manage="canManage"
        :reachable="reachable"
        :failing="openRow !== null && failing.has(openRow.id)"
        :dismissing="dismissing"
        @dismiss="(done) => openRow && dismiss([openRow.id], done)"
        @started="follow"
        @changed="router.reload({ only: ['deploys'] })"
    />
</template>
