<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { Head, router, usePage } from '@inertiajs/vue3';
import { Check, Plus } from '@lucide/vue';
import {
    computed,
    defineAsyncComponent,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import TablePagination from '@/components/dash/TablePagination.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTh from '@/components/dash/DashTh.vue';
import EmptyArt from '@/components/dash/EmptyArt.vue';
import SearchWell from '@/components/dash/SearchWell.vue';
import ToolbarButton from '@/components/dash/ToolbarButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { buildingServices } from '@/components/machines/buildingServices';
import type { DeployJob } from '@/components/machines/buildingServices';
import {
    serviceSortOptions,
    statusTabs,
} from '@/components/machines/serviceFilters';
import type {
    ServiceSortKey,
    StatusFilter,
    WorkspaceService,
} from '@/components/machines/serviceFilters';
import {
    lowestPort,
    nextSort,
    sortRows,
    statusRank,
} from '@/components/machines/serviceSort';
import type { SortState } from '@/components/machines/serviceSort';
import { isManaged, passes } from '@/components/machines/serviceFormat';
import type { ServiceGroup } from '@/components/machines/ServicesTable.vue';
import ServiceListBuildingRow from '@/components/services/ServiceListBuildingRow.vue';
import ServiceListGroupRow from '@/components/services/ServiceListGroupRow.vue';
import type { StackAction } from '@/components/services/ServiceListGroupRow.vue';
import ServiceListRow from '@/components/services/ServiceListRow.vue';
import {
    displayName,
    imageLabel,
    memoryOf,
} from '@/components/services/serviceList';
import type { AdoptJob, ListMachine } from '@/components/services/serviceList';
import StatusTab from '@/components/services/StatusTab.vue';
import type { StatusTabIcon } from '@/components/services/StatusTab.vue';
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
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import ConnectMachineButton from '@/components/workspace/ConnectMachineButton.vue';
import type { ServiceTemplate } from '@/components/workspace/DeployServiceDialog.vue';
import TickBox from '@/components/workspace/TickBox.vue';
import { usePagination } from '@/composables/usePagination';
import { useWhenVisible } from '@/composables/useWhenVisible';
import { describe, errorMessage, jobReason } from '@/lib/errors';
import { toast } from '@/lib/toast';
import IconTip from '@/components/workspace/IconTip.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import machinesRoutes from '@/routes/workspace/machines';
import type { Workspace, WorkspaceAccess } from '@/types';

const loadDeployDialog = () =>
    import('@/components/workspace/DeployServiceDialog.vue');
const DeployServiceDialog = defineAsyncComponent(loadDeployDialog);

const props = defineProps<{
    workspace: Workspace;
    services: WorkspaceService[];
    groups: (ServiceGroup & { machineId: number })[];
    machines: ListMachine[];
    templates: ServiceTemplate[];
    deployEnabled: boolean;
    deploys: (DeployJob & { machineId: number })[];
    adopts: AdoptJob[];
}>();

const page = usePage<{ workspaceAccess: WorkspaceAccess | null }>();
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const machineById = computed(
    () => new Map(props.machines.map((machine) => [machine.id, machine])),
);

function isOnline(machine: ListMachine): boolean {
    return ['online', 'degraded'].includes(machine.connection);
}

const deployTargets = computed(() =>
    canManage.value && props.deployEnabled
        ? props.machines.filter(isOnline)
        : [],
);

// Why Deploy service is off, so hovering it says what to do instead of nothing.
const deployBlocked = computed<{ label: string; hint: string } | null>(() => {
    if (deployTargets.value.length) return null;
    if (!canManage.value) {
        return {
            label: trans('Your role can’t deploy here'),
            hint: trans('Ask an owner or admin of the workspace.'),
        };
    }
    if (!props.deployEnabled) {
        return {
            label: trans('Deploying isn’t set up on this panel yet'),
            hint: trans('The panel needs its daemon gateway to send commands.'),
        };
    }
    const machines = props.machines;

    return {
        label: trans('Deploying needs a machine that is online'),
        hint:
            machines.length === 1
                ? trans(':name is offline', { name: machines[0].name })
                : trans(':count are offline', {
                      count: String(machines.length),
                  }),
    };
});

const waitingForScan = computed(() => props.machines.some((m) => !m.scanned));

const aboutOpen = ref(false);
const deployOpen = ref(false);
const deployMachine = ref<number | null>(null);

function deployTo(id: number): void {
    deployMachine.value = id;
    deployOpen.value = true;
}

const filter = ref<StatusFilter>('all');
const search = ref('');
const sort = ref<SortState>({ key: 'cpu', dir: 'desc' });
const machineFilter = ref<number | null>(null);
const grouping = ref<'groups' | 'none'>('groups');
const searchWell =
    useTemplateRef<InstanceType<typeof SearchWell>>('searchWell');

const showHidden = ref(false);
const hiddenCount = computed(
    () => props.services.filter((service) => service.hidden).length,
);

watch(hiddenCount, (count) => {
    if (count === 0) showHidden.value = false;
});

const shown = computed(() =>
    showHidden.value
        ? props.services
        : props.services.filter((service) => !service.hidden),
);

const tabIcons: Record<StatusFilter, StatusTabIcon> = {
    all: 'layers-fill',
    managed: 'managed-fill',
    running: 'running-fill',
    stopped: 'activity-fill',
    problems: 'info-fill',
};

const tabs = computed(() => statusTabs(shown.value));

const sortLabel = computed(
    () =>
        serviceSortOptions.find((o) => o.value === sort.value.key)?.label ?? '',
);

/** Picking a column from the Sort menu starts it in its natural direction. */
function chooseSort(key: ServiceSortKey): void {
    const option = serviceSortOptions.find((o) => o.value === key);
    sort.value = { key, dir: option?.dir ?? 'asc' };
}

/** Clicking a column header sorts by it, or flips the direction when it already is. */
function toggleSort(key: ServiceSortKey): void {
    sort.value = nextSort(sort.value, key);
}

/** The Sort menu's Ascending/Descending item: the opposite direction for the same column. */
function flipSort(): void {
    sort.value = {
        key: sort.value.key,
        dir: sort.value.dir === 'asc' ? 'desc' : 'asc',
    };
}

function sortDirOf(key: ServiceSortKey): 'asc' | 'desc' | null {
    return sort.value.key === key ? sort.value.dir : null;
}

const machineOptions = computed(() =>
    props.machines.filter((m) =>
        props.services.some((s) => s.machine.id === m.id),
    ),
);

const filterLabel = computed(
    () =>
        props.machines.find((m) => m.id === machineFilter.value)?.name ??
        trans('Filter'),
);

const groupingLabels = computed(() => ({
    groups: trans('Groups'),
    none: trans('No groups'),
}));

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

const needle = computed(() => search.value.trim().toLowerCase());

/** A service's value for the sorted column, as its row shows it; null is an empty cell, sorted last. */
function sortValueOf(
    service: WorkspaceService,
    key: ServiceSortKey,
    now: number,
): number | string | null {
    const machine = machineById.value.get(service.machine.id);
    const offline = machine?.connection === 'offline';
    switch (key) {
        case 'name':
            return displayName(service).toLocaleLowerCase();
        case 'status':
            return offline ? null : statusRank(service.status);
        case 'cpu':
            return offline ? null : (service.stat?.cpu ?? null);
        case 'memory':
            return offline ? null : (service.stat?.memUsed ?? null);
        case 'uptime':
            return offline || !service.stat?.startedAt
                ? null
                : Math.max(0, now - service.stat.startedAt);
        case 'ports':
            return lowestPort(service.ports);
    }
}

/** A group's or stack's value for the sorted column: its members' aggregate, as its row shows it. */
function groupSortValueOf(
    entry: GroupEntry,
    key: ServiceSortKey,
    now: number,
): number | string | null {
    const machine = machineById.value.get(entry.machineId);
    const offline = machine?.connection === 'offline';
    const stats = entry.services.map((service) => service.stat);
    switch (key) {
        case 'name':
            return entry.name.toLocaleLowerCase();
        case 'status':
            return offline || entry.services.length === 0
                ? null
                : Math.min(
                      ...entry.services.map((service) =>
                          statusRank(service.status),
                      ),
                  );
        case 'cpu': {
            if (offline) return null;
            // Summed raw, not rounded (cpuOf rounds for display): a 10.4%
            // group must not sort below a 10.2% service.
            const values = stats
                .map((stat) => stat?.cpu)
                .filter((value): value is number => typeof value === 'number');
            return values.length
                ? values.reduce((sum, value) => sum + value, 0)
                : null;
        }
        case 'memory':
            return offline
                ? null
                : (memoryOf(stats, machine?.memoryBytes ?? null)?.used ?? null);
        case 'uptime': {
            // Same rule as a machine's Services tab: uptime from the newest start.
            const starts = entry.services
                .map((service) => service.stat?.startedAt)
                .filter((value): value is number => typeof value === 'number');
            return offline || starts.length === 0
                ? null
                : Math.max(0, now - Math.max(...starts));
        }
        case 'ports':
            return lowestPort(
                entry.services.flatMap((service) => service.ports),
            );
    }
}

const visible = computed(() => {
    const now = Date.now() / 1000;
    const filtered = shown.value
        .filter((s) => passes(s, filter.value))
        .filter(
            (s) =>
                machineFilter.value === null ||
                s.machine.id === machineFilter.value,
        )
        .filter(
            (s) =>
                !needle.value ||
                [
                    displayName(s),
                    s.name,
                    s.manager,
                    s.kind,
                    imageLabel(s.details?.image) ?? '',
                    s.ports.join(' '),
                    s.machine.name,
                ]
                    .join(' ')
                    .toLowerCase()
                    .includes(needle.value),
        );

    return sortRows(
        filtered,
        (service) => sortValueOf(service, sort.value.key, now),
        (service) => displayName(service),
        sort.value,
    );
});

const building = computed(() =>
    props.machines
        .filter(
            (m) => machineFilter.value === null || m.id === machineFilter.value,
        )
        .flatMap((machine) =>
            buildingServices(
                props.deploys.filter((job) => job.machineId === machine.id),
                props.services.filter((s) => s.machine.id === machine.id),
                machine.scannedAt,
            ).map((entry) => ({ ...entry, machine })),
        )
        .filter(
            (entry) =>
                !needle.value ||
                `${entry.name} ${entry.machine.name}`
                    .toLowerCase()
                    .includes(needle.value),
        ),
);

function openDeployLog(machineId: number, jobId: string): void {
    router.visit(
        onWorkspace(
            machinesRoutes.show(
                { workspace: props.workspace.slug, machine: machineId },
                { query: { job: jobId } },
            ),
        ).url,
    );
}

type GroupEntry = {
    id: string;
    kind: 'group' | 'stack';
    name: string;
    iconUrl: string | null;
    machineId: number;
    services: WorkspaceService[];
};

type Row =
    | { type: 'service'; id: string; service: WorkspaceService }
    | ({ type: 'group' } & GroupEntry);

const rows = computed<Row[]>(() => {
    if (grouping.value === 'none') {
        return visible.value.map((service) => ({
            type: 'service' as const,
            id: `${service.machine.id}:${service.key}`,
            service,
        }));
    }

    const now = Date.now() / 1000;
    const owner = new Map<WorkspaceService, string>();
    const groups = new Map<string, GroupEntry>();

    for (const group of props.groups) {
        const id = `${group.machineId}:g:${group.id}`;
        const inside = visible.value.filter(
            (s) =>
                s.machine.id === group.machineId &&
                !owner.has(s) &&
                (group.services.includes(s.key) ||
                    (!!s.app && group.services.includes(`app:${s.app}`))),
        );
        inside.forEach((s) => owner.set(s, id));
        if (inside.length) {
            groups.set(id, {
                id,
                kind: 'group',
                name: group.name,
                iconUrl: group.iconUrl ?? null,
                machineId: group.machineId,
                services: inside,
            });
        }
    }

    const stacks = new Map<string, WorkspaceService[]>();
    for (const s of visible.value) {
        const project = s.details?.compose_project;
        if (!project || owner.has(s)) continue;
        const id = `${s.machine.id}:s:${project}`;
        stacks.set(id, [...(stacks.get(id) ?? []), s]);
    }
    for (const [id, inside] of stacks) {
        if (inside.length < 2) continue;
        inside.forEach((s) => owner.set(s, id));
        groups.set(id, {
            id,
            kind: 'stack',
            name: String(inside[0].details?.compose_project).replace(
                /^serveros-/,
                '',
            ),
            iconUrl: null,
            machineId: inside[0].machine.id,
            services: inside,
        });
    }

    // Sort the rows the same way as the services: groups by their aggregate,
    // and the services inside a group by the same column.
    const sortable: (Row & { sortKey: string })[] = [];
    const placed = new Set<string>();
    for (const service of visible.value) {
        const id = owner.get(service);
        if (id === undefined) {
            sortable.push({
                type: 'service',
                id: `${service.machine.id}:${service.key}`,
                service,
                sortKey: displayName(service),
            });
        } else if (!placed.has(id)) {
            placed.add(id);
            const entry = groups.get(id)!;
            sortable.push({
                type: 'group',
                ...entry,
                services: sortRows(
                    entry.services,
                    (member) => sortValueOf(member, sort.value.key, now),
                    (member) => displayName(member),
                    sort.value,
                ),
                sortKey: entry.name,
            });
        }
    }

    return sortRows(
        sortable,
        (row) =>
            row.type === 'group'
                ? groupSortValueOf(row, sort.value.key, now)
                : sortValueOf(row.service, sort.value.key, now),
        (row) => row.sortKey,
        sort.value,
    ).map(({ sortKey: _sortKey, ...row }) => row as Row);
});

// A group is one row here, so a page never splits one.
const {
    page: tablePage,
    pageSize,
    pages,
    paged: pagedRows,
    total: rowCount,
} = usePagination(rows, 'services', [
    search,
    filter,
    sort,
    machineFilter,
    grouping,
]);

const closedKey = 'serveros:services:closed-groups';

function readClosed(): Set<string> {
    try {
        return new Set(JSON.parse(localStorage.getItem(closedKey) ?? '[]'));
    } catch {
        return new Set();
    }
}

const closed = ref<Set<string>>(
    typeof window === 'undefined' ? new Set() : readClosed(),
);

watch(closed, (value) => {
    try {
        localStorage.setItem(closedKey, JSON.stringify([...value]));
    } catch {}
});

function isOpen(id: string): boolean {
    return !closed.value.has(id) || needle.value !== '';
}

function toggle(id: string): void {
    const next = new Set(closed.value);
    if (!next.delete(id)) next.add(id);
    closed.value = next;
}

function serviceArgs(service: WorkspaceService) {
    return {
        workspace: props.workspace.slug,
        machine: service.machine.id,
        service: service.app ? `app:${service.app}` : service.key,
    };
}

function serviceUrl(service: WorkspaceService): string {
    return onWorkspace(machinesRoutes.services.show(serviceArgs(service))).url;
}

function open(service: WorkspaceService, event: MouseEvent): void {
    if (event.metaKey || event.ctrlKey) {
        window.open(serviceUrl(service), '_blank');

        return;
    }
    router.visit(serviceUrl(service));
}

const reloadOnly = ['services', 'groups', 'machines', 'deploys', 'adopts'];
const updatedAt = ref(Date.now());
const now = ref(Date.now());
const updatedLabel = computed(() => {
    const seconds = Math.max(
        0,
        Math.round((now.value - updatedAt.value) / 1000),
    );

    return trans('Live · updated :ago ago', {
        ago: seconds < 60 ? `${seconds}s` : `${Math.round(seconds / 60)}m`,
    });
});

function refresh(): void {
    router.reload({
        only: reloadOnly,
        onSuccess: () => (updatedAt.value = Date.now()),
    });
}

function setHidden(service: WorkspaceService, hidden: boolean): void {
    const name = displayName(service);
    router.put(
        onWorkspace(
            machinesRoutes.services.hide({
                workspace: props.workspace.slug,
                machine: service.machine.id,
            }),
        ).url,
        { services: [service.key], hidden },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                toast.success(
                    hidden
                        ? trans(
                              ':displayName is hidden from the lists. It still runs as before.',
                              { displayName: name },
                          )
                        : trans(':displayName shows in the lists again.', {
                              displayName: name,
                          }),
                ),
        },
    );
}

