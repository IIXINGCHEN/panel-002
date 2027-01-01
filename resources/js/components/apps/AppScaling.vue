<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import AppElasticNodes from '@/components/apps/AppElasticNodes.vue';
import type { ElasticProps } from '@/components/apps/AppElasticNodes.vue';
import AppLoadBalancer from '@/components/apps/AppLoadBalancer.vue';
import type { LoadBalancerProps } from '@/components/apps/AppLoadBalancer.vue';
import { fieldErrors, sendJson } from '@/components/apps/appTypes';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import SettingsRow from '@/components/machines/settings/SettingsRow.vue';
import SelectMenu from '@/components/ui/select/SelectMenu.vue';
import type { SelectMenuOption } from '@/components/ui/select/SelectMenu.vue';
import { usePageUnder } from '@/composables/usePageWidth';
import { describe, errorMessage } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import appsRoutes from '@/routes/workspace/apps';

type Mode = 'off' | 'manual' | 'auto';

type ScalingEvent = {
    id: number;
    action: 'up' | 'down' | 'manual' | 'hold' | 'refused';
    from: number;
    to: number;
    reason: string;
    cpu: number | null;
    repeats: number;
    jobId: string | null;
    jobState: string | null;
    jobError: string | null;
    by: string | null;
    at: string | null;
    lastAt: string | null;
};

type Scaling = {
    setting: {
        mode: Mode;
        replicas: number;
        min: number;
        max: number;
        cpuTarget: number;
        memoryTarget: number | null;
        rpsTarget: number | null;
        p95TargetMs: number | null;
        upCooldownSecs: number;
        downCooldownSecs: number;
        maxStep: number;
        coordinatedRollout: boolean;
        sharedStorage: boolean;
        composeService: string | null;
        nodes: number[];
    };
    running: number;
    seen: number;
    unavailable: string | null;
    pending: { id: string; replicas: number | null; state: string } | null;
    fits: number | null;
    perCopyMb: number;
    cpu: number | null;
    memory: number | null;
    rps: number | null;
    p95: number | null;
    hasVolumes: boolean;
    readOnlyVolumes: boolean;
    isCompose: boolean;
    canScaleCompose: boolean;
    composeServices: string[];
    loadBalancer?: LoadBalancerProps;
    elastic?: ElasticProps;
    max: number;
    events: ScalingEvent[];
    here: number;
    changing: boolean;
    // Sent only once copies can run on other machines.
    inProject?: boolean;
    nodes?: {
        id: number;
        name: string;
        usable: boolean;
        reason: string | null;
        copies: number;
        state: string | null;
        error: string | null;
    }[];
};

const props = defineProps<{
    service: string;
    workspaceSlug: string;
    machineId: number;
    machineName: string;
    canManage: boolean;
    online: boolean;
}>();

const emit = defineEmits<{ log: [jobId: string, title: string] }>();

const narrow = usePageUnder('sm');

// The autoscaler's defaults (Autoscaler::UP_COOLDOWN, DOWN_COOLDOWN and
// AppScaling::DEFAULT_STEP).
const UP_COOLDOWN = 60;
const DOWN_COOLDOWN = 600;
const MAX_STEP = 4;

const optional = (value: number | ''): number | null =>
    value === '' || Number.isNaN(value) ? null : value;

// Whether any trigger or timing past the defaults is set.
const tuned = (s: Scaling['setting']): boolean =>
    s.memoryTarget !== null ||
    s.rpsTarget !== null ||
    s.p95TargetMs !== null ||
    s.upCooldownSecs !== UP_COOLDOWN ||
    s.downCooldownSecs !== DOWN_COOLDOWN ||
    s.maxStep !== MAX_STEP;

const args = computed(() => ({
    workspace: props.workspaceSlug,
    machine: props.machineId,
    service: props.service,
}));

