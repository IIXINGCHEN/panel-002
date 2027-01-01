<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Ellipsis, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AssistantRobot from '@/components/assistant/AssistantRobot.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import { ahead, notAhead } from '@/components/explore/ahead';
import ConfirmDialog from '@/components/explore/ConfirmDialog.vue';
import type { Template } from '@/components/explore/NewDashboard.vue';
import NewDashboard from '@/components/explore/NewDashboard.vue';
import AskForDashboard from '@/components/explore/AskForDashboard.vue';
import TemplateTable from '@/components/explore/TemplateTable.vue';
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

type Row = {
    id: number;
    name: string;
    description: string | null;
    charts: number;
    /** The sources its charts look at. */
    about: string[];
    by: string | null;
    updatedAt: string | null;
};

const props = defineProps<{
    workspace: Workspace;
    dashboards: Row[];
    templates: Template[];
    sources: { key: string; label: string }[];
    canManage: boolean;
    ai: boolean;
}>();

const now = ref(Date.now());
const search = ref('');
const creating = ref(false);
const removing = ref<Row | null>(null);
const busy = ref(false);

const rows = computed(() => {
    const words = search.value.trim().toLowerCase().split(/\s+/);

    return props.dashboards.filter((one) => {
        const text =
            `${one.name} ${one.description ?? ''} ${one.by ?? ''}`.toLowerCase();

        return words.every((word) => text.includes(word));
    });
});

function looksAt(row: Row): string {
    return row.about
        .map((key) =>
            trans(props.sources.find((one) => one.key === key)?.label ?? key),
        )
        .join(', ');
}

const href = (row: Row): string =>
    workspacePath(`/monitors/dashboards/${row.id}`);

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
onMounted(() => (clock = setInterval(() => (now.value = Date.now()), 30_000)));
onBeforeUnmount(() => clearInterval(clock));
</script>

<template>
    <Head :title="$t('Dashboards')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: workspacePath('/monitors') },
            { label: $t('Dashboards') },
        ]"
    >
        <template v-if="canManage" #actions>
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('New dashboard')"
                @click="creating = true"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col pb-10">
        <MonitorTabs active="dashboards" />

        <template v-if="dashboards.length">
            <div class="flex items-center gap-2 px-5 py-3">
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search dashboards')"
                    :width="260"
                    class="max-sm:w-full!"
                />
            </div>
            <DashTable
                v-if="rows.length"
                class="border-t-[0.5px] border-edge-tabs"
            >
                <template #head>
                    <DashTh icon="layout-grid" fill first>{{
                        $t('Dashboard')
                    }}</DashTh>
                    <DashTh :drops="2" icon="activity-fill" :width="80">{{
                        $t('Charts')
                    }}</DashTh>
                    <DashTh :drops="3" icon="search-fill" :width="240">{{
                        $t('Looks at')
                    }}</DashTh>
                    <DashTh :drops="1" icon="user-fill" :width="140">{{
                        $t('Made by')
                    }}</DashTh>
                    <DashTh icon="history" :width="110">{{
                        $t('Changed')
                    }}</DashTh>
                    <DashTh v-if="canManage" :width="56" />
                </template>
                <DashTr
                    v-for="row in rows"
                    :key="row.id"
                    clickable
                    @pointerenter="ahead(href(row))"
                    @pointerleave="notAhead"
                    @click="router.visit(href(row))"
                >
                    <DashTd first>
                        <span class="flex min-w-0 grow items-baseline gap-2">
                            <a
                                :href="href(row)"
                                class="shrink-0 font-medium tracking-[-0.01em] text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                @click.stop.prevent="router.visit(href(row))"
                                >{{ row.name }}</a
                            >
                            <span
                                v-if="row.description"
                                class="w-0 grow truncate text-[12.5px]/5 text-fg-muted"
                                :title="row.description"
                                >{{ row.description }}</span
                            >
                        </span>
                    </DashTd>
                    <DashTd>
                        <span class="tabular-nums">{{ row.charts }}</span>
                    </DashTd>
                    <DashTd>
                        <span
                            class="truncate sm:w-0 sm:grow"
                            :title="looksAt(row)"
                            >{{ looksAt(row) || '–' }}</span
                        >
                    </DashTd>
                    <DashTd class="max-sm:hidden!">
                        <span class="truncate">{{ row.by ?? '–' }}</span>
                    </DashTd>
                    <DashTd>
                        <span v-if="row.updatedAt">{{
                            relative(row.updatedAt, now)
                        }}</span>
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
                                                name: row.name,
                                            })
                                        "
                                    />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    class="ds-modal min-w-44 font-ui"
                                    align="end"
                                >
                                    <DropdownMenuItem
                                        @select="
                                            router.visit(`${href(row)}?edit=1`)
                                        "
                                        >{{ $t('Edit') }}</DropdownMenuItem
                                    >
                                    <DropdownMenuItem
                                        @select="
                                            router.post(
                                                `${href(row)}/duplicate`,
                                            )
                                        "
                                        >{{ $t('Copy') }}</DropdownMenuItem
                                    >
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        variant="destructive"
                                        class="text-status-down!"
                                        @select="removing = row"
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
                :title="$t('No dashboard matches that.')"
                clearable
                @clear="search = ''"
            />
        </template>
        <template v-else-if="canManage">
            <div v-if="ai" class="px-5 pt-3.5 pb-1">
                <DashTray
                    :title="$t('Tell Murphy what you want to see')"
                    panel-class="px-[18px] py-3.5"
                >
                    <template #icon>
                        <AssistantRobot
                            small
                            still
                            class="-my-1 -ml-1 size-6 shrink-0"
                        />
                    </template>
                    <AskForDashboard titled />
                </DashTray>
            </div>
            <div
                class="flex min-h-14 flex-wrap items-center gap-x-2 gap-y-0.5 px-5 py-3 text-[13px]/5"
            >
                <h2 class="font-medium tracking-[-0.005em] text-fg-primary">
                    {{
                        ai
                            ? $t('Or start from one of these')
                            : $t('Start from one of these')
                    }}
                </h2>
                <p class="text-pretty text-fg-muted">
                    {{
                        $t(
                            'Each one makes a copy with your own data in it. Change the charts, or add your own.',
                        )
                    }}
                </p>
            </div>
            <TemplateTable :templates="templates" :sources="sources" />
        </template>
        <EmptyNote
            v-else
            :title="
                $t(
                    'No dashboards here. Someone who can manage machines can make one.',
                )
            "
        />
    </div>

    <NewDashboard v-model:open="creating" :templates="templates" :ai="ai" />
    <ConfirmDialog
        :open="removing !== null"
        :title="$t('Delete :name?', { name: removing?.name ?? '' })"
        :detail="
            $t('It’s deleted for everyone in this workspace. The data stays.')
        "
        :action="$t('Delete')"
        :busy="busy"
        @update:open="(is) => !is && (removing = null)"
        @confirm="remove"
    />
</template>