/* A Compose stack's menu: start, stop or restart all of it, or remove it. */
async function postAction(
    service: WorkspaceService,
    body: Record<string, unknown>,
): Promise<{ ok: boolean; status: number; body: unknown }> {
    const response = await fetch(
        onWorkspace(
            machinesRoutes.services.action({
                workspace: props.workspace.slug,
                machine: service.machine.id,
                service: service.key,
            }),
        ).url,
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN':
                    document.querySelector<HTMLMetaElement>(
                        'meta[name="csrf-token"]',
                    )?.content ?? '',
            },
            body: JSON.stringify(body),
        },
    );

    return {
        ok: response.ok,
        status: response.status,
        body: await response.json().catch(() => ({})),
    };
}

function stackServices(row: GroupEntry): WorkspaceService[] {
    const project = row.services[0]?.details?.compose_project;
    if (!project) return row.services;

    return props.services.filter(
        (s) =>
            s.machine.id === row.machineId &&
            s.details?.compose_project === project,
    );
}

const stackBusy = ref<string | null>(null);
const removingStack = ref<GroupEntry | null>(null);
const stackConfirm = ref('');
const stackData = ref(false);
const stackDataSure = ref(false);
const stackError = ref<string | null>(null);
const stackRemoveBusy = ref(false);
const removeStackOpen = computed({
    get: () => removingStack.value !== null,
    set: (open: boolean) => {
        if (!open) removingStack.value = null;
    },
});
const stackAdopted = computed(
    () =>
        removingStack.value !== null &&
        stackServices(removingStack.value).some((s) => s.origin !== 'created'),
);

