<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Check, Plus } from '@lucide/vue';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import BackupDestinationDialog from '@/components/workspace/BackupDestinationDialog.vue';
import BackupMachinesTable from '@/components/backups/BackupMachinesTable.vue';
import BackupsCards from '@/components/backups/BackupsCards.vue';
import BackupsOff from '@/components/backups/BackupsOff.vue';
import DestinationsTable from '@/components/backups/DestinationsTable.vue';
import HistoryTable from '@/components/backups/HistoryTable.vue';
import {
    destinationKind,
    firstError,
    post,
    when,
} from '@/components/backups/backups';
import type {
    BackupMachine,
    BackupRow,
    BackupService,
    BackupsSummary,
    Destination,
    Restorable,
    Schedule,
} from '@/components/backups/backups';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTab from '@/components/dash/DashTab.vue';
import DashTabs from '@/components/dash/DashTabs.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import InputError from '@/components/InputError.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import ConnectMachineButton from '@/components/workspace/ConnectMachineButton.vue';
import { usePathTab } from '@/composables/usePathTab';
import { useWhenVisible } from '@/composables/useWhenVisible';
import type { Guide } from '@/lib/guides';
import { toast } from '@/lib/toast';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import backupsRoutes from '@/routes/workspace/backups';
import machinesRoutes from '@/routes/workspace/machines';
import type { StorageShortcut } from '@/components/integrations/storage';
import type { Workspace, WorkspaceAccess } from '@/types';

type Filter = 'all' | 'covered' | 'uncovered' | 'failed';

const props = defineProps<{
    workspace: Workspace;
    machines: BackupMachine[];
    destinations: Destination[];
    summary: BackupsSummary;
    history: BackupRow[];
    storage?: StorageShortcut[];
    keepReleased: boolean;
}>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const tab = usePathTab(
    workspacePath('/backups'),
    ['machines', 'destinations', 'history'] as const,
    'machines',
);
const tabGuides: Partial<Record<typeof tab.value, Guide>> = {
    destinations: '/guides/backups#1-add-a-destination',
    history: '/guides/backups#history',
};

const tabs = computed(() => [
    {
        value: 'machines' as const,
        label: trans('Machines'),
        icon: 'machines-fill' as const,
    },
    {
        value: 'destinations' as const,
        label: trans('Destinations'),
        icon: 'database-fill' as const,
    },
    {
        value: 'history' as const,
        label: trans('History'),
        icon: 'activity-fill' as const,
    },
]);

const search = ref('');
const filter = ref<Filter>('all');
const destinationFilter = ref<number | null>(null);
const selected = ref<number[]>([]);

function clearFilters(): void {
    filter.value = 'all';
    search.value = '';
    destinationFilter.value = null;
}

const isCovered = (m: BackupMachine) =>
    m.destinationId !== null && m.schedule !== 'off';

// It holds something to back up and nothing copies it anywhere.
const off = computed(() =>
    props.machines.filter((m) => m.schedule === 'off' && m.services > 0),
);

const tests: Record<Filter, (m: BackupMachine) => boolean> = {
    all: () => true,
    covered: isCovered,
    uncovered: (m) => !isCovered(m),
    failed: (m) => m.lastRun?.state === 'failed',
};

const pills = computed(() => [
    {
        value: 'all' as const,
        label: trans('All'),
        count: props.machines.length,
    },
    {
        value: 'covered' as const,
        label: trans('Covered'),
        count: props.machines.filter(tests.covered).length,
    },
    {
        value: 'uncovered' as const,
        label: trans('Not covered'),
        count: props.machines.filter(tests.uncovered).length,
    },
    {
        value: 'failed' as const,
        label: trans('Failed'),
        count: props.machines.filter(tests.failed).length,
    },
]);

const visibleMachines = computed(() => {
    const q = search.value.trim().toLowerCase();

    return props.machines
        .filter(tests[filter.value])
        .filter(
            (m) =>
                destinationFilter.value === null ||
                m.destinationId === destinationFilter.value,
        )
        .filter(
            (m) =>
                !q ||
                `${m.name} ${m.ip} ${m.provider ?? ''}`
                    .toLowerCase()
                    .includes(q),
        );
});