// Declared before the watches that read them.
const state = ref<Scaling | null>(null);
const loadError = ref<string | null>(null);
const mode = ref<Mode>('off');
const replicas = ref(2);
const min = ref(1);
const max = ref(4);
const cpuTarget = ref(70);
// Blank ('') is off: what an emptied number field gives.
const memoryTarget = ref<number | ''>('');
const rpsTarget = ref<number | ''>('');
const p95TargetMs = ref<number | ''>('');
const upCooldownSecs = ref(UP_COOLDOWN);
const downCooldownSecs = ref(DOWN_COOLDOWN);
const maxStep = ref(MAX_STEP);
const coordinatedRollout = ref(false);
const sharedStorage = ref(false);
const composeService = ref('');
const moreOpen = ref(false);
const nodes = ref<number[]>([]);
const saving = ref(false);
const errors = ref<Record<string, string>>({});
let timer: ReturnType<typeof setTimeout> | undefined;
// Gone once the tab closes, so nothing schedules another load.
let active = true;
// Counts saves, so a load that started before one is thrown away.
let saves = 0;

function fill(next: Scaling): void {
    state.value = next;
    mode.value = next.setting.mode;
    replicas.value =
        next.setting.mode === 'manual'
            ? next.setting.replicas
            : Math.max(2, next.running);
    min.value = next.setting.min;
    max.value = next.setting.max;
    cpuTarget.value = next.setting.cpuTarget;
    memoryTarget.value = next.setting.memoryTarget ?? '';
    rpsTarget.value = next.setting.rpsTarget ?? '';
    p95TargetMs.value = next.setting.p95TargetMs ?? '';
    upCooldownSecs.value = next.setting.upCooldownSecs;
    downCooldownSecs.value = next.setting.downCooldownSecs;
    maxStep.value = next.setting.maxStep;
    coordinatedRollout.value = next.setting.coordinatedRollout;
    sharedStorage.value = next.setting.sharedStorage;
    composeService.value = next.setting.composeService ?? '';
    // Open when something in it is set, so nothing set is hidden.
    if (tuned(next.setting)) moreOpen.value = true;
    nodes.value = [...next.setting.nodes];
}

async function load(refill = false): Promise<void> {
    const savesBefore = saves;
    try {
        const answer = await sendJson(
            onWorkspace(appsRoutes.scaling.show(args.value)).url,
            'GET',
        );
        if (!answer.ok) {
            loadError.value = describe(answer.status, answer.body);

            return;
        }
        if (saves !== savesBefore || !active) return;
        loadError.value = null;
        const next = answer.body as unknown as Scaling;
        // A form nobody has touched follows what's saved.
        if (refill || !state.value || !dirty.value) fill(next);
        else state.value = next;
    } catch (cause) {
        loadError.value = errorMessage(cause);
    } finally {
        schedule();
    }
}

// Every few seconds while a change is being made, every half minute
// otherwise, for the autoscaler's decisions.
function schedule(): void {
    clearTimeout(timer);
    if (!active) return;
    timer = setTimeout(() => load(), state.value?.pending ? 3000 : 30000);
}

onMounted(() => load(true));
onBeforeUnmount(() => {
    active = false;
    clearTimeout(timer);
});
watch(args, () => load(true));

const modes = computed(() => [
    { value: 'off' as Mode, label: trans('Off') },
    { value: 'manual' as Mode, label: trans('By hand') },
    { value: 'auto' as Mode, label: trans('Automatic') },
]);

const sameNodes = (a: number[], b: number[]) =>
    a.length === b.length &&
    [...a].sort().every((id, i) => id === [...b].sort()[i]);

// Which of the optional rows show, for the form as it is now.
const showCompose = computed(
    () =>
        !!state.value?.isCompose &&
        state.value.canScaleCompose &&
        mode.value !== 'off',
);
const showSharedStorage = computed(
    () =>
        !!state.value?.hasVolumes &&
        !state.value.readOnlyVolumes &&
        mode.value !== 'off',
);
const showRollout = computed(
    () => mode.value !== 'off' && nodes.value.length > 0,
);

