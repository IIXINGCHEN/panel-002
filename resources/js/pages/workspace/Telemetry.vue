<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Ellipsis, Plus } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashCheckbox from '@/components/dash/DashCheckbox.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import EmptyNote from '@/components/dash/EmptyNote.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import MonitorTabs from '@/components/monitors/MonitorTabs.vue';
import { relative } from '@/components/monitors/monitors';
import CollectorDialog from '@/components/telemetry/CollectorDialog.vue';
import DestinationDialog from '@/components/telemetry/DestinationDialog.vue';
import type {
    SignalName,
    TelemetryDestination,
    TelemetryMachine,
} from '@/components/telemetry/telemetry';
import { signalName } from '@/components/telemetry/telemetry';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import AppButton from '@/components/workspace/AppButton.vue';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import monitorsRoutes from '@/routes/workspace/monitors';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    destinations: TelemetryDestination[];
    machines: TelemetryMachine[];
    tags: { id: number; name: string }[];
    canManage: boolean;
    canDeploy: boolean;
    panel: { shown: boolean; allowed: boolean };
    keeps: { days: number; percent: number; slowMs: number };
    limit: number;
}>();

const SIGNALS: SignalName[] = ['traces', 'metrics', 'logs'];

const now = ref(Date.now());
const dialogOpen = ref(false);
const editing = ref<TelemetryDestination | null>(null);
const removing = ref<TelemetryDestination | null>(null);
const testing = ref<number | null>(null);
const search = ref('');
const filter = ref<'all' | 'on' | 'off' | 'trouble'>('all');
const picked = ref<Record<number, boolean>>({});
const collecting = ref<TelemetryMachine[]>([]);
const collectorOpen = ref(false);
const stopping = ref<TelemetryMachine[]>([]);
const busy = ref(false);

const monitorsHref = computed(
    () => onWorkspace(monitorsRoutes.index(props.workspace.slug)).url,
);
const full = computed(() => props.destinations.length >= props.limit);

function trouble(machine: TelemetryMachine): boolean {
    return (
        machine.collector !== null &&
        (['failed', 'silent'].includes(machine.collector.state) ||
            machine.collector.failing.length > 0)
    );
}

const counts = computed(() => ({
    on: props.machines.filter((one) => one.collector).length,
    off: props.machines.filter((one) => !one.collector).length,
    trouble: props.machines.filter(trouble).length,
}));
const pills = computed(() =>
    (
        [
            {
                value: 'all',
                label: trans('All'),
                count: props.machines.length,
            },
            { value: 'on', label: trans('On'), count: counts.value.on },
            { value: 'off', label: trans('Off'), count: counts.value.off },
            {
                value: 'trouble',
                label: trans('Needs a look'),
                count: counts.value.trouble,
            },
        ] as const
    ).filter((pill) => pill.value === 'all' || pill.count > 0),
);
const shown = computed(() => {
    const needle = search.value.trim().toLowerCase();

    return props.machines.filter(
        (one) =>
            (filter.value === 'all' ||
                (filter.value === 'on' && one.collector !== null) ||
                (filter.value === 'off' && one.collector === null) ||
                (filter.value === 'trouble' && trouble(one))) &&
            one.name.toLowerCase().includes(needle),
    );
});
const selected = computed(() =>
    props.machines.filter((one) => picked.value[one.id]),
);
const pickable = computed(() => shown.value.filter((one) => one.docker));
const allPicked = computed({
    get: () =>
        pickable.value.length > 0 &&
        pickable.value.every((one) => picked.value[one.id]),
    set: (on: boolean) => {
        const next = { ...picked.value };
        for (const one of pickable.value) next[one.id] = on;
        picked.value = next;
    },
});
const somePicked = computed(
    () => selected.value.length > 0 && !allPicked.value,
);
/** Something was just switched on or off, so look again soon. */
const settling = computed(() =>
    props.machines.some((one) => one.collector?.state === 'installing'),
);

function signalTitle(
    destination: TelemetryDestination,
    signal: SignalName,
): string {
    const status = destination.signals[signal];
    if (status?.error) return status.error;
    if (!status?.at) return trans('Nothing sent yet');

    return trans(':signal last sent :time', {
        signal: signalName(signal),
        time: relative(status.at, now.value),
    });
}

