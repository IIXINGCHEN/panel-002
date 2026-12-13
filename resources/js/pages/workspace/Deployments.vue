<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import type { DeployRow } from '@/components/apps/appTypes';
import {
    rowStatus,
    seconds,
    shortSha,
    triggerLabel,
} from '@/components/apps/appTypes';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import TablePagination from '@/components/dash/TablePagination.vue';
import { usePagination } from '@/composables/usePagination';
import { useWhenVisible } from '@/composables/useWhenVisible';
import { jobStatus } from '@/lib/jobStatus';
import { timeAgo } from '@/lib/timeAgo';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import type { Workspace } from '@/types';

type Deployment = DeployRow & {
    machine: { id: number; name: string };
    /** The app's key, as its page's address has it. */
    service: string;
    /** The app's name in the panel: its label, or its key. */
    name: string;
};

type Filter = 'all' | 'going' | 'failed';

const props = defineProps<{
    workspace: Workspace;
    deploys: Deployment[];
    limit: number;
}>();

const GOING = ['queued', 'running'];
const FAILED = ['failed', 'timed_out', 'refused', 'stale'];

const filter = ref<Filter>('all');
const search = ref('');
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const going = (row: Deployment): boolean => GOING.includes(row.state);
const failed = (row: Deployment): boolean => FAILED.includes(row.state);

const pills = computed(() => [
    {
        value: 'all' as const,
        label: trans('All'),
        count: props.deploys.length,
    },
    {
        value: 'going' as const,
        label: trans('Going'),
        count: props.deploys.filter(going).length,
    },
    {
        value: 'failed' as const,
        label: trans('Failed'),
        count: props.deploys.filter(failed).length,
    },
]);

const needle = computed(() => search.value.trim().toLowerCase());

const shown = computed(() =>
    props.deploys
        .filter((row) =>
            filter.value === 'going'
                ? going(row)
                : filter.value === 'failed'
                  ? failed(row)
                  : true,
        )
        .filter(
            (row) =>
                !needle.value ||
                `${row.name} ${row.service} ${row.machine.name}`
                    .toLowerCase()
                    .includes(needle.value),
        ),
);

const {
    page: tablePage,
    pageSize,
    pages,
    paged,
    total,
} = usePagination(shown, 'deployments', [search, filter]);

function badge(row: Deployment): {
    status: ReturnType<typeof rowStatus>['status'];
    label: string;
} {
    if (going(row)) {
        return {
            status: 'deploying',
            label: jobStatus(row.state, row.phase, row.progress).label,
        };
    }

    return rowStatus(row);
}

function version(row: Deployment): { text: string; mono: boolean } {
    const sha = shortSha(row.commit);
    if (sha) return { text: sha, mono: true };
    if (row.image) return { text: row.image, mono: true };

    return { text: '–', mono: false };
}

function duration(row: Deployment): string {
    if (row.durationSecs !== null) return seconds(row.durationSecs);

    return going(row) ? trans('Going') : '–';
}

/** The app's page, on its Deploys tab. */
function appUrl(row: Deployment): string {
    const url = onWorkspace(
        machinesRoutes.services.show({
            workspace: props.workspace.slug,
            machine: row.machine.id,
            service: `app:${row.service}`,
        }),
    ).url;

    return `${url}/deploys`;
}

function open(row: Deployment, event?: MouseEvent | KeyboardEvent): void {
    if (event && (event.metaKey || event.ctrlKey)) {
        window.open(appUrl(row), '_blank');

        return;
    }
    router.visit(appUrl(row));
}

function onKeydown(event: KeyboardEvent): void {
    const target = event.target as HTMLElement | null;
    const typing =
        target?.isContentEditable ||
        ['INPUT', 'TEXTAREA', 'SELECT'].includes(target?.tagName ?? '');

    if (event.key === '/' && !typing && !event.metaKey && !event.ctrlKey) {
        event.preventDefault();
        searchWell.value?.focus();
    }
}

// While a deploy is going, check back often so its state moves on here.
const anyGoing = computed(() => props.deploys.some(going));
const whenVisible = useWhenVisible();
let timer: ReturnType<typeof setTimeout> | undefined;

function poll(): void {
    clearTimeout(timer);
    if (!anyGoing.value) return;
    timer = setTimeout(
        () =>
            whenVisible(() =>
                router.reload({ only: ['deploys'], onFinish: poll }),
            ),
        5000,
    );
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    poll();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    clearTimeout(timer);
});
</script>