async function stackAction(
    row: GroupEntry,
    action: StackAction,
): Promise<void> {
    if (action === 'remove') {
        removingStack.value = row;
        stackConfirm.value = '';
        stackData.value = false;
        stackDataSure.value = false;
        stackError.value = null;

        return;
    }
    if (stackBusy.value !== null) return;
    const managed = stackServices(row).filter(isManaged);
    if (!managed.length) {
        toast.error(
            trans('Adopt these services first so ServerOS can control them.'),
        );

        return;
    }

    stackBusy.value = row.id;
    const results = await Promise.all(
        managed.map((service) => postAction(service, { action })),
    );
    stackBusy.value = null;

    const failed = results.find((result) => !result.ok);
    if (failed) toast.error(describe(failed.status, failed.body));
    if (results.some((result) => result.ok)) {
        const verbs = {
            start: 'Starting :name…',
            stop: 'Stopping :name…',
            restart: 'Restarting :name…',
        };
        toast.success(trans(verbs[action], { name: row.name }));
        refresh();
    }
}

async function removeStack(): Promise<void> {
    const row = removingStack.value;
    if (!row || stackRemoveBusy.value) return;
    if (stackConfirm.value.trim() !== row.name) {
        stackError.value = trans('Type the stack’s name to confirm.');

        return;
    }

    const services = stackServices(row);
    const created = services.filter((s) => s.origin === 'created');
    // Removing one container ServerOS made takes its whole Compose project.
    const targets = [
        ...created.slice(0, 1),
        ...services.filter((s) => s.origin !== 'created'),
    ];

    stackRemoveBusy.value = true;
    stackError.value = null;
    const results = await Promise.all(
        targets.map((service) =>
            postAction(service, {
                action: 'remove',
                confirm: service.name,
                delete_data: stackData.value,
                delete_adopted_volumes:
                    service.origin !== 'created' &&
                    stackData.value &&
                    stackDataSure.value,
            }),
        ),
    );
    stackRemoveBusy.value = false;

    const failed = results.find((result) => !result.ok);
    if (failed && !results.some((result) => result.ok)) {
        stackError.value = describe(failed.status, failed.body);

        return;
    }
    if (failed) toast.error(describe(failed.status, failed.body));
    removingStack.value = null;
    toast.success(trans('Removing :name.', { name: row.name }));
    refresh();
}