const dirty = computed(() => {
    const s = state.value?.setting;
    if (!s) return false;
    if (mode.value !== s.mode) return true;
    if (mode.value === 'off') return false;
    if (state.value?.nodes && !sameNodes(nodes.value, s.nodes)) return true;
    if (showRollout.value && coordinatedRollout.value !== s.coordinatedRollout)
        return true;
    if (showSharedStorage.value && sharedStorage.value !== s.sharedStorage)
        return true;
    if (
        showCompose.value &&
        (composeService.value.trim() || null) !== s.composeService
    )
        return true;
    if (mode.value === 'manual') return replicas.value !== s.replicas;

    return (
        min.value !== s.min ||
        max.value !== s.max ||
        cpuTarget.value !== s.cpuTarget ||
        optional(memoryTarget.value) !== s.memoryTarget ||
        optional(rpsTarget.value) !== s.rpsTarget ||
        optional(p95TargetMs.value) !== s.p95TargetMs ||
        upCooldownSecs.value !== s.upCooldownSecs ||
        downCooldownSecs.value !== s.downCooldownSecs ||
        maxStep.value !== s.maxStep
    );
});

// The app can't be scaled as saved, but the form is fixing what stops it:
// a Compose service picked, or its volumes marked as shared storage. The
// panel checks again on save and says if something else still stops it.
const fixing = computed(() => {
    const s = state.value?.setting;
    if (!s) return false;
    const picked = composeService.value.trim();

    return (
        (showCompose.value && !!picked && picked !== s.composeService) ||
        (showSharedStorage.value && sharedStorage.value && !s.sharedStorage)
    );
});

const blocked = computed(
    () => !!state.value?.unavailable && mode.value !== 'off' && !fixing.value,
);

const composeOptions = computed<SelectMenuOption<string>[]>(() =>
    (state.value?.composeServices ?? []).map((name) => ({
        value: name,
        label: name,
    })),
);

async function save(): Promise<void> {
    if (!state.value || saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        const body: Record<string, unknown> = { mode: mode.value };
        if (mode.value !== 'off' && state.value?.nodes)
            body.nodes = nodes.value;
        if (mode.value !== 'off') {
            body.coordinated_rollout = showRollout.value
                ? coordinatedRollout.value
                : false;
            if (showSharedStorage.value)
                body.shared_storage = sharedStorage.value;
            if (showCompose.value)
                body.compose_service = composeService.value.trim() || null;
        }
        if (mode.value === 'manual') body.replicas = replicas.value;
        if (mode.value === 'auto') {
            body.min = min.value;
            body.max = max.value;
            body.cpu_target = cpuTarget.value;
            body.memory_target = optional(memoryTarget.value);
            body.rps_target = optional(rpsTarget.value);
            body.p95_target_ms = optional(p95TargetMs.value);
            body.up_cooldown_secs = upCooldownSecs.value;
            body.down_cooldown_secs = downCooldownSecs.value;
            body.max_step = maxStep.value;
        }
        const answer = await sendJson(
            onWorkspace(appsRoutes.scaling.update(args.value)).url,
            'PUT',
            body,
        );
        if (answer.ok) {
            saves++;
            loadError.value = null;
            fill(answer.body as unknown as Scaling);
            toast.success(
                answer.body.jobId
                    ? trans('Changing how many copies :app runs.', {
                          app: props.service,
                      })
                    : trans('Saved.'),
            );
            schedule();

            return;
        }
        if (answer.status === 422) {
            errors.value = fieldErrors(answer.body);

            return;
        }
        toast.error(describe(answer.status, answer.body));
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        saving.value = false;
    }
}

// The load balancer saved or synced: it answers with the whole tab.
function balancerUpdated(body: Record<string, unknown>): void {
    saves++;
    loadError.value = null;
    const next = body as unknown as Scaling;
    if (!dirty.value) fill(next);
    else state.value = next;
    schedule();
}

const showBalancer = computed(
    () =>
        !!state.value?.loadBalancer &&
        (state.value.setting.mode !== 'off' ||
            state.value.loadBalancer.state !== 'idle'),
);

const showElastic = computed(
    () =>
        !!state.value?.elastic &&
        (state.value.setting.mode !== 'off' ||
            state.value.elastic.setting.enabled ||
            state.value.elastic.nodes.length > 0),
);

function copies(n: number): string {
    return n === 1
        ? trans('1 copy')
        : trans(':count copies', { count: String(n) });
}