const destinationLabel = computed(
    () =>
        props.destinations.find((d) => d.id === destinationFilter.value)
            ?.name ?? trans('All destinations'),
);

const coveredLine = computed(() =>
    trans(':covered of :total machines are covered.', {
        covered: String(props.summary.covered),
        total: String(props.summary.machines),
    }),
);

type MachineChange = {
    destinationId?: number | null;
    schedule?: Schedule;
    keep?: number;
    destinationKeep?: number | null;
};

const saving = ref<number | null>(null);
const pendingDestinationKeep = ref<{
    machineId: number;
    machineName: string;
    destinationKey: string | null;
    count: number;
} | null>(null);
const confirmingDestinationKeep = ref(false);
const keepProcessing = ref(false);

function saveMachine(machine: BackupMachine, change: MachineChange): void {
    const next = change.destinationKeep;
    if (
        next !== undefined &&
        next !== null &&
        (machine.destinationKeep === null || next < machine.destinationKeep)
    ) {
        pendingDestinationKeep.value = {
            machineId: machine.id,
            machineName: machine.name,
            destinationKey: machine.destinationKeepKey,
            count: next,
        };
        confirmingDestinationKeep.value = true;

        return;
    }
    putMachine(machine, change);
}

function confirmDestinationKeep(): void {
    const pending = pendingDestinationKeep.value;
    if (!pending) return;
    const current = props.machines.find((m) => m.id === pending.machineId);
    if (!current || current.destinationKeepKey !== pending.destinationKey) {
        confirmingDestinationKeep.value = false;
        toast.error(
            trans(
                'This machine’s backup destination changed. Refresh and choose again.',
            ),
        );
        refresh();

        return;
    }
    putMachine(current, { destinationKeep: pending.count }, () => {
        confirmingDestinationKeep.value = false;
    });
}

function putMachine(
    machine: BackupMachine,
    change: MachineChange,
    onSuccess?: () => void,
): void {
    const destinationId =
        change.destinationId !== undefined
            ? change.destinationId
            : machine.destinationId;
    const schedule =
        change.schedule ??
        (destinationId && machine.schedule === 'off' && !machine.destinationId
            ? 'daily'
            : destinationId
              ? machine.schedule
              : 'off');
    const onlyDestinationKeep =
        change.destinationId === undefined &&
        change.schedule === undefined &&
        change.keep === undefined &&
        change.destinationKeep !== undefined;

    router.put(
        workspacePath(`/machines/${machine.id}/backups`),
        onlyDestinationKeep
            ? {
                  destination_keep: change.destinationKeep,
                  expected_destination_keep: machine.destinationKeep,
                  expected_destination_key: machine.destinationKeepKey,
              }
            : {
                  destination_id: destinationId,
                  schedule,
                  expected_destination_key: machine.destinationKeepKey,
                  ...(change.keep === undefined ? {} : { keep: change.keep }),
                  ...(change.destinationKeep === undefined
                      ? {}
                      : {
                            destination_keep: change.destinationKeep,
                            expected_destination_keep: machine.destinationKeep,
                        }),
              },
        {
            preserveScroll: true,
            preserveState: true,
            // How many are kept decides which backups History can restore.
            only: [
                'machines',
                'destinations',
                'summary',
                ...(change.keep === undefined ? [] : ['history']),
            ],
            onStart: () => {
                saving.value = machine.id;
                if (onSuccess) keepProcessing.value = true;
            },
            onFinish: () => {
                saving.value = null;
                keepProcessing.value = false;
            },
            onSuccess,
            onError: (bag) => {
                toast.error(
                    `${machine.name}: ${Object.values(bag)[0] ?? trans('That didn’t save.')}`,
                );
                if (onSuccess) {
                    confirmingDestinationKeep.value = false;
                }
                refresh();
            },
        },
    );
}

const running = ref<number[]>([]);