<template>
    <Head :title="$t('Deployments')" />

    <DashHeader :crumbs="[{ label: $t('Deployments') }]" />

    <div
        v-if="deploys.length === 0"
        class="flex min-h-full flex-col items-center justify-center px-6 py-16 text-center"
    >
        <EmptyArt kind="drop" />
        <h2
            class="mt-6 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
        >
            {{ $t('No deploys yet') }}
        </h2>
        <p class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary">
            {{ $t('Deploys and rollbacks of every app show up here.') }}
        </p>
    </div>

    <template v-else>
        <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
            <SearchWell
                ref="searchWell"
                v-model="search"
                :placeholder="$t('Search apps or machines')"
                :width="260"
                shortcut="/"
                class="max-sm:w-full!"
            />
            <FilterPills
                v-model="filter"
                :options="pills"
                :label="$t('Show')"
            />
        </div>

        <DashTable class="border-t-[0.5px] border-edge-tabs">
            <template #head>
                <DashTh icon="history" :width="150" first>{{
                    $t('When')
                }}</DashTh>
                <DashTh icon="layers-fill" fill>{{ $t('App') }}</DashTh>
                <DashTh icon="code-fill" :width="200">{{
                    $t('Version')
                }}</DashTh>
                <DashTh icon="branch-fill" :width="140">{{
                    $t('Trigger')
                }}</DashTh>
                <DashTh icon="user-fill" :width="150">{{ $t('By') }}</DashTh>
                <DashTh icon="activity-fill" :width="160">{{
                    $t('State')
                }}</DashTh>
                <DashTh icon="update-fill" :width="110" class="border-r-0!">{{
                    $t('Took')
                }}</DashTh>
            </template>
            <DashTr
                v-for="row in paged"
                :key="row.id"
                clickable
                tabindex="0"
                :aria-label="$t('Open :name', { name: row.name })"
                @click="open(row, $event)"
                @keydown.enter="open(row, $event)"
            >
                <DashTd first>
                    <span
                        class="text-fg-primary"
                        :title="
                            row.createdAt
                                ? new Date(row.createdAt).toLocaleString()
                                : undefined
                        "
                        >{{ timeAgo(row.createdAt) }}</span
                    >
                </DashTd>
                <DashTd>
                    <span
                        class="max-w-[320px] min-w-0 truncate text-fg-primary"
                        :title="row.name"
                        >{{ row.name }}</span
                    >
                    <span
                        class="max-w-[200px] min-w-0 truncate text-fg-muted"
                        :title="row.machine.name"
                        >{{ row.machine.name }}</span
                    >
                </DashTd>
                <DashTd>
                    <span
                        class="max-w-[180px] min-w-0 truncate"
                        :class="
                            version(row).mono
                                ? 'font-ui-mono text-[12px] text-fg-muted'
                                : 'text-fg-muted'
                        "
                        :title="row.commit ?? row.image ?? undefined"
                        >{{ version(row).text }}</span
                    >
                </DashTd>
                <DashTd>
                    {{ triggerLabel(row.trigger, row.kind) }}
                    <span v-if="row.noCache" class="text-fg-muted">{{
                        $t('· no cache')
                    }}</span>
                </DashTd>
                <DashTd>{{ row.by ?? '–' }}</DashTd>
                <DashTd>
                    <StatusBadge
                        :status="badge(row).status"
                        :label="badge(row).label"
                    />
                </DashTd>
                <DashTd class="border-r-0!">
                    <span class="font-ui-mono text-[12px] text-fg-tertiary">{{
                        duration(row)
                    }}</span>
                </DashTd>
            </DashTr>
        </DashTable>
        <TablePagination
            v-model:page="tablePage"
            v-model:page-size="pageSize"
            :total="total"
            :pages="pages"
        />

        <p
            v-if="shown.length === 0"
            class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
        >
            {{ $t('No deploys match these filters.') }}
        </p>
        <p
            v-else-if="deploys.length >= limit"
            class="px-5 py-4 text-center text-[12px]/4 text-fg-muted"
        >
            {{
                $t(
                    'Showing the latest :count deploys. Each app’s page has its full history.',
                    { count: String(limit) },
                )
            }}
        </p>
    </template>
</template>
