<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Ellipsis, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import { ahead, notAhead } from '@/components/explore/ahead';
import type { AlertDraft } from '@/components/explore/AlertDialog.vue';
import AlertDialog from '@/components/explore/AlertDialog.vue';
import type { ChartAlert } from '@/components/explore/alerts';
import { everyText, limitText, stateOf } from '@/components/explore/alerts';
import ConfirmDialog from '@/components/explore/ConfirmDialog.vue';
import type { SourceInfo } from '@/components/explore/explore';
import { figureName, figureOf, show } from '@/components/explore/explore';
import AlertsDialog from '@/components/monitors/AlertsDialog.vue';
import { relative } from '@/components/monitors/monitors';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { workspacePath } from '@/lib/workspaceRoute';
import type { Workspace } from '@/types';

type Filter = 'all' | 'over' | 'ok' | 'paused';

const props = defineProps<{
    workspace: Workspace;
    alerts: ChartAlert[];
    sources: SourceInfo[];
    canManage: boolean;
    /** Alerts on charts are switched off in the alert settings. */
    muted: boolean;
    /** Where every alert goes, and which kinds are sent. */
    settings: InstanceType<typeof AlertsDialog>['$props']['alerts'];
    most: number;
}>();

const BLANK: AlertDraft = {
    name: '',
    query: {
        source: 'machines',
        show: ['avg(cpu)'],
        where: [],
        by: ['machine'],
        order: 'desc',
        limit: 10,
    },
    looksBack: '15m',
    side: 'above',
    limit: null,
    every: 60,
};

const now = ref(Date.now());
const search = ref('');
const filter = ref<Filter>('all');
const dialogOpen = ref(false);
const settingsOpen = ref(false);
const draft = ref<AlertDraft>(BLANK);
const removing = ref<ChartAlert | null>(null);
const busy = ref(false);

const kindOf = (one: ChartAlert): Filter =>
    one.paused ? 'paused' : one.state === 'over' ? 'over' : 'ok';
const count = (kind: Filter): number =>
    props.alerts.filter((one) => kindOf(one) === kind).length;
const filters = computed(() => [
    { value: 'all' as const, label: trans('All'), count: props.alerts.length },
    {
        value: 'over' as const,
        label: trans('Past the limit'),
        count: count('over'),
    },
    { value: 'ok' as const, label: trans('OK'), count: count('ok') },
    {
        value: 'paused' as const,
        label: trans('Paused'),
        count: count('paused'),
    },
]);
const rows = computed(() => {
    const words = search.value.trim().toLowerCase().split(/\s+/);

    return props.alerts.filter((one) => {
        const text = `${one.name} ${one.text}`.toLowerCase();

        return (
            (filter.value === 'all' || kindOf(one) === filter.value) &&
            words.every((word) => text.includes(word))
        );
    });
});

const href = (one: ChartAlert): string =>
    workspacePath(`/monitors/alerts/${one.id}`);

function watched(one: ChartAlert): string {
    const source = props.sources.find((each) => each.key === one.query.source);
    const figure = figureName(figureOf(source, one.query.show[0]));

    return source ? `${trans(source.label)}: ${figure}` : figure;
}

function add(): void {
    draft.value = { ...BLANK };
    dialogOpen.value = true;
}

function edit(one: ChartAlert): void {
    draft.value = {
        id: one.id,
        name: one.name,
        query: one.query,
        looksBack: one.looksBack,
        side: one.side,
        limit: one.limit,
        every: one.every,
    };
    dialogOpen.value = true;
}

function pause(one: ChartAlert): void {
    router.patch(
        `${href(one)}/pause`,
        { paused: !one.paused },
        { preserveScroll: true },
    );
}

function remove(): void {
    if (!removing.value) return;
    busy.value = true;
    router.delete(href(removing.value), {
        preserveScroll: true,
        onFinish: () => {
            busy.value = false;
            removing.value = null;
        },
    });
}

let clock: ReturnType<typeof setInterval> | undefined;
let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    clock = setInterval(() => (now.value = Date.now()), 15_000);
    poll = setInterval(() => {
        if (document.visibilityState === 'visible') {
            router.reload({ only: ['alerts'] });
        }
    }, 60_000);
});
onBeforeUnmount(() => {
    clearInterval(clock);
    clearInterval(poll);
});
</script>