const summary = computed(() => {
    const s = state.value;
    if (!s) return null;
    const elsewhere = (s.nodes ?? []).filter((n) => n.copies > 0);
    // Whole sentences, so each language can order its words.
    const where = (count: number, machine: string): string =>
        count === 1
            ? trans('1 copy runs on :machine.', { machine })
            : trans(':count copies run on :machine.', {
                  count: String(count),
                  machine,
              });
    const parts = elsewhere.length
        ? [
              trans(':app runs as :copies on :count machines.', {
                  app: props.service,
                  copies: copies(s.running),
                  count: String(elsewhere.length + 1),
              }),
              where(s.here, props.machineName),
              ...elsewhere.map((n) => where(n.copies, n.name)),
          ]
        : [
              trans(':app runs as :copies on :machine.', {
                  app: props.service,
                  copies: copies(s.running),
                  machine: props.machineName,
              }),
          ];
    if (s.cpu !== null && s.memory !== null)
        parts.push(
            trans('Each uses :cpu% of its CPU and :memory% of its memory.', {
                cpu: String(s.cpu),
                memory: String(s.memory),
            }),
        );
    else if (s.cpu !== null)
        parts.push(
            trans('Each uses :cpu% of its CPU.', { cpu: String(s.cpu) }),
        );
    else if (s.memory !== null)
        parts.push(
            trans('Each uses :memory% of its memory.', {
                memory: String(s.memory),
            }),
        );
    if (s.rps !== null)
        parts.push(
            trans('Each serves about :rps requests a second.', {
                rps: String(
                    s.rps < 10
                        ? Math.round(s.rps * 10) / 10
                        : Math.round(s.rps),
                ),
            }),
        );
    if (s.p95 !== null)
        parts.push(
            trans('95% of requests finish within :ms ms.', {
                ms: String(Math.round(s.p95)),
            }),
        );
    if (s.fits !== null)
        parts.push(
            s.fits === 0
                ? trans('There’s no memory for another copy.')
                : trans('Memory for :count more, at about :mb MB each.', {
                      count: String(s.fits),
                      mb: String(s.perCopyMb),
                  }),
        );

    return parts.join(' ');
});

function eventStatus(event: ScalingEvent): {
    status: DashStatus;
    label: string;
} {
    if (event.jobState === 'queued' || event.jobState === 'running')
        return { status: 'deploying', label: trans('Changing') };
    if (event.jobState && event.jobState !== 'succeeded')
        return { status: 'down', label: trans('Failed') };
    switch (event.action) {
        case 'up':
            return { status: 'live', label: trans('Scaled up') };
        case 'down':
            return { status: 'live', label: trans('Scaled down') };
        case 'manual':
            return { status: 'live', label: trans('Changed') };
        case 'refused':
            return { status: 'down', label: trans('Can’t scale') };
        default:
            return { status: 'pending', label: trans('Held steady') };
    }
}
</script>