function state(destination: TelemetryDestination): {
    status: DashStatus;
    label: string;
    detail: string | null;
} {
    if (destination.paused) {
        return { status: 'stopped', label: trans('Paused'), detail: null };
    }
    const sent = SIGNALS.flatMap((signal) => {
        const status = destination.signals[signal];

        return status ? [status] : [];
    });
    const error = sent.find((one) => one.error)?.error;
    if (error) {
        return { status: 'down', label: trans('Failing'), detail: error };
    }
    const last = sent
        .map((one) => one.at)
        .filter((at) => at !== null)
        .sort()
        .at(-1);

    return last
        ? {
              status: 'live',
              label: trans('Sending'),
              detail: relative(last, now.value),
          }
        : { status: 'deploying', label: trans('Waiting'), detail: null };
}

function from(destination: TelemetryDestination): string {
    if (destination.rules.length === 0) return trans('Every machine');

    return destination.rules.length > 2
        ? trans(':first and :count more', {
              first: destination.rules[0].label,
              count: String(destination.rules.length - 1),
          })
        : destination.rules.map((rule) => rule.label).join(', ');
}

function collectorBadge(machine: TelemetryMachine): {
    status: DashStatus;
    label: string;
} {
    if (!machine.collector) {
        return { status: 'stopped', label: trans('Off') };
    }

    return {
        on: { status: 'live' as const, label: trans('On') },
        installing: {
            status: 'deploying' as const,
            label: trans('Setting up'),
        },
        failed: { status: 'down' as const, label: trans('Failed') },
        silent: { status: 'pending' as const, label: trans('No word') },
        offline: { status: 'stopped' as const, label: trans('Offline') },
    }[machine.collector.state];
}

function collectorDetail(machine: TelemetryMachine): string {
    const collector = machine.collector;
    if (!machine.docker) return trans('Needs Docker');
    if (!collector) return '';
    if (collector.error) return collector.error;
    if (collector.state === 'silent') {
        return trans('The collector hasn’t reported in for 5 minutes.');
    }
    if (collector.failing.length) {
        return trans('Can’t reach :names', {
            names: collector.failing.join(', '),
        });
    }
    if (collector.state === 'installing') return '';

    return collector.traceAt
        ? trans('Last trace :time', {
              time: relative(collector.traceAt, now.value),
          })
        : trans('No traces yet');
}

function add(): void {
    editing.value = null;
    dialogOpen.value = true;
}

function edit(destination: TelemetryDestination): void {
    editing.value = destination;
    dialogOpen.value = true;
}

function test(destination: TelemetryDestination): void {
    router.post(
        workspacePath(`/monitors/telemetry/${destination.id}/test`),
        {},
        {
            preserveScroll: true,
            onStart: () => (testing.value = destination.id),
            onFinish: () => (testing.value = null),
        },
    );
}

function pause(destination: TelemetryDestination): void {
    router.patch(
        workspacePath(`/monitors/telemetry/${destination.id}/pause`),
        { paused: !destination.paused },
        { preserveScroll: true },
    );
}

function remove(): void {
    if (!removing.value) return;
    router.delete(workspacePath(`/monitors/telemetry/${removing.value.id}`), {
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => {
            busy.value = false;
            removing.value = null;
        },
    });
}

function collect(machines: TelemetryMachine[]): void {
    collecting.value = machines;
    collectorOpen.value = true;
}

function stop(): void {
    router.delete(workspacePath('/monitors/telemetry/machines'), {
        data: { machines: stopping.value.map((one) => one.id) },
        preserveScroll: true,
        onStart: () => (busy.value = true),
        onFinish: () => {
            busy.value = false;
            stopping.value = [];
            picked.value = {};
        },
    });
}

let beat = 0;
let tick: ReturnType<typeof setInterval> | undefined;

onMounted(() => {
    if (new URLSearchParams(window.location.search).has('new')) {
        if (props.canManage && !full.value) add();
    }
    tick = setInterval(() => {
        now.value = Date.now();
        beat++;
        if (
            document.visibilityState === 'visible' &&
            !dialogOpen.value &&
            !collectorOpen.value &&
            !busy.value &&
            (settling.value || beat % 4 === 0)
        ) {
            router.reload({ only: ['destinations', 'machines'] });
        }
    }, 5000);
});

onBeforeUnmount(() => clearInterval(tick));
</script>