async function runOne(machine: BackupMachine): Promise<number | string> {
    if (machine.unavailable) return machine.unavailable;
    running.value = [...running.value, machine.id];
    try {
        const { ok, data } = await post(
            onWorkspace(
                machinesRoutes.backups.run({
                    workspace: props.workspace.slug,
                    machine: machine.id,
                }),
            ).url,
        );

        return ok
            ? Number(data.started ?? 0)
            : firstError(data, trans('The backup could not start.'));
    } finally {
        running.value = running.value.filter((id) => id !== machine.id);
    }
}

async function backUp(machine: BackupMachine): Promise<void> {
    const result = await runOne(machine);
    if (typeof result === 'string') {
        toast.error(`${machine.name}: ${result}`);

        return;
    }
    toast.success(
        result === 1
            ? trans('Backing up 1 service on :name.', { name: machine.name })
            : trans('Backing up :count services on :name.', {
                  count: String(result),
                  name: machine.name,
              }),
    );
    refresh();
}

const runningAll = ref(false);
const runTargets = computed(() =>
    selected.value.length
        ? props.machines.filter((m) => selected.value.includes(m.id))
        : props.machines.filter((m) => m.destinationId !== null),
);

async function backUpAll(): Promise<void> {
    if (runningAll.value) return;
    const targets = runTargets.value;
    if (!targets.length) {
        toast.error(trans('Pick a destination for a machine first.'));

        return;
    }
    runningAll.value = true;
    let started = 0;
    const problems: string[] = [];
    try {
        for (const machine of targets) {
            const result = await runOne(machine);
            if (typeof result === 'string') {
                problems.push(`${machine.name}: ${result}`);
            } else {
                started++;
            }
        }
    } finally {
        runningAll.value = false;
    }
    if (started) {
        toast.success(
            started === 1
                ? trans('Backing up 1 machine.')
                : trans('Backing up :count machines.', {
                      count: String(started),
                  }),
        );
    }
    for (const problem of problems.slice(0, 3)) toast.error(problem);
    if (problems.length > 3) {
        toast.error(
            trans(':count more couldn’t start.', {
                count: String(problems.length - 3),
            }),
        );
    }
    selected.value = [];
    refresh();
}

const backUpLabel = computed(() =>
    selected.value.length > 1
        ? trans('Back up :count machines', {
              count: String(selected.value.length),
          })
        : trans('Back up now'),
);

const dialogOpen = ref(false);
const editing = ref<Destination | null>(null);
const initialType = ref<'s3' | 'machine'>('s3');

function addDestination(type: 's3' | 'machine' = 's3'): void {
    editing.value = null;
    initialType.value = type;
    dialogOpen.value = true;
}

function editDestination(destination: Destination): void {
    editing.value = destination;
    dialogOpen.value = true;
}

const removing = ref<Destination | null>(null);
const confirmingRemove = ref(false);
const removeProcessing = ref(false);

function askRemove(destination: Destination): void {
    removing.value = destination;
    confirmingRemove.value = true;
}

function removeDestination(): void {
    if (!removing.value) return;

    router.delete(workspacePath(`/backup-destinations/${removing.value.id}`), {
        preserveScroll: true,
        onStart: () => (removeProcessing.value = true),
        onFinish: () => (removeProcessing.value = false),
        onSuccess: () => (confirmingRemove.value = false),
    });
}

function retry(destination: Destination): void {
    router.post(
        workspacePath(`/backup-destinations/${destination.id}/retry`),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onError: (bag) =>
                toast.error(
                    Object.values(bag)[0] ?? trans('That didn’t start.'),
                ),
        },
    );
}

const dialogMachines = computed(() =>
    props.machines.map((m) => ({
        id: m.id,
        name: m.name,
        online: ['online', 'degraded'].includes(m.connection),
    })),
);

const restoring = ref<Restorable | null>(null);
const restoreOpen = ref(false);
const restoreConfirm = ref('');
const restoreBusy = ref(false);
const restoreError = ref<string | null>(null);