watch(stackData, (on) => {
    if (!on) stackDataSure.value = false;
});

type PendingAdopt = { jobId: string; toast: string | number; name: string };
const pendingAdopts = ref<Record<string, PendingAdopt>>({});
const sending = ref<string | null>(null);
const moving = ['queued', 'accepted', 'running'];

function adoptKey(machineId: number, key: string): string {
    return `${machineId}:${key}`;
}

function isAdopting(service: WorkspaceService): boolean {
    const key = adoptKey(service.machine.id, service.key);

    return (
        sending.value === key ||
        key in pendingAdopts.value ||
        props.adopts.some(
            (job) =>
                job.machineId === service.machine.id &&
                job.service === service.key &&
                moving.includes(job.state),
        )
    );
}

async function adopt(service: WorkspaceService): Promise<void> {
    const key = adoptKey(service.machine.id, service.key);
    if (isAdopting(service)) return;
    const name = displayName(service);
    sending.value = key;

    try {
        const response = await fetch(
            onWorkspace(
                machinesRoutes.services.action({
                    workspace: props.workspace.slug,
                    machine: service.machine.id,
                    service: service.key,
                }),
            ).url,
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN':
                        document.querySelector<HTMLMetaElement>(
                            'meta[name="csrf-token"]',
                        )?.content ?? '',
                },
                body: JSON.stringify({ action: 'adopt' }),
            },
        );
        const body = await response.json().catch(() => ({}));

        if (!response.ok) {
            toast.error(describe(response.status, body));

            return;
        }

        pendingAdopts.value = {
            ...pendingAdopts.value,
            [key]: {
                jobId: String(body.jobId ?? ''),
                toast: toast.loading(
                    trans(':verb :name…', {
                        verb: trans('Adopting'),
                        name,
                    }),
                ),
                name,
            },
        };
        refresh();
        poll();
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        sending.value = null;
    }
}