<template>
    <Head :title="$t('Alerts')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: workspacePath('/monitors') },
            { label: $t('Alerts') },
        ]"
    >
        <template v-if="canManage" #actions>
            <DashButton
                :label="$t('Alert settings')"
                :title="$t('Where alerts go, and which ones are sent')"
                @click="settingsOpen = true"
            />
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('New alert')"
                :disabled="alerts.length >= most"
                :title="
                    alerts.length >= most
                        ? $t('A workspace can have :limit alerts', {
                              limit: String(most),
                          })
                        : undefined
                "
                @click="add"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col pb-10">
        <MonitorTabs active="alerts" />

        <p
            v-if="muted && alerts.length"
            class="mx-5 mt-3 rounded-[10px] border-[0.5px] border-edge-tray bg-surface-tray px-4 py-2.5 text-[13px]/5 text-fg-secondary"
        >
            {{
                $t(
                    'Alerts on charts are switched off in this workspace’s alert settings, so nobody is told. They’re still checked here.',
                )
            }}
        </p>

        <template v-if="alerts.length">
            <div class="flex flex-wrap items-center gap-2 px-5 py-3">
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search alerts')"
                    :width="240"
                />
                <FilterPills
                    v-model="filter"
                    :options="filters"
                    :label="$t('Show')"
                />
            </div>
            <DashTable
                v-if="rows.length"
                class="border-t-[0.5px] border-edge-tabs"
            >
                <template #head>
                    <DashTh icon="mail-fill" :width="190" first>{{
                        $t('Alert')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="120">{{
                        $t('State')
                    }}</DashTh>
                    <DashTh icon="table-fill" :width="150">{{
                        $t('Now')
                    }}</DashTh>
                    <DashTh :drops="3" icon="filter-fill" :width="200">{{
                        $t('Goes off')
                    }}</DashTh>
                    <DashTh :drops="1" icon="search-fill" fill>{{
                        $t('Watches')
                    }}</DashTh>
                    <DashTh :drops="2" icon="history" :width="90">{{
                        $t('Checked')
                    }}</DashTh>
                    <DashTh v-if="canManage" :width="56" />
                </template>
                <DashTr
                    v-for="one in rows"
                    :key="one.id"
                    clickable
                    @pointerenter="ahead(href(one))"
                    @pointerleave="notAhead"
                    @click="router.visit(href(one))"
                >
                    <DashTd first>
                        <a
                            :href="href(one)"
                            class="truncate font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            :title="one.name"
                            @click.stop.prevent="router.visit(href(one))"
                            >{{ one.name }}</a
                        >
                    </DashTd>
                    <DashTd>
                        <StatusBadge
                            :status="stateOf(one).status"
                            :label="stateOf(one).label"
                            :title="one.error ?? undefined"
                        />
                    </DashTd>
                    <DashTd>
                        <span
                            class="shrink-0 tabular-nums"
                            :class="
                                one.state === 'over' && !one.paused
                                    ? 'font-medium text-fg-primary'
                                    : ''
                            "
                            >{{ show(one.value, one.unit) }}</span
                        >
                        <span
                            v-if="one.detail"
                            class="truncate text-[12px]/4 text-fg-muted"
                            :title="one.detail"
                            >{{ one.detail }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span class="truncate">{{ limitText(one) }}</span>
                    </DashTd>
                    <DashTd>
                        <span
                            class="w-0 min-w-24 grow truncate"
                            :title="one.text"
                            >{{ watched(one) }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span v-if="one.checkedAt" :title="everyText(one)">{{
                            relative(one.checkedAt, now)
                        }}</span>
                        <span v-else>–</span>
                    </DashTd>
                    <DashTd
                        v-if="canManage"
                        class="border-r-0! max-sm:ml-auto max-sm:self-end sm:[&>div]:justify-end"
                    >
                        <span @click.stop>
                            <DropdownMenu>
                                <DropdownMenuTrigger as-child>
                                    <DashButton
                                        size="sm"
                                        :icon="Ellipsis"
                                        :aria-label="
                                            $t('More actions for :name', {
                                                name: one.name,
                                            })
                                        "
                                    />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    class="ds-modal min-w-44 font-ui"
                                    align="end"
                                >
                                    <DropdownMenuItem @select="edit(one)">{{
                                        $t('Edit')
                                    }}</DropdownMenuItem>
                                    <DropdownMenuItem @select="pause(one)">{{
                                        one.paused ? $t('Resume') : $t('Pause')
                                    }}</DropdownMenuItem>
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        variant="destructive"
                                        class="text-status-down!"
                                        @select="removing = one"
                                        >{{ $t('Delete') }}</DropdownMenuItem
                                    >
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </span>
                    </DashTd>
                </DashTr>
            </DashTable>
            <EmptyNote
                v-else
                :title="$t('No alert matches that.')"
                clearable
                @clear="
                    search = '';
                    filter = 'all';
                "
            />
        </template>
        <EmptyNote
            v-else
            :title="
                $t(
                    'No alerts on charts. Pick any figure, set a limit, and get told when it goes past it.',
                )
            "
        >
            <DashButton
                v-if="canManage"
                variant="primary"
                :icon="Plus"
                :label="$t('New alert')"
                @click="add"
            />
            <GuideButton
                to="/guides/chart-alerts"
                :label="$t('How alerts work')"
                size="md"
            />
        </EmptyNote>
    </div>

    <AlertsDialog v-model:open="settingsOpen" :alerts="settings" />
    <AlertDialog v-model:open="dialogOpen" :sources="sources" :draft="draft" />
    <ConfirmDialog
        :open="removing !== null"
        :title="$t('Delete :name?', { name: removing?.name ?? '' })"
        :detail="$t('Its history goes too. The chart’s data stays.')"
        :action="$t('Delete')"
        :busy="busy"
        @update:open="(is) => !is && (removing = null)"
        @confirm="remove"
    />
</template>