function openRestore(target: Restorable, cannot: string | null): void {
    if (cannot) {
        toast.error(cannot);

        return;
    }
    restoring.value = target;
    restoreConfirm.value = '';
    restoreError.value = null;
    restoreOpen.value = true;
}

function restoreService(machine: BackupMachine, service: BackupService): void {
    if (!service.last) return;
    openRestore(
        {
            id: service.last.id,
            serviceName: service.last.serviceName,
            label: service.name,
            machine: machine.name,
            createdAt: service.last.createdAt ?? '',
            undo: service.last.trigger === 'pre-restore',
        },
        service.last.cannotRestore,
    );
}

function restoreBackup(backup: BackupRow): void {
    openRestore(
        {
            id: backup.id,
            serviceName: backup.serviceName,
            label: backup.serviceLabel,
            machine: backup.machine.name,
            createdAt: backup.createdAt,
            undo: backup.trigger === 'pre-restore',
        },
        backup.cannotRestore,
    );
}

async function restore(): Promise<void> {
    const target = restoring.value;
    if (!target || restoreConfirm.value !== target.serviceName) return;
    restoreBusy.value = true;
    restoreError.value = null;
    try {
        const { ok, data } = await post(
            onWorkspace(
                backupsRoutes.restore({
                    workspace: props.workspace.slug,
                    backup: target.id,
                }),
            ).url,
            { confirm: restoreConfirm.value },
        );
        if (!ok) {
            restoreError.value = firstError(
                data,
                trans('The restore could not start.'),
            );

            return;
        }
        restoreOpen.value = false;
        toast.success(
            trans('Restoring :name on :machine.', {
                name: target.label,
                machine: target.machine,
            }),
        );
        refresh();
    } finally {
        restoreBusy.value = false;
    }
}

const busy = computed(
    () =>
        props.history.some(
            (b) =>
                ['queued', 'running'].includes(b.state) ||
                ['queued', 'running'].includes(b.restore?.state ?? ''),
        ) || props.destinations.some((d) => d.status === 'setting_up'),
);

let timer: ReturnType<typeof setTimeout> | undefined;
const whenVisible = useWhenVisible();

function refresh(): void {
    router.reload({
        only: ['machines', 'destinations', 'history', 'summary'],
    });
}

function poll(): void {
    clearTimeout(timer);
    timer = setTimeout(
        () =>
            whenVisible(() =>
                router.reload({
                    only: ['machines', 'destinations', 'history', 'summary'],
                    onFinish: poll,
                }),
            ),
        busy.value ? 3000 : 15000,
    );
}