watch(
    () => props.adopts,
    (jobs) => {
        const next = { ...pendingAdopts.value };
        for (const [key, pending] of Object.entries(next)) {
            const job = jobs.find((j) => j.id === pending.jobId);
            if (!job || moving.includes(job.state)) continue;

            if (job.state === 'succeeded') {
                toast.success(
                    trans(':verb :name.', {
                        verb: trans('Adopted'),
                        name: pending.name,
                    }),
                    { id: pending.toast },
                );
            } else {
                toast.error(
                    jobReason(
                        job.error,
                        trans('Couldn’t :action :displayName.', {
                            action: trans('adopt'),
                            displayName: pending.name,
                        }),
                    ),
                    { id: pending.toast },
                );
            }
            delete next[key];
        }
        pendingAdopts.value = next;
    },
);

let timer: ReturnType<typeof setTimeout> | undefined;
let clock: ReturnType<typeof setInterval> | undefined;
const whenVisible = useWhenVisible();

function poll(): void {
    clearTimeout(timer);
    const busy =
        waitingForScan.value ||
        Object.keys(pendingAdopts.value).length > 0 ||
        props.adopts.some((job) => moving.includes(job.state)) ||
        building.value.some((entry) => entry.state !== 'failed');
    timer = setTimeout(
        () =>
            whenVisible(() =>
                router.reload({
                    only: reloadOnly,
                    onSuccess: () => (updatedAt.value = Date.now()),
                    onFinish: poll,
                }),
            ),
        busy ? 5000 : 15000,
    );
}

onMounted(() => {
    window.addEventListener('keydown', onKeydown);
    poll();
    clock = setInterval(() => (now.value = Date.now()), 1000);
    void loadDeployDialog();
});

onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    clearTimeout(timer);
    clearInterval(clock);
});
</script>