<template>
    <DashTray icon="layers-fill" :title="$t('Copies')">
        <div class="flex flex-col px-[18px] pt-1 pb-1">
            <p
                v-if="summary"
                class="border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px] text-fg-secondary"
            >
                {{ summary }}
            </p>
            <p
                v-if="loadError"
                class="py-3 text-[12.5px]/[18px] text-status-down"
            >
                {{ loadError }}
            </p>
            <template v-else-if="state">
                <SettingsRow
                    :label="$t('Scaling')"
                    :hint="
                        mode === 'off'
                            ? $t('One copy of the app runs, as usual.')
                            : mode === 'manual'
                              ? $t(
                                    'Runs as many copies as you set. The proxy shares requests between them.',
                                )
                              : $t(
                                    'Adds copies when usage is high and takes them away, one at a time, after the scale-down wait.',
                                )
                    "
                    :error="errors.scaling"
                    :stack="narrow"
                >
                    <FilterPills
                        v-model="mode"
                        :options="modes"
                        :label="$t('Scaling')"
                        :inert="saving || !canManage || undefined"
                        :class="{ 'opacity-60': saving || !canManage }"
                    />
                </SettingsRow>

                <p
                    v-if="blocked"
                    class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-secondary"
                >
                    {{ state.unavailable }}
                </p>

                <SettingsRow
                    v-if="showCompose"
                    :label="$t('Service to scale')"
                    :hint="
                        $t(
                            'The stateless web or API service in the Compose stack that runs as copies.',
                        )
                    "
                    label-for="app-scaling-compose"
                    :error="errors.compose_service"
                    :stack="narrow"
                >
                    <SelectMenu
                        v-if="composeOptions.length"
                        id="app-scaling-compose"
                        v-model="composeService"
                        :options="composeOptions"
                        :placeholder="$t('Pick a service')"
                        :disabled="!canManage || saving"
                        class="h-[30px] w-[200px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                    />
                    <div v-else class="dash-field w-[200px]">
                        <input
                            id="app-scaling-compose"
                            v-model="composeService"
                            type="text"
                            maxlength="63"
                            placeholder="web"
                            class="font-ui-mono text-[12.5px]"
                            spellcheck="false"
                            autocomplete="off"
                            :disabled="!canManage || saving"
                        />
                    </div>
                </SettingsRow>

                <p
                    v-if="
                        state.hasVolumes &&
                        state.readOnlyVolumes &&
                        mode !== 'off'
                    "
                    class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-muted"
                >
                    {{
                        $t(
                            'Its volumes are all read-only, so copies can share them safely.',
                        )
                    }}
                </p>
                <SettingsRow
                    v-else-if="showSharedStorage"
                    :label="$t('Volumes')"
                    :hint="
                        $t(
                            'Only when every copy reaches the same storage, like NFS.',
                        )
                    "
                    :error="errors.shared_storage"
                    :stack="true"
                >
                    <label
                        class="flex items-center gap-2 text-[12.5px]/[18px] text-fg-primary"
                    >
                        <input
                            v-model="sharedStorage"
                            type="checkbox"
                            :disabled="!canManage || saving"
                        />
                        {{
                            $t(
                                'Volumes use shared external storage across machines',
                            )
                        }}
                    </label>
                </SettingsRow>

                <SettingsRow
                    v-if="mode === 'manual'"
                    :label="$t('Copies')"
                    :hint="
                        $t('Between 1 and :max.', { max: String(state.max) })
                    "
                    label-for="app-scaling-replicas"
                    :error="errors.replicas"
                    :stack="narrow"
                >
                    <div class="dash-field w-[96px]">
                        <input
                            id="app-scaling-replicas"
                            v-model.number="replicas"
                            type="number"
                            min="1"
                            :max="state.max"
                            class="font-ui-mono text-[12.5px]"
                            :disabled="!canManage || saving || blocked"
                        />
                    </div>
                </SettingsRow>

                <SettingsRow
                    v-if="mode !== 'off' && state.nodes"
                    :label="$t('Other machines')"
                    :hint="
                        !state.inProject
                            ? $t(
                                  'Copies on other machines share a project’s private network. Add the app to a project to use them.',
                              )
                            : state.nodes.length
                              ? $t(
                                    'Copies can also run on these machines of its project, which :machine’s proxy reaches over the private network. Its own machine keeps the domain.',
                                    { machine: machineName },
                                )
                              : $t(
                                    'The project has no other machine whose private network is up.',
                                )
                    "
                    :error="errors.nodes"
                    :stack="true"
                >
                    <div
                        v-if="state.nodes.length"
                        class="flex flex-col gap-1.5"
                    >
                        <p class="text-[12px]/[17px] text-fg-muted">
                            {{
                                $t(
                                    'Copies don’t share files saved on their machine or sessions kept in memory. Keep uploads in object storage and sessions in a database or Redis.',
                                )
                            }}
                        </p>
                        <label
                            v-for="node in state.nodes"
                            :key="node.id"
                            class="flex items-center gap-2 text-[12.5px]/[18px] text-fg-primary"
                        >
                            <input
                                v-model="nodes"
                                type="checkbox"
                                :value="node.id"
                                :disabled="
                                    !canManage ||
                                    saving ||
                                    blocked ||
                                    (!node.usable && !nodes.includes(node.id))
                                "
                            />
                            <span>{{ node.name }}</span>
                            <span class="text-fg-muted">{{
                                node.copies
                                    ? copies(node.copies)
                                    : (node.reason ?? '')
                            }}</span>
                            <span
                                v-if="node.state && node.state !== 'serving'"
                                class="text-fg-muted"
                                :class="{
                                    'text-status-down': [
                                        'failed',
                                        'lost',
                                    ].includes(node.state),
                                }"
                                :title="node.error ?? undefined"
                                >{{
                                    ['failed', 'lost'].includes(node.state)
                                        ? $t('not serving')
                                        : node.state === 'roll_staged'
                                          ? $t('staged')
                                          : $t('changing')
                                }}</span
                            >
                        </label>
                    </div>
                </SettingsRow>

                <SettingsRow
                    v-if="showRollout"
                    :label="$t('Releases')"
                    :hint="
                        $t(
                            'Each machine starts the new release first, then all switch at once.',
                        )
                    "
                    :error="errors.coordinated_rollout"
                    :stack="true"
                >
                    <label
                        class="flex items-center gap-2 text-[12.5px]/[18px] text-fg-primary"
                    >
                        <input
                            v-model="coordinatedRollout"
                            type="checkbox"
                            :disabled="!canManage || saving || blocked"
                        />
                        {{
                            $t(
                                'Stage new releases on every machine before switching traffic',
                            )
                        }}
                    </label>
                </SettingsRow>

                <template v-if="mode === 'auto'">
                    <SettingsRow
                        :label="$t('Fewest and most copies')"
                        :hint="$t('It never goes outside these.')"
                        :error="errors.min ?? errors.max"
                        :stack="narrow"
                    >
                        <div class="flex items-center gap-2">
                            <div class="dash-field w-[72px]">
                                <input
                                    v-model.number="min"
                                    type="number"
                                    min="1"
                                    :max="state.max"
                                    :aria-label="$t('Fewest copies')"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                            <span class="text-[12.5px] text-fg-muted">{{
                                $t('to')
                            }}</span>
                            <div class="dash-field w-[72px]">
                                <input
                                    v-model.number="max"
                                    type="number"
                                    min="1"
                                    :max="state.max"
                                    :aria-label="$t('Most copies')"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                        </div>
                    </SettingsRow>
                    <SettingsRow
                        :label="$t('CPU to aim for')"
                        :hint="
                            $t(
                                'Each copy’s share of the CPU it may use: its limit, or one CPU without one.',
                            )
                        "
                        label-for="app-scaling-target"
                        :error="errors.cpu_target"
                        :stack="narrow"
                    >
                        <div class="flex items-center gap-2">
                            <div class="dash-field w-[72px]">
                                <input
                                    id="app-scaling-target"
                                    v-model.number="cpuTarget"
                                    type="number"
                                    min="20"
                                    max="95"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                            <span class="text-[12.5px] text-fg-muted">%</span>
                        </div>
                    </SettingsRow>

                    <div class="border-b-[0.5px] border-edge-tabs py-2.5">
                        <button
                            type="button"
                            class="flex cursor-pointer items-center gap-1.5 rounded-md text-[12.5px]/[18px] text-fg-secondary hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            :aria-expanded="moreOpen"
                            aria-controls="app-scaling-more"
                            @click="moreOpen = !moreOpen"
                        >
                            <FilledIcon
                                name="chevron-right"
                                :size="12"
                                class="text-fg-muted transition-transform duration-150"
                                :class="{ 'rotate-90': moreOpen }"
                            />
                            {{ $t('More triggers and timing') }}
                        </button>
                    </div>
                    <div v-if="moreOpen" id="app-scaling-more">
                        <SettingsRow
                            :label="$t('Memory to aim for')"
                            :hint="
                                $t(
                                    'Adds copies when memory use passes it too. Blank is off.',
                                )
                            "
                            label-for="app-scaling-memory"
                            :error="errors.memory_target"
                            :stack="narrow"
                        >
                            <div class="flex items-center gap-2">
                                <div class="dash-field w-[72px]">
                                    <input
                                        id="app-scaling-memory"
                                        v-model.number="memoryTarget"
                                        type="number"
                                        min="30"
                                        max="95"
                                        :placeholder="$t('Off')"
                                        class="font-ui-mono text-[12.5px]"
                                        :disabled="
                                            !canManage || saving || blocked
                                        "
                                    />
                                </div>
                                <span class="text-[12.5px] text-fg-muted"
                                    >%</span
                                >
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            :label="$t('Requests per copy')"
                            :hint="
                                $t(
                                    'Requests a second each copy should take. Blank is off.',
                                )
                            "
                            label-for="app-scaling-rps"
                            :error="errors.rps_target"
                            :stack="narrow"
                        >
                            <div class="flex items-center gap-2">
                                <div class="dash-field w-[96px]">
                                    <input
                                        id="app-scaling-rps"
                                        v-model.number="rpsTarget"
                                        type="number"
                                        min="5"
                                        max="100000"
                                        :placeholder="$t('Off')"
                                        class="font-ui-mono text-[12.5px]"
                                        :disabled="
                                            !canManage || saving || blocked
                                        "
                                    />
                                </div>
                                <span class="text-[12.5px] text-fg-muted">{{
                                    $t('req/s')
                                }}</span>
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            :label="$t('p95 response time')"
                            :hint="
                                $t(
                                    'Adds copies when 1 in 20 requests is slower than this. Blank is off.',
                                )
                            "
                            label-for="app-scaling-p95"
                            :error="errors.p95_target_ms"
                            :stack="narrow"
                        >
                            <div class="flex items-center gap-2">
                                <div class="dash-field w-[96px]">
                                    <input
                                        id="app-scaling-p95"
                                        v-model.number="p95TargetMs"
                                        type="number"
                                        min="50"
                                        max="30000"
                                        :placeholder="$t('Off')"
                                        class="font-ui-mono text-[12.5px]"
                                        :disabled="
                                            !canManage || saving || blocked
                                        "
                                    />
                                </div>
                                <span class="text-[12.5px] text-fg-muted">{{
                                    $t('ms')
                                }}</span>
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            :label="$t('Wait after adding')"
                            :hint="
                                $t(
                                    'Before it adds more copies. 30 to 600 seconds.',
                                )
                            "
                            label-for="app-scaling-up-cooldown"
                            :error="errors.up_cooldown_secs"
                            :stack="narrow"
                        >
                            <div class="flex items-center gap-2">
                                <div class="dash-field w-[96px]">
                                    <input
                                        id="app-scaling-up-cooldown"
                                        v-model.number="upCooldownSecs"
                                        type="number"
                                        min="30"
                                        max="600"
                                        class="font-ui-mono text-[12.5px]"
                                        :disabled="
                                            !canManage || saving || blocked
                                        "
                                    />
                                </div>
                                <span class="text-[12.5px] text-fg-muted">{{
                                    $t('seconds')
                                }}</span>
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            :label="$t('Wait before removing')"
                            :hint="
                                $t(
                                    'How long load stays low before a copy goes. 120 to 3600 seconds.',
                                )
                            "
                            label-for="app-scaling-down-cooldown"
                            :error="errors.down_cooldown_secs"
                            :stack="narrow"
                        >
                            <div class="flex items-center gap-2">
                                <div class="dash-field w-[96px]">
                                    <input
                                        id="app-scaling-down-cooldown"
                                        v-model.number="downCooldownSecs"
                                        type="number"
                                        min="120"
                                        max="3600"
                                        class="font-ui-mono text-[12.5px]"
                                        :disabled="
                                            !canManage || saving || blocked
                                        "
                                    />
                                </div>
                                <span class="text-[12.5px] text-fg-muted">{{
                                    $t('seconds')
                                }}</span>
                            </div>
                        </SettingsRow>
                        <SettingsRow
                            :label="$t('Most copies added at once')"
                            :hint="$t('Between 1 and 10.')"
                            label-for="app-scaling-step"
                            :error="errors.max_step"
                            :stack="narrow"
                        >
                            <div class="dash-field w-[72px]">
                                <input
                                    id="app-scaling-step"
                                    v-model.number="maxStep"
                                    type="number"
                                    min="1"
                                    max="10"
                                    class="font-ui-mono text-[12.5px]"
                                    :disabled="!canManage || saving || blocked"
                                />
                            </div>
                        </SettingsRow>
                    </div>
                </template>

                <div
                    v-if="canManage"
                    class="flex items-center justify-end gap-2 py-2.5"
                >
                    <span
                        v-if="state.pending"
                        class="mr-auto text-[12.5px]/[18px] text-fg-secondary"
                        >{{
                            $t('Changing to :copies…', {
                                copies: copies(
                                    state.pending.replicas ?? state.running,
                                ),
                            })
                        }}</span
                    >
                    <DashButton
                        size="sm"
                        variant="primary"
                        :label="$t('Save')"
                        :loading="saving"
                        :disabled="!dirty || blocked || !online"
                        @click="save"
                    />
                </div>
            </template>
            <p v-else class="py-3 text-[12.5px]/[18px] text-fg-muted">
                {{ $t('Loading…') }}
            </p>
        </div>
    </DashTray>

    <AppLoadBalancer
        v-if="showBalancer && state?.loadBalancer"
        :service="service"
        :machine-id="machineId"
        :can-manage="canManage"
        :online="online"
        :load-balancer="state.loadBalancer"
        @updated="balancerUpdated"
    />

    <AppElasticNodes
        v-if="showElastic && state?.elastic"
        :service="service"
        :machine-id="machineId"
        :can-manage="canManage"
        :online="online"
        :elastic="state.elastic"
        @updated="balancerUpdated"
    />

    <DashTray v-if="state" icon="history" :title="$t('Scaling log')">
        <p
            v-if="!state.events.length"
            class="px-[18px] pt-1 pb-3 text-[12.5px]/[18px] text-fg-muted"
        >
            {{
                $t(
                    'Every change to the app’s copies, and each time auto-scaling held steady, shows here with why.',
                )
            }}
        </p>
        <DashTable v-else class="border-t-[0.5px] border-edge-row">
            <template #head>
                <DashTh icon="activity-fill" :width="150" first>{{
                    $t('Decision')
                }}</DashTh>
                <DashTh icon="layers-fill" :width="110">{{
                    $t('Copies')
                }}</DashTh>
                <DashTh icon="info-fill" fill>{{ $t('Why') }}</DashTh>
                <DashTh icon="history" :width="150" class="border-r-0!">{{
                    $t('When')
                }}</DashTh>
            </template>
            <DashTr v-for="event in state.events" :key="event.id">
                <DashTd first :height="52">
                    <button
                        v-if="event.jobId"
                        type="button"
                        class="flex cursor-pointer items-center rounded-md focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        :title="$t('Open its log')"
                        @click="
                            emit(
                                'log',
                                event.jobId,
                                $t('Scaling :app', { app: service }),
                            )
                        "
                    >
                        <StatusBadge v-bind="eventStatus(event)" />
                    </button>
                    <StatusBadge v-else v-bind="eventStatus(event)" />
                </DashTd>
                <DashTd :height="52">
                    <span class="font-ui-mono text-[12px]/4 text-fg-primary">{{
                        event.from === event.to
                            ? event.to
                            : `${event.from} → ${event.to}`
                    }}</span>
                </DashTd>
                <DashTd :height="52">
                    <span class="flex min-w-0 flex-col py-1.5">
                        <span class="text-[12.5px]/[18px] text-fg-primary">{{
                            event.reason
                        }}</span>
                        <span
                            v-if="event.jobError"
                            class="text-[12px]/4 text-status-down"
                            >{{ event.jobError }}</span
                        >
                        <span
                            v-else-if="event.by"
                            class="text-[12px]/4 text-fg-muted"
                            >{{ $t('By :name', { name: event.by }) }}</span
                        >
                    </span>
                </DashTd>
                <DashTd :height="52">
                    <span class="flex flex-col">
                        <span class="text-[12px]/4 text-fg-secondary">{{
                            event.at ? timeAgo(event.at) : ''
                        }}</span>
                        <span
                            v-if="event.repeats > 1 && event.lastAt"
                            class="text-[12px]/4 text-fg-muted"
                            >{{
                                $t(':count times, last :when', {
                                    count: String(event.repeats),
                                    when: timeAgo(event.lastAt),
                                })
                            }}</span
                        >
                    </span>
                </DashTd>
            </DashTr>
        </DashTable>
    </DashTray>
</template>