onMounted(poll);
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <Head :title="$t('Backups')" />

    <DashHeader :crumbs="[{ label: $t('Backups') }]" :guide="tabGuides[tab]">
        <template v-if="machines.length && canManage" #actions>
            <DashButton
                :icon="Plus"
                :label="$t('Add destination')"
                @click="addDestination()"
            />
            <DashButton
                variant="primary"
                :label="backUpLabel"
                :loading="runningAll"
                :disabled="!runTargets.length"
                @click="backUpAll"
            />
        </template>
    </DashHeader>

    <div
        v-if="!machines.length"
        class="flex min-h-full flex-col items-center justify-center gap-5 px-6 py-16 text-center"
    >
        <EmptyArt kind="drop" />
        <div class="flex max-w-sm flex-col gap-1">
            <h1 class="text-[15px]/6 font-medium text-fg-primary">
                {{ $t('Nothing to back up yet') }}
            </h1>
            <p class="text-[13px]/5 text-pretty text-fg-tertiary">
                {{
                    $t(
                        'Connect a machine first. Its apps, sites and databases can then be backed up every day.',
                    )
                }}
            </p>
        </div>
        <ConnectMachineButton />
    </div>

    <div v-else class="flex min-h-full flex-col">
        <DashTabs>
            <DashTab
                v-for="option in tabs"
                :key="option.value"
                :label="option.label"
                :icon="option.icon"
                :active="tab === option.value"
                @click="tab = option.value"
            />
        </DashTabs>

        <BackupsCards
            :summary="summary"
            :destinations="destinations"
            :storage="storage ?? []"
            :can-manage="canManage"
            @add-destination="addDestination"
            @open-destinations="tab = 'destinations'"
        />

        <template v-if="tab === 'machines'">
            <BackupsOff
                v-if="off.length && canManage"
                :machines="off"
                :destinations="destinations"
                @add-destination="addDestination()"
            />
            <div
                class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3 lg:flex-nowrap lg:py-0"
            >
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search machines')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <FilterPills
                    v-model="filter"
                    :label="$t('Show')"
                    :options="pills"
                />
                <DropdownMenu v-if="destinations.length">
                    <DropdownMenuTrigger as-child>
                        <ToolbarButton
                            icon="sliders"
                            :label="destinationLabel"
                            :active="destinationFilter !== null"
                        />
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="start" class="min-w-52 font-ui">
                        <DropdownMenuItem @select="destinationFilter = null">
                            <span class="flex-1">{{
                                $t('All destinations')
                            }}</span>
                            <Check
                                v-if="destinationFilter === null"
                                class="size-4"
                            />
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem
                            v-for="destination in destinations"
                            :key="destination.id"
                            @select="destinationFilter = destination.id"
                        >
                            <BrandLogo
                                v-if="destinationKind(destination).logo"
                                :name="destinationKind(destination).logo"
                                :size="14"
                            />
                            <FilledIcon
                                v-else
                                name="database-fill"
                                :size="14"
                                class="text-fg-muted"
                            />
                            <span class="flex-1 truncate">{{
                                destination.name
                            }}</span>
                            <Check
                                v-if="destinationFilter === destination.id"
                                class="size-4"
                            />
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
                <div class="flex-1 max-lg:hidden" />
                <template v-if="selected.length">
                    <span
                        class="text-[12.5px]/4 font-medium tracking-[-0.005em] whitespace-nowrap text-fg-secondary"
                        >{{
                            $t(':count selected', {
                                count: String(selected.length),
                            })
                        }}</span
                    >
                    <DashButton :label="$t('Clear')" @click="selected = []" />
                    <span
                        class="h-[18px] w-[0.5px] shrink-0 bg-edge-control max-lg:hidden"
                        aria-hidden="true"
                    />
                </template>
                <span
                    class="shrink-0 text-[12px]/4 whitespace-nowrap text-fg-muted"
                    >{{ coveredLine }}</span
                >
            </div>

            <BackupMachinesTable
                v-if="visibleMachines.length"
                v-model:selected="selected"
                class="border-t-[0.5px] border-edge"
                :machines="visibleMachines"
                :destinations="destinations"
                :can-manage="canManage"
                :saving="saving"
                :running="running"
                :keep-released="keepReleased"
                @save="saveMachine"
                @run="backUp"
                @restore="restoreService"
                @add-destination="addDestination()"
            />
            <EmptyNote
                v-else
                :title="$t('No machines match.')"
                clearable
                @clear="clearFilters"
            />
        </template>

        <template v-else-if="tab === 'destinations'">
            <div class="flex h-14 items-center gap-2 px-5">
                <p class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'Copies of your apps, sites and databases kept off the machine, in an S3 bucket or on another of your machines.',
                        )
                    }}
                </p>
                <GuideButton
                    to="/guides/backups#1-add-a-destination"
                    :label="$t('How to add one')"
                    folds
                />
            </div>
            <DestinationsTable
                v-if="destinations.length"
                class="border-t-[0.5px] border-edge"
                :destinations="destinations"
                :can-manage="canManage"
                @edit="editDestination"
                @remove="askRemove"
                @retry="retry"
            />
            <EmptyNote v-else :title="$t('No destinations yet.')">
                <DashButton
                    v-if="canManage"
                    :icon="Plus"
                    :label="$t('Add destination')"
                    @click="addDestination()"
                />
                <GuideButton
                    to="/guides/backups#1-add-a-destination"
                    :label="$t('What’s a destination?')"
                    size="md"
                />
            </EmptyNote>
        </template>

        <template v-else>
            <div class="flex h-14 items-center gap-2 px-5">
                <p class="text-[13px]/5 text-fg-tertiary">
                    {{ $t('The last 100 backups and restores.') }}
                </p>
                <GuideButton
                    to="/guides/backups#restoring-a-backup"
                    :label="$t('How restoring works')"
                    folds
                />
            </div>
            <HistoryTable
                v-if="history.length"
                class="border-t-[0.5px] border-edge"
                :history="history"
                :can-manage="canManage"
                @restore="restoreBackup"
            />
            <p
                v-else
                class="border-t-[0.5px] border-edge px-5 py-10 text-center text-[13px]/5 text-fg-muted"
            >
                {{
                    $t(
                        'No backups have run yet. Pick a destination for a machine, then press Back up now or wait for its schedule.',
                    )
                }}
            </p>
        </template>
    </div>

    <BackupDestinationDialog
        v-model:open="dialogOpen"
        :machines="dialogMachines"
        :off="off"
        :editing="editing"
        :initial-type="initialType"
        :storage="storage ?? []"
    />

    <Dialog v-model:open="restoreOpen">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>
                    {{
                        restoring?.undo
                            ? $t('Undo the restore of :serviceName?', {
                                  serviceName: String(restoring?.label),
                              })
                            : $t('Restore :serviceName?', {
                                  serviceName: String(restoring?.label),
                              })
                    }}
                </DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Its data on :name goes back to how it was :value. Anything written since is replaced. ServerOS takes a snapshot first, so you can undo this from the history.',
                            {
                                name: String(restoring?.machine ?? ''),
                                value: restoring
                                    ? when(restoring.createdAt, true)
                                    : '',
                            },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="restore">
                <div class="grid gap-2">
                    <label for="restore-confirm" class="text-[13px]/5">
                        {{ $t('Type') }}
                        <span class="font-ui-mono text-fg-primary">{{
                            restoring?.serviceName
                        }}</span>
                        {{ $t('to confirm.') }}
                    </label>
                    <Input
                        id="restore-confirm"
                        v-model="restoreConfirm"
                        autocomplete="off"
                        spellcheck="false"
                        class="font-ui-mono"
                    />
                </div>
                <InputError :message="restoreError ?? undefined" />
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="restoreOpen = false"
                    />
                    <DashButton
                        type="submit"
                        variant="danger"
                        :label="restoreBusy ? $t('Starting…') : $t('Restore')"
                        :loading="restoreBusy"
                        :disabled="
                            !restoreBusy &&
                            restoreConfirm !== restoring?.serviceName
                        "
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingRemove">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t('Remove :name?', { name: String(removing?.name ?? '') })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'Machines that send backups here stop until you pick another destination for them. Backups already there are left where they are.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form
                class="flex justify-end gap-2"
                @submit.prevent="removeDestination"
            >
                <DashButton
                    :label="$t('Cancel')"
                    @click="confirmingRemove = false"
                />
                <DashButton
                    type="submit"
                    variant="danger"
                    :label="$t('Remove destination')"
                    :loading="removeProcessing"
                />
            </form>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="confirmingDestinationKeep">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t('Keep fewer backups of :name?', {
                        name: String(pendingDestinationKeep?.machineName ?? ''),
                    })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            ':name keeps the last :count backups of each service at the destination from now on. After its next backup, the oldest ones beyond that are deleted for good, and this can’t be undone.',
                            {
                                name: String(
                                    pendingDestinationKeep?.machineName ?? '',
                                ),
                                count: String(
                                    pendingDestinationKeep?.count ?? '',
                                ),
                            },
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form
                class="flex justify-end gap-2"
                @submit.prevent="confirmDestinationKeep"
            >
                <DashButton
                    :label="$t('Cancel')"
                    @click="confirmingDestinationKeep = false"
                />
                <DashButton
                    type="submit"
                    variant="danger"
                    :label="$t('Delete older backups')"
                    :loading="keepProcessing"
                />
            </form>
        </DialogContent>
    </Dialog>
</template>