<template>
    <Head :title="$t('Services')" />

    <DashHeader :crumbs="[{ label: $t('Services') }]">
        <template v-if="machines.length" #actions>
            <DropdownMenu v-if="deployTargets.length > 1">
                <DropdownMenuTrigger as-child>
                    <DashButton
                        variant="primary"
                        :icon="Plus"
                        :label="$t('Deploy service')"
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-48 font-ui"
                    align="end"
                >
                    <DropdownMenuLabel
                        class="text-[11.5px]/4 font-medium text-fg-muted"
                    >
                        {{ $t('Deploy to') }}
                    </DropdownMenuLabel>
                    <DropdownMenuItem
                        v-for="machine in deployTargets"
                        :key="machine.id"
                        @select="deployTo(machine.id)"
                    >
                        <span class="truncate">{{ machine.name }}</span>
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>
            <IconTip
                v-else-if="deployBlocked"
                :label="deployBlocked.label"
                :hint="deployBlocked.hint"
                align="end"
            >
                <span
                    tabindex="0"
                    class="inline-flex cursor-not-allowed rounded-[8px] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                    :aria-label="`${$t('Deploy service')}: ${deployBlocked.label}`"
                >
                    <DashButton
                        variant="primary"
                        :icon="Plus"
                        :label="$t('Deploy service')"
                        class="pointer-events-none"
                        disabled
                        tabindex="-1"
                    />
                </span>
            </IconTip>
            <DashButton
                v-else
                variant="primary"
                :icon="Plus"
                :label="$t('Deploy service')"
                @click="deployTargets[0] && deployTo(deployTargets[0].id)"
            />
        </template>
    </DashHeader>

    <div
        v-if="machines.length === 0"
        class="flex min-h-full flex-col items-center justify-center px-6 py-16 text-center"
    >
        <EmptyArt kind="drop" />
        <h2
            class="mt-6 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
        >
            {{ $t('No services yet') }}
        </h2>
        <p class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary">
            {{
                $t(
                    'Connect a machine and everything already running on it shows up here: apps, sites, databases, workers.',
                )
            }}
            <button
                type="button"
                class="cursor-pointer font-medium text-dash-blue hover:underline hover:underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                @click="aboutOpen = true"
            >
                {{ $t('Learn more') }}
            </button>
        </p>
        <ConnectMachineButton class="mt-5" />
    </div>

    <div
        v-else-if="services.length === 0 && building.length === 0"
        class="flex min-h-full flex-col items-center justify-center px-6 py-16 text-center"
    >
        <EmptyArt kind="drop" />
        <h2
            class="mt-6 text-[15px]/6 font-medium tracking-[-0.01em] text-fg-primary"
        >
            {{
                waitingForScan
                    ? $t('Looking for services')
                    : $t('Nothing running yet')
            }}
        </h2>
        <p class="mt-1 max-w-sm text-[13px]/5 text-pretty text-fg-tertiary">
            {{
                waitingForScan
                    ? $t(
                          'The daemon is scanning for what already runs. Services appear here as soon as it reports back.',
                      )
                    : $t(
                          'Deploy an app, a site or a database from the library, and it shows up here.',
                      )
            }}
            <button
                type="button"
                class="cursor-pointer font-medium text-dash-blue hover:underline hover:underline-offset-4 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                @click="aboutOpen = true"
            >
                {{ $t('Learn more') }}
            </button>
        </p>
        <DashButton
            v-if="!waitingForScan && deployTargets.length"
            variant="primary"
            class="mt-5"
            :icon="Plus"
            :label="$t('Deploy service')"
            @click="deployTo(deployTargets[0].id)"
        />
    </div>

    <template v-else>
        <nav
            class="flex h-11 shrink-0 [scrollbar-width:none] items-center gap-0.5 overflow-x-auto border-b-[0.5px] border-edge-tabs pl-3.5 [&::-webkit-scrollbar]:hidden"
            :aria-label="$t('Filter by status')"
        >
            <StatusTab
                v-for="tab in tabs"
                :key="tab.value"
                :label="tab.label"
                :icon="tabIcons[tab.value]"
                :count="tab.count"
                :active="filter === tab.value"
                @click="filter = tab.value"
            />
        </nav>

        <div class="flex min-h-14 flex-wrap items-center gap-2 px-5 py-3">
            <SearchWell
                ref="searchWell"
                v-model="search"
                :placeholder="$t('Search services')"
                :width="260"
                shortcut="/"
                class="max-sm:w-full!"
            />

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <ToolbarButton
                        icon="filter-fill"
                        :label="filterLabel"
                        :active="machineFilter !== null"
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal max-h-[60svh] min-w-48 overflow-y-auto font-ui"
                    align="start"
                >
                    <DropdownMenuLabel
                        class="text-[11.5px]/4 font-medium text-fg-muted"
                    >
                        {{ $t('Machine') }}
                    </DropdownMenuLabel>
                    <DropdownMenuItem @select="machineFilter = null">
                        {{ $t('All machines') }}
                        <Check
                            v-if="machineFilter === null"
                            class="ml-auto size-3.5"
                        />
                    </DropdownMenuItem>
                    <DropdownMenuSeparator v-if="machineOptions.length" />
                    <DropdownMenuItem
                        v-for="option in machineOptions"
                        :key="option.id"
                        @select="machineFilter = option.id"
                    >
                        <span class="truncate">{{ option.name }}</span>
                        <Check
                            v-if="machineFilter === option.id"
                            class="ml-auto size-3.5"
                        />
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <ToolbarButton
                        icon="folder-fill"
                        :label="groupingLabels[grouping]"
                        :active="grouping !== 'groups'"
                    />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-52 font-ui"
                    align="start"
                >
                    <DropdownMenuLabel
                        class="text-[11.5px]/4 font-medium text-fg-muted"
                    >
                        {{ $t('Group by') }}
                    </DropdownMenuLabel>
                    <DropdownMenuItem @select="grouping = 'groups'">
                        {{ $t('Groups and Compose stacks') }}
                        <Check
                            v-if="grouping === 'groups'"
                            class="ml-auto size-3.5"
                        />
                    </DropdownMenuItem>
                    <DropdownMenuItem @select="grouping = 'none'">
                        {{ $t('No groups') }}
                        <Check
                            v-if="grouping === 'none'"
                            class="ml-auto size-3.5"
                        />
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuLabel
                        class="max-w-60 text-[11.5px]/4 font-normal text-fg-muted"
                    >
                        {{
                            $t(
                                'Make groups on a machine’s page. Compose stacks group themselves.',
                            )
                        }}
                    </DropdownMenuLabel>
                </DropdownMenuContent>
            </DropdownMenu>

            <DropdownMenu>
                <DropdownMenuTrigger as-child>
                    <ToolbarButton icon="sort-fill" :label="sortLabel" />
                </DropdownMenuTrigger>
                <DropdownMenuContent
                    class="ds-modal min-w-40 font-ui"
                    align="start"
                >
                    <DropdownMenuLabel
                        class="text-[11.5px]/4 font-medium text-fg-muted"
                    >
                        {{ $t('Sort by') }}
                    </DropdownMenuLabel>
                    <DropdownMenuItem
                        v-for="option in serviceSortOptions"
                        :key="option.value"
                        @select="chooseSort(option.value)"
                    >
                        {{ option.label }}
                        <Check
                            v-if="sort.key === option.value"
                            class="ml-auto size-3.5"
                        />
                    </DropdownMenuItem>
                    <DropdownMenuSeparator />
                    <DropdownMenuItem @select="flipSort()">
                        {{
                            sort.dir === 'asc'
                                ? $t('Descending')
                                : $t('Ascending')
                        }}
                    </DropdownMenuItem>
                </DropdownMenuContent>
            </DropdownMenu>

            <ToolbarButton
                class="pl-3! disabled:cursor-default disabled:hover:text-fg-secondary"
                :active="showHidden"
                :aria-pressed="showHidden"
                :disabled="hiddenCount === 0"
                :title="
                    hiddenCount === 0
                        ? $t('Nothing is hidden. Hide a service from its menu.')
                        : undefined
                "
                @click="showHidden = !showHidden"
            >
                {{ showHidden ? $t('Leave out hidden') : $t('Show hidden') }}
                <span class="text-fg-faint tabular-nums dark:text-[#6b6b6b]">{{
                    hiddenCount
                }}</span>
            </ToolbarButton>

            <span class="grow" />
            <span
                class="flex items-center gap-2 text-[12px]/4 whitespace-nowrap text-fg-muted max-md:hidden"
            >
                <span
                    class="size-1.5 rounded-full bg-status-live"
                    aria-hidden="true"
                />
                {{ updatedLabel }}
            </span>
        </div>

        <DashTable>
            <template #head>
                <DashTh
                    first
                    fill
                    sortable
                    :sort-dir="sortDirOf('name')"
                    @sort="toggleSort('name')"
                >
                    <template #lead>
                        <FilledIcon
                            name="layers-fill"
                            class="-mr-1 text-fg-muted"
                        />
                    </template>
                    {{ $t('Service') }}
                </DashTh>
                <DashTh
                    icon="monitors-fill"
                    :width="168"
                    sortable
                    :sort-dir="sortDirOf('status')"
                    @sort="toggleSort('status')"
                >
                    {{ $t('Status') }}
                </DashTh>
                <DashTh icon="machines-fill" :width="124">{{
                    $t('Machine')
                }}</DashTh>
                <DashTh
                    icon="monitors-fill"
                    :width="112"
                    sortable
                    :sort-dir="sortDirOf('cpu')"
                    @sort="toggleSort('cpu')"
                >
                    {{ $t('CPU') }}
                </DashTh>
                <DashTh
                    icon="package-fill"
                    :width="150"
                    sortable
                    :sort-dir="sortDirOf('memory')"
                    @sort="toggleSort('memory')"
                >
                    {{ $t('Memory') }}
                </DashTh>
                <DashTh
                    icon="globe-fill"
                    :width="128"
                    sortable
                    :sort-dir="sortDirOf('ports')"
                    @sort="toggleSort('ports')"
                >
                    {{ $t('Ports') }}
                </DashTh>
                <DashTh :width="92" class="border-r-0!">
                    <span class="sr-only">{{ $t('Actions') }}</span>
                </DashTh>
            </template>

            <ServiceListBuildingRow
                v-for="entry in building"
                :key="`building-${entry.jobId}`"
                :entry="entry"
                :machine-name="entry.machine.name"
                @open="openDeployLog(entry.machine.id, entry.jobId)"
            />

            <template v-for="row in pagedRows" :key="row.id">
                <ServiceListRow
                    v-if="row.type === 'service'"
                    :service="row.service"
                    :machine="machineById.get(row.service.machine.id)"
                    :href="serviceUrl(row.service)"
                    :can-manage="canManage"
                    :adopting="isAdopting(row.service)"
                    @open="open(row.service, $event)"
                    @adopt="adopt(row.service)"
                    @hide="setHidden(row.service, $event)"
                />
                <template v-else>
                    <ServiceListGroupRow
                        :name="row.name"
                        :kind="row.kind"
                        :icon-url="row.iconUrl"
                        :services="row.services"
                        :machine="machineById.get(row.machineId)"
                        :open="isOpen(row.id)"
                        :can-manage="canManage"
                        @toggle="toggle(row.id)"
                        @action="stackAction(row, $event)"
                    />
                    <template v-if="isOpen(row.id)">
                        <ServiceListRow
                            v-for="(service, index) in row.services"
                            :key="service.key"
                            :service="service"
                            :machine="machineById.get(service.machine.id)"
                            :href="serviceUrl(service)"
                            :guide="
                                index === row.services.length - 1
                                    ? 'last'
                                    : 'middle'
                            "
                            :can-manage="canManage"
                            :adopting="isAdopting(service)"
                            @open="open(service, $event)"
                            @adopt="adopt(service)"
                            @hide="setHidden(service, $event)"
                        />
                    </template>
                </template>
            </template>
        </DashTable>
        <TablePagination
            v-model:page="tablePage"
            v-model:page-size="pageSize"
            :total="rowCount"
            :pages="pages"
        />

        <p
            v-if="visible.length === 0 && building.length === 0"
            class="px-5 py-10 text-center text-[13px]/5 text-fg-muted"
        >
            {{ $t('No services match these filters.') }}
        </p>
    </template>

    <Dialog v-model:open="aboutOpen">
        <DialogContent
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{ $t('About services') }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'A service is anything running on a machine: an app, a site, a database, a worker, a cache.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>
            <ul
                class="flex list-disc flex-col gap-2.5 pl-4 text-[13px]/5 text-fg-secondary marker:text-fg-faint"
            >
                <li>
                    <span class="font-medium text-fg-primary">{{
                        $t('Found for you.')
                    }}</span>
                    {{
                        ' ' +
                        $t(
                            'The daemon scans each machine for containers, systemd units and processes, every hour and after every deploy. Nothing you already run needs moving.',
                        )
                    }}
                </li>
                <li>
                    <span class="font-medium text-fg-primary">{{
                        $t('Adopt to control.')
                    }}</span>
                    {{
                        ' ' +
                        $t(
                            'Services you deploy here are managed from the start. Adopt one you set up yourself to start, stop, restart, read its logs and open a console.',
                        )
                    }}
                </li>
                <li>
                    <span class="font-medium text-fg-primary">{{
                        $t('Deploy from the library.')
                    }}</span>
                    {{
                        ' ' +
                        $t(
                            'Pick an app, a site or a database, choose a machine, and it shows up here once it starts.',
                        )
                    }}
                </li>
                <li>
                    <span class="font-medium text-fg-primary">{{
                        $t('Group them on a machine.')
                    }}</span>
                    {{
                        ' ' +
                        $t(
                            "On a machine's page, put services in groups. Compose stacks group themselves.",
                        )
                    }}
                </li>
            </ul>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="removeStackOpen">
        <DialogContent
            v-if="removingStack"
            class="workspace-panel ds-modal font-ui text-foreground sm:max-w-md"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t('Remove :name?', { name: removingStack.name })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        stackAdopted
                            ? $t(
                                  'Each of its :count containers stops and is deleted. Volumes are kept unless you choose otherwise, and folders they use on the machine are never touched.',
                                  {
                                      count: String(
                                          stackServices(removingStack).length,
                                      ),
                                  },
                              )
                            : $t(
                                  'The whole Compose stack stops and its containers are deleted. Data in volumes is kept unless you choose otherwise.',
                              )
                    }}
                </DialogDescription>
            </DialogHeader>
            <form class="flex flex-col gap-4" @submit.prevent="removeStack">
                <div class="grid gap-2">
                    <label for="remove-stack-confirm" class="text-[13px]/5">
                        {{ $t('Type') }}
                        <span class="font-ui-mono text-fg-primary">{{
                            removingStack.name
                        }}</span>
                        {{ $t('to confirm.') }}
                    </label>
                    <Input
                        id="remove-stack-confirm"
                        v-model="stackConfirm"
                        autocomplete="off"
                        spellcheck="false"
                        class="font-ui-mono"
                    />
                </div>
                <label
                    class="flex cursor-pointer items-start gap-2.5 text-[13px]/5 text-fg-secondary select-none"
                >
                    <TickBox v-model="stackData" class="mt-0.5" />
                    <span>{{
                        $t(
                            'Also delete its data (volumes). This can’t be undone.',
                        )
                    }}</span>
                </label>
                <label
                    v-if="stackData && stackAdopted"
                    class="flex cursor-pointer items-start gap-2.5 text-[13px]/5 text-fg-secondary select-none"
                >
                    <TickBox v-model="stackDataSure" class="mt-0.5" />
                    <span>{{
                        $t(
                            'ServerOS didn’t create these. Delete their Docker volumes anyway.',
                        )
                    }}</span>
                </label>
                <p v-if="stackError" class="text-[13px]/5 text-status-down">
                    {{ stackError }}
                </p>
                <div class="flex justify-end gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        @click="removingStack = null"
                    />
                    <DashButton
                        type="submit"
                        variant="danger"
                        :label="
                            stackRemoveBusy ? $t('Removing…') : $t('Remove')
                        "
                        :disabled="
                            stackRemoveBusy ||
                            stackConfirm.trim() !== removingStack.name ||
                            (stackData && stackAdopted && !stackDataSure)
                        "
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>

    <DeployServiceDialog
        v-if="deployMachine !== null"
        v-model:open="deployOpen"
        :templates="templates"
        :machine-id="deployMachine"
        @deployed="refresh"
    />
</template>