<template>
    <Head :title="$t('Telemetry')" />

    <DashHeader
        :crumbs="[
            { label: $t('Monitors'), href: monitorsHref },
            { label: $t('Telemetry') },
        ]"
    >
        <template v-if="canManage" #actions>
            <DashButton
                variant="primary"
                :icon="Plus"
                :label="$t('New destination')"
                :disabled="full"
                :title="
                    full
                        ? $t('A workspace can send to :limit places', {
                              limit: String(limit),
                          })
                        : undefined
                "
                @click="add"
            />
        </template>
    </DashHeader>

    <div class="flex min-h-full flex-col pb-10">
        <MonitorTabs active="telemetry" />

        <section>
            <div class="flex flex-col gap-0.5 px-5 pt-4 pb-3">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <h2
                        class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                    >
                        {{ $t('Destinations') }}
                    </h2>
                    <GuideButton
                        to="/guides/traces#sending-to-your-own-service"
                        :label="$t('What’s a destination?')"
                    />
                </div>
                <p class="max-w-2xl text-[13px]/5 text-pretty text-fg-tertiary">
                    {{
                        $t(
                            'Send your machines’ and apps’ traces, metrics and logs to any service that takes OpenTelemetry.',
                        )
                    }}
                </p>
            </div>
            <DashTable
                v-if="destinations.length"
                class="border-t-[0.5px] border-edge-tabs"
            >
                <template #head>
                    <DashTh icon="plug" :width="330" first>{{
                        $t('Destination')
                    }}</DashTh>
                    <DashTh icon="activity-fill" :width="250">{{
                        $t('Status')
                    }}</DashTh>
                    <DashTh :drops="2" icon="layers-fill" :width="230">{{
                        $t('Sends')
                    }}</DashTh>
                    <DashTh :drops="1" icon="machines-fill" fill>{{
                        $t('From')
                    }}</DashTh>
                    <DashTh v-if="canManage" :width="56" />
                </template>
                <DashTr
                    v-for="destination in destinations"
                    :key="destination.id"
                    :clickable="canManage"
                    @click="canManage && edit(destination)"
                >
                    <DashTd first>
                        <BrandLogo
                            :name="`${destination.name} ${destination.endpoint}`"
                        />
                        <span
                            class="flex max-w-[290px] min-w-0 items-center gap-2"
                        >
                            <span
                                class="shrink-0 font-medium tracking-[-0.01em] text-fg-primary"
                                >{{ destination.name }}</span
                            >
                            <span
                                class="truncate font-ui-mono text-[11.5px]/4 text-fg-faint"
                                :title="destination.endpoint"
                                >{{
                                    destination.endpoint.replace(
                                        /^https?:\/\//,
                                        '',
                                    )
                                }}</span
                            >
                        </span>
                    </DashTd>
                    <DashTd>
                        <StatusBadge
                            :status="state(destination).status"
                            :label="state(destination).label"
                        />
                        <span
                            v-if="state(destination).detail"
                            class="max-w-[150px] truncate text-[12px]/4"
                            :class="
                                state(destination).status === 'down'
                                    ? 'text-status-down'
                                    : 'text-fg-tertiary'
                            "
                            :title="state(destination).detail ?? undefined"
                            >{{ state(destination).detail }}</span
                        >
                    </DashTd>
                    <DashTd>
                        <span class="flex items-center gap-3">
                            <span
                                v-for="signal in SIGNALS.filter(
                                    (one) => destination[one],
                                )"
                                :key="signal"
                                class="flex items-center gap-1.5"
                                :title="signalTitle(destination, signal)"
                            >
                                <span
                                    class="size-1.5 rounded-full"
                                    :class="
                                        destination.signals[signal]?.error
                                            ? 'bg-status-down'
                                            : destination.signals[signal]?.at
                                              ? 'bg-status-live'
                                              : 'bg-status-stopped'
                                    "
                                    aria-hidden="true"
                                />
                                {{ signalName(signal) }}
                            </span>
                        </span>
                    </DashTd>
                    <DashTd>
                        <span class="truncate">{{ from(destination) }}</span>
                        <span
                            v-if="destination.rules.length"
                            class="text-[12px]/4 text-fg-muted"
                            >{{
                                destination.machineCount === 1
                                    ? $t('1 machine')
                                    : $t(':count machines', {
                                          count: String(
                                              destination.machineCount,
                                          ),
                                      })
                            }}</span
                        >
                        <span
                            v-if="destination.panel"
                            class="text-[12px]/4 text-fg-muted"
                            >{{ $t('and this panel') }}</span
                        >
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
                                        :loading="testing === destination.id"
                                        :aria-label="
                                            $t('More actions for :name', {
                                                name: destination.name,
                                            })
                                        "
                                    />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent
                                    class="ds-modal min-w-44 font-ui"
                                    align="end"
                                >
                                    <DropdownMenuItem
                                        @select="edit(destination)"
                                        >{{ $t('Edit') }}</DropdownMenuItem
                                    >
                                    <DropdownMenuItem
                                        @select="test(destination)"
                                        >{{
                                            $t('Send a test')
                                        }}</DropdownMenuItem
                                    >
                                    <DropdownMenuItem
                                        @select="pause(destination)"
                                        >{{
                                            destination.paused
                                                ? $t('Resume')
                                                : $t('Pause')
                                        }}</DropdownMenuItem
                                    >
                                    <DropdownMenuSeparator />
                                    <DropdownMenuItem
                                        variant="destructive"
                                        class="text-status-down!"
                                        @select="removing = destination"
                                        >{{ $t('Remove') }}</DropdownMenuItem
                                    >
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </span>
                    </DashTd>
                </DashTr>
            </DashTable>
            <div
                v-else
                class="mx-5 flex flex-wrap items-center justify-between gap-3 rounded-[10px] border-[0.5px] border-edge-tray bg-surface-tray px-4 py-3.5"
            >
                <span class="text-[13px]/5 text-fg-tertiary">{{
                    canManage
                        ? $t(
                              'Nothing is sent anywhere. Paste an OTLP address and its key to start.',
                          )
                        : $t('Nothing is sent anywhere.')
                }}</span>
                <DashButton
                    v-if="canManage"
                    size="sm"
                    :label="$t('Add a destination')"
                    @click="add"
                />
            </div>
        </section>

        <section>
            <div class="flex flex-col gap-0.5 px-5 pt-8 pb-1">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
                    <h2
                        class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                    >
                        {{ $t('App traces') }}
                    </h2>
                    <GuideButton
                        to="/guides/traces"
                        :label="$t('What’s a trace?')"
                    />
                </div>
                <p class="max-w-2xl text-[13px]/5 text-pretty text-fg-tertiary">
                    {{
                        $t(
                            'Turn this on for a machine to trace the apps on it. See them under Traces, and at your destinations.',
                        )
                    }}
                </p>
            </div>
            <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
                <SearchWell
                    v-model="search"
                    :placeholder="$t('Search machines')"
                    :width="300"
                    class="max-sm:w-full!"
                />
                <FilterPills
                    v-model="filter"
                    :label="$t('Status')"
                    :options="[...pills]"
                />
                <span class="min-w-0 flex-1" />
                <template v-if="selected.length && canDeploy">
                    <span class="text-[12px]/4 text-fg-muted">{{
                        $t(':count selected', {
                            count: String(selected.length),
                        })
                    }}</span>
                    <DashButton
                        v-if="selected.some((one) => one.collector)"
                        size="sm"
                        :label="$t('Turn off')"
                        @click="
                            stopping = selected.filter((one) => one.collector)
                        "
                    />
                    <DashButton
                        size="sm"
                        :label="
                            selected.every((one) => one.collector)
                                ? $t('Change')
                                : $t('Turn on')
                        "
                        @click="collect(selected)"
                    />
                </template>
            </div>
            <DashTable class="border-t-[0.5px] border-edge-tabs">
                <template #head>
                    <DashTh icon="machines-fill" :width="300" first>
                        <template v-if="canDeploy" #lead>
                            <DashCheckbox
                                v-model="allPicked"
                                :indeterminate="somePicked"
                                :label="$t('Select all')"
                            />
                        </template>
                        {{ $t('Machine') }}
                    </DashTh>
                    <DashTh icon="activity-fill" :width="140">{{
                        $t('Status')
                    }}</DashTh>
                    <DashTh icon="layers-fill" :width="220">{{
                        $t('Apps traced')
                    }}</DashTh>
                    <DashTh :drops="3" icon="info-fill" fill>{{
                        $t('Details')
                    }}</DashTh>
                    <DashTh v-if="canDeploy" :width="110" />
                </template>
                <DashTr
                    v-for="machine in shown"
                    :key="machine.id"
                    :selected="picked[machine.id]"
                >
                    <DashTd first>
                        <template v-if="canDeploy" #lead>
                            <DashCheckbox
                                v-if="machine.docker"
                                v-model="picked[machine.id]"
                                :label="
                                    $t('Select :name', { name: machine.name })
                                "
                            />
                            <span v-else class="w-4 shrink-0" />
                        </template>
                        <BrandLogo :name="machine.provider" />
                        <span
                            class="max-w-[220px] truncate font-medium tracking-[-0.01em] text-fg-primary"
                            >{{ machine.name }}</span
                        >
                    </DashTd>
                    <DashTd
                        ><StatusBadge v-bind="collectorBadge(machine)"
                    /></DashTd>
                    <DashTd>
                        <span
                            v-if="machine.collector"
                            class="text-fg-tertiary"
                            >{{
                                machine.collector.tracer
                                    ? $t('All of them')
                                    : $t('Only with OpenTelemetry')
                            }}</span
                        >
                        <span v-else class="font-medium text-fg-faint">–</span>
                    </DashTd>
                    <DashTd>
                        <span
                            class="max-w-[330px] truncate text-[12px]/4"
                            :class="
                                trouble(machine)
                                    ? 'text-status-down'
                                    : 'text-fg-tertiary'
                            "
                            :title="collectorDetail(machine)"
                            >{{ collectorDetail(machine) }}</span
                        >
                    </DashTd>
                    <DashTd
                        v-if="canDeploy"
                        class="border-r-0! max-sm:ml-auto max-sm:self-end sm:[&>div]:justify-end"
                    >
                        <DashButton
                            v-if="!machine.collector"
                            size="sm"
                            :label="$t('Turn on')"
                            :disabled="!machine.docker || !machine.online"
                            @click="collect([machine])"
                        />
                        <DropdownMenu v-else>
                            <DropdownMenuTrigger as-child>
                                <DashButton
                                    size="sm"
                                    :icon="Ellipsis"
                                    :aria-label="
                                        $t('More actions for :name', {
                                            name: machine.name,
                                        })
                                    "
                                />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent
                                class="ds-modal min-w-44 font-ui"
                                align="end"
                            >
                                <DropdownMenuItem
                                    @select="collect([machine])"
                                    >{{ $t('Change') }}</DropdownMenuItem
                                >
                                <DropdownMenuSeparator />
                                <DropdownMenuItem
                                    variant="destructive"
                                    class="text-status-down!"
                                    @select="stopping = [machine]"
                                    >{{ $t('Turn off') }}</DropdownMenuItem
                                >
                            </DropdownMenuContent>
                        </DropdownMenu>
                    </DashTd>
                </DashTr>
            </DashTable>
            <EmptyNote
                v-if="shown.length === 0"
                :title="
                    machines.length
                        ? $t('No machines match.')
                        : $t('Connect a machine first.')
                "
                :clearable="machines.length > 0"
                @clear="
                    search = '';
                    filter = 'all';
                "
            />
        </section>
    </div>

    <DestinationDialog
        v-model:open="dialogOpen"
        :destination="editing"
        :machines="machines"
        :tags="tags"
        :panel="panel.shown && panel.allowed"
    />
    <CollectorDialog
        v-model:open="collectorOpen"
        :machines="collecting"
        @done="picked = {}"
    />

    <Dialog
        :open="removing !== null || stopping.length > 0"
        @update:open="
            (is) => {
                if (!is) {
                    removing = null;
                    stopping = [];
                }
            }
        "
    >
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-md"
        >
            <div class="flex flex-col gap-1 p-5">
                <DialogTitle class="text-base/6 font-semibold">{{
                    removing
                        ? $t('Stop sending to :name?', { name: removing.name })
                        : stopping.length === 1
                          ? $t('Turn off app traces on :name?', {
                                name: stopping[0].name,
                            })
                          : $t('Turn off app traces on :count machines?', {
                                count: String(stopping.length),
                            })
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                    >{{
                        removing
                            ? $t(
                                  'Its key is deleted here. What it already has stays there.',
                              )
                            : $t(
                                  'The collector is removed. Your apps keep running, and stop trying to send traces from their next deploy.',
                              )
                    }}</DialogDescription
                >
            </div>
            <div
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
            >
                <AppButton
                    size="sm"
                    variant="quiet"
                    @click="
                        removing = null;
                        stopping = [];
                    "
                    >{{ $t('Cancel') }}</AppButton
                >
                <AppButton
                    size="sm"
                    variant="danger"
                    :disabled="busy"
                    @click="removing ? remove() : stop()"
                    >{{ removing ? $t('Remove') : $t('Turn off') }}</AppButton
                >
            </div>
        </DialogContent>
    </Dialog>
</template>
