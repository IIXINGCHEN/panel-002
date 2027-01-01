<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import { fieldErrors, sendJson } from '@/components/apps/appTypes';
import DashButton from '@/components/dash/DashButton.vue';
import DashTable from '@/components/dash/DashTable.vue';
import DashTd from '@/components/dash/DashTd.vue';
import DashTh from '@/components/dash/DashTh.vue';
import DashTr from '@/components/dash/DashTr.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import SettingsRow from '@/components/machines/settings/SettingsRow.vue';
import SelectMenu from '@/components/ui/select/SelectMenu.vue';
import type { SelectMenuOption } from '@/components/ui/select/SelectMenu.vue';
import { usePageUnder } from '@/composables/usePageWidth';
import { describe, errorMessage } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

export type ElasticNodeState =
    | 'provisioning'
    | 'joining_network'
    | 'ready'
    | 'draining'
    | 'terminating'
    | 'terminated'
    | 'failed';

export type ElasticNode = {
    id: number;
    name: string;
    serverId: string;
    machineId: number | null;
    provider: string;
    location: string;
    serverType: string;
    hourlyCost: number | null;
    currency: string | null;
    state: ElasticNodeState | string;
    error: string | null;
    copies: number;
    address: string | null;
    idleSince: string | null;
    readyAt: string | null;
    createdAt: string | null;
};

// ElasticNodes::props()
export type ElasticProps = {
    enabled: boolean;
    inProject: boolean;
    setting: {
        enabled: boolean;
        integrationId: number | null;
        location: string | null;
        serverType: string | null;
        image: string | null;
        minNodes: number;
        maxNodes: number;
        idleMinutes: number;
        hourlyCap: number | null;
    };
    accounts: {
        id: number;
        provider: string;
        providerName: string;
        label: string;
    }[];
    activeHourly: number | null;
    currency: string | null;
    // ElasticNodes::paused(): automatic workers stopped after this many
    // failed in a row (ElasticNodes::FAILURES_BEFORE_PAUSE).
    paused: boolean;
    failuresBeforePause: number;
    nodes: ElasticNode[];
};

// ElasticNodes::options()
type ElasticOptions = {
    locations: { name: string; city: string; country: string }[];
    types: {
        name: string;
        label: string;
        cores: number;
        memoryGb: number;
        diskGb: number;
        architecture: string;
        locations: string[];
        prices: Record<string, { monthly: number; hourly: number }>;
    }[];
    images: { id: string; name: string; architecture: string }[];
    currency: string;
};

const props = defineProps<{
    service: string;
    machineId: number;
    canManage: boolean;
    online: boolean;
    elastic: ElasticProps;
}>();

const emit = defineEmits<{ updated: [scaling: Record<string, unknown>] }>();

// ElasticNodes::MAX_NODES, MIN_IDLE_MINUTES and MAX_IDLE_MINUTES.
const MAX_NODES = 20;
const MIN_IDLE = 5;
const MAX_IDLE = 1440;

// States a worker still costs money in.
const ACTIVE = [
    'provisioning',
    'joining_network',
    'ready',
    'draining',
    'cleanup_pending',
    'terminating',
];
// States a worker can be removed by hand from.
const REMOVABLE = ['provisioning', 'joining_network', 'ready', 'failed'];

const narrow = usePageUnder('sm');

// Declared before the watches and computeds that read them.
const on = ref(false);
const integrationId = ref<number | null>(null);
const location = ref('');
const serverType = ref('');
const image = ref('');
const minNodes = ref<number | ''>(0);
const maxNodes = ref<number | ''>(3);
const idleMinutes = ref<number | ''>(15);
// Blank ('') is no cap: what an emptied number field gives.
const hourlyCap = ref<number | ''>('');
const saving = ref(false);
const provisioning = ref(false);
const removing = ref<number | null>(null);
const confirming = ref<number | null>(null);
const errors = ref<Record<string, string>>({});
const options = ref<ElasticOptions | null>(null);
const optionsLoading = ref(false);
const optionsError = ref<string | null>(null);
// Counts option loads, so an answer for an earlier account is dropped.
let optionLoads = 0;

const optional = (value: number | ''): number | null =>
    value === '' || Number.isNaN(value) ? null : value;

let baseline: ElasticProps['setting'] = { ...props.elastic.setting };

function fill(e: ElasticProps): void {
    const s = e.setting;
    baseline = { ...s };
    on.value = s.enabled;
    integrationId.value = s.integrationId;
    location.value = s.location ?? '';
    serverType.value = s.serverType ?? '';
    image.value = s.image ?? '';
    minNodes.value = s.minNodes;
    maxNodes.value = s.maxNodes;
    idleMinutes.value = s.idleMinutes;
    hourlyCap.value = s.hourlyCap ?? '';
}

fill(props.elastic);

function isDirtyAgainst(s: ElasticProps['setting']): boolean {
    return (
        on.value !== s.enabled ||
        integrationId.value !== s.integrationId ||
        (location.value.trim() || null) !== s.location ||
        (serverType.value.trim() || null) !== s.serverType ||
        (image.value.trim() || null) !== s.image ||
        optional(minNodes.value) !== s.minNodes ||
        optional(maxNodes.value) !== s.maxNodes ||
        optional(idleMinutes.value) !== s.idleMinutes ||
        optional(hourlyCap.value) !== s.hourlyCap
    );
}

const dirty = computed(() => isDirtyAgainst(props.elastic.setting));

// A form nobody has touched follows what's saved (comparing against prior baseline, not incoming props).
watch(
    () => props.elastic,
    (next) => {
        if (!isDirtyAgainst(baseline)) fill(next);
        else baseline = { ...next.setting };
    },
);

const base = computed(() =>
    workspacePath(
        `/machines/${props.machineId}/apps/${encodeURIComponent(props.service)}/scaling/elastic`,
    ),
);

const locked = computed(
    () => !props.canManage || saving.value || !props.elastic.enabled,
);

const account = computed(
    () =>
        props.elastic.accounts.find((a) => a.id === integrationId.value) ??
        null,
);
const accountOptions = computed<SelectMenuOption<number>[]>(() =>
    props.elastic.accounts.map((a) => ({
        value: a.id,
        label: a.label,
        hint: a.providerName,
    })),
);

async function loadOptions(id: number | null): Promise<void> {
    const load = ++optionLoads;
    options.value = null;
    optionsError.value = null;
    // Asking the provider is for people who can change the settings.
    if (id === null || !props.elastic.enabled || !props.canManage) {
        optionsLoading.value = false;

        return;
    }
    optionsLoading.value = true;
    try {
        const answer = await sendJson(`${base.value}/options/${id}`, 'GET');
        if (load !== optionLoads) return;
        if (!answer.ok) {
            optionsError.value =
                typeof answer.body.error === 'string'
                    ? answer.body.error
                    : describe(answer.status, answer.body);

            return;
        }
        options.value = answer.body as unknown as ElasticOptions;
    } catch (cause) {
        if (load === optionLoads) optionsError.value = errorMessage(cause);
    } finally {
        if (load === optionLoads) optionsLoading.value = false;
    }
}

// The account's regions, sizes and images, once the form is open on one.
watch(
    () => [integrationId.value, on.value] as const,
    ([id, open], before) => {
        if (!open) return;
        if (before && before[0] === id && options.value) return;
        void loadOptions(id);
    },
    { immediate: true },
);

const currency = computed(
    () => options.value?.currency ?? props.elastic.currency ?? null,
);

function money(amount: number, code: string | null): string {
    const digits = amount !== 0 && Math.abs(amount) < 1 ? 4 : 2;
    if (code) {
        try {
            return new Intl.NumberFormat(undefined, {
                style: 'currency',
                currency: code,
                minimumFractionDigits: 2,
                maximumFractionDigits: digits,
            }).format(amount);
        } catch {
            // Not an ISO code: show it after the number.
        }
    }
    const number = new Intl.NumberFormat(undefined, {
        minimumFractionDigits: 2,
        maximumFractionDigits: digits,
    }).format(amount);

    return code ? `${number} ${code}` : number;
}

function perHour(amount: number, code: string | null): string {
    return trans(':price an hour', { price: money(amount, code) });
}

const locationOptions = computed<SelectMenuOption<string>[]>(() =>
    (options.value?.locations ?? []).map((l) => ({
        value: l.name,
        label: [l.city, l.country].filter(Boolean).join(', ') || l.name,
        hint: l.name,
    })),
);

function hourlyIn(
    type: ElasticOptions['types'][number],
    where: string,
): number | null {
    const price = where ? type.prices?.[where] : undefined;

    return price && Number.isFinite(Number(price.hourly))
        ? Number(price.hourly)
        : null;
}

// Sizes offered where the workers start, cheapest first.
const types = computed(() => {
    const where = location.value.trim();
    const all = options.value?.types ?? [];
    const here = where
        ? all.filter((t) => !t.locations?.length || t.locations.includes(where))
        : all;

    return [...here].sort((a, b) => {
        const pa = hourlyIn(a, where);
        const pb = hourlyIn(b, where);
        if (pa === null && pb === null) return a.name.localeCompare(b.name);
        if (pa === null) return 1;
        if (pb === null) return -1;

        return pa - pb;
    });
});

const typeOptions = computed<SelectMenuOption<string>[]>(() => {
    const where = location.value.trim();

    return types.value.map((t) => {
        const hourly = hourlyIn(t, where);
        const spec = trans(':cores cores, :memory GB', {
            cores: String(t.cores),
            memory: String(t.memoryGb),
        });

        return {
            value: t.name,
            label:
                t.label && t.label !== t.name
                    ? `${t.name} (${t.label})`
                    : t.name,
            hint:
                hourly === null
                    ? spec
                    : `${spec}, ${perHour(hourly, currency.value)}`,
        };
    });
});

const chosenType = computed(
    () => options.value?.types.find((t) => t.name === serverType.value) ?? null,
);
const chosenHourly = computed(() =>
    chosenType.value ? hourlyIn(chosenType.value, location.value.trim()) : null,
);

const imageOptions = computed<SelectMenuOption<string>[]>(() => {
    const arch = chosenType.value?.architecture;
    const images = (options.value?.images ?? []).filter(
        (i) => !arch || !i.architecture || i.architecture === arch,
    );

    return [
        { value: '', label: trans('Automatic (Ubuntu)') },
        ...images.map((i) => ({ value: i.id, label: i.name, hint: i.id })),
    ];
});

// Lists to pick from when the account answered, text fields when it didn't.
const listed = computed(
    () => !!options.value && !optionsLoading.value && !optionsError.value,
);

function pickAccount(value: number | string | null): void {
    const next = value === null || value === '' ? null : Number(value);
    if (next === integrationId.value) return;
    integrationId.value = next;
    // Regions, sizes and images belong to one provider.
    location.value = '';
    serverType.value = '';
    image.value = '';
}

function pickLocation(value: string | number | null): void {
    location.value = value === null ? '' : String(value);
    // A size not sold in the new region doesn't carry over.
    const type = chosenType.value;
    if (
        type &&
        type.locations?.length &&
        !type.locations.includes(location.value)
    )
        serverType.value = '';
}

function pickType(value: string | number | null): void {
    serverType.value = value === null ? '' : String(value);
    // An image for another architecture doesn't carry over.
    const arch = chosenType.value?.architecture;
    const picked = options.value?.images.find((i) => i.id === image.value);
    if (arch && picked?.architecture && picked.architecture !== arch)
        image.value = '';
}

function pickImage(value: string | number | null): void {
    image.value = value === null ? '' : String(value);
}

const active = computed(() =>
    props.elastic.nodes.filter((n) => ACTIVE.includes(n.state)),
);

const canAdd = computed(
    () =>
        props.canManage &&
        props.elastic.enabled &&
        props.elastic.setting.enabled &&
        props.elastic.inProject,
);

function nodeStatus(node: ElasticNode): { status: DashStatus; label: string } {
    switch (node.state) {
        case 'provisioning':
            return { status: 'deploying', label: trans('Starting') };
        case 'joining_network':
            return { status: 'deploying', label: trans('Joining network') };
        case 'ready':
            return { status: 'live', label: trans('Ready') };
        case 'draining':
            return { status: 'deploying', label: trans('Draining') };
        case 'cleanup_pending':
        case 'terminating':
            return { status: 'deploying', label: trans('Removing') };
        case 'failed':
            return { status: 'down', label: trans('Failed') };
        default:
            return { status: 'stopped', label: trans('Removed') };
    }
}

function copies(n: number): string {
    return n === 1
        ? trans('1 copy')
        : trans(':count copies', { count: String(n) });
}

async function save(): Promise<void> {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        const answer = await sendJson(base.value, 'PUT', {
            enabled: on.value,
            integration_id: integrationId.value,
            location: location.value.trim() || null,
            server_type: serverType.value.trim() || null,
            image: image.value.trim() || null,
            min_nodes: optional(minNodes.value),
            max_nodes: optional(maxNodes.value),
            idle_minutes: optional(idleMinutes.value),
            hourly_cap: optional(hourlyCap.value),
        });
        if (answer.ok) {
            const saved = answer.body.elastic as ElasticProps | undefined;
            if (saved) fill(saved);
            emit('updated', answer.body);
            toast.success(trans('Cloud workers saved.'));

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

async function provision(): Promise<void> {
    if (provisioning.value) return;
    provisioning.value = true;
    try {
        const answer = await sendJson(`${base.value}/provision`, 'POST');
        if (answer.ok) {
            emit('updated', answer.body);
            toast.success(trans('Starting a cloud worker.'));

            return;
        }
        const field = fieldErrors(answer.body);
        toast.error(
            field.elastic ??
                Object.values(field)[0] ??
                describe(answer.status, answer.body),
        );
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        provisioning.value = false;
    }
}

async function remove(node: ElasticNode): Promise<void> {
    if (removing.value !== null) return;
    if (confirming.value !== node.id) {
        confirming.value = node.id;

        return;
    }
    removing.value = node.id;
    try {
        const answer = await sendJson(`${base.value}/${node.id}`, 'DELETE');
        if (answer.ok) {
            emit('updated', answer.body);
            toast.success(trans('Removing :name.', { name: node.name }));

            return;
        }
        toast.error(describe(answer.status, answer.body));
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        removing.value = null;
        confirming.value = null;
    }
}
</script>

<template>
    <DashTray icon="server" :title="$t('Cloud workers')">
        <template #actions>
            <span
                v-if="active.length"
                class="rounded-[5px] border-[0.5px] border-edge-row bg-surface-well px-1.5 text-[11px]/4 text-fg-secondary"
                >{{
                    active.length === 1
                        ? $t('1 running')
                        : $t(':count running', {
                              count: String(active.length),
                          })
                }}</span
            >
            <span
                v-if="elastic.activeHourly !== null"
                class="font-ui-mono text-[12px]/4 text-fg-muted"
                :title="$t('Estimated spend for running workers')"
                >{{ perHour(elastic.activeHourly, elastic.currency) }}</span
            >
        </template>
        <div class="flex flex-col px-[18px] pt-1 pb-1">
            <p
                v-if="!elastic.enabled"
                class="border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px] text-fg-secondary"
            >
                {{
                    $t('Elastic cloud scaling isn’t enabled on this workspace.')
                }}
            </p>
            <p
                v-else-if="!elastic.inProject"
                class="border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px] text-fg-secondary"
            >
                {{
                    $t(
                        'Cloud workers join the app’s project network. Add :app to a project to use them.',
                        { app: service },
                    )
                }}
            </p>
            <p
                v-if="elastic.paused && elastic.setting.enabled"
                class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-status-pending"
            >
                {{
                    $t(
                        'New cloud workers are paused: the last :count failed to come up. Add one by hand or save the settings to try again.',
                        { count: String(elastic.failuresBeforePause) },
                    )
                }}
            </p>
            <p
                v-if="errors.elastic"
                class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-status-down"
            >
                {{ errors.elastic }}
            </p>

            <SettingsRow
                :label="$t('Cloud workers')"
                :hint="
                    $t(
                        'New servers join the project network and take copies. Idle ones are deleted.',
                    )
                "
                :error="errors.enabled"
                :stack="true"
            >
                <label
                    class="flex items-center gap-2 text-[12.5px]/[18px] text-fg-primary"
                >
                    <input
                        v-model="on"
                        type="checkbox"
                        :disabled="locked || (!elastic.inProject && !on)"
                    />
                    {{
                        $t(
                            'Spin up cloud servers automatically when copies run out of memory',
                        )
                    }}
                </label>
            </SettingsRow>

            <template v-if="on">
                <SettingsRow
                    :label="$t('Account')"
                    :hint="
                        elastic.accounts.length
                            ? $t('New servers are created in this account.')
                            : $t(
                                  'Connect a Hetzner, DigitalOcean, Vultr or AWS account first.',
                              )
                    "
                    label-for="app-elastic-account"
                    :error="errors.integration_id"
                    :stack="narrow"
                >
                    <SelectMenu
                        id="app-elastic-account"
                        :model-value="integrationId"
                        :options="accountOptions"
                        :placeholder="$t('Pick an account')"
                        :disabled="locked || !elastic.accounts.length"
                        class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                        @update:model-value="pickAccount"
                    />
                </SettingsRow>

                <template v-if="account">
                    <p
                        v-if="optionsLoading"
                        class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-muted"
                    >
                        {{
                            $t('Loading :provider’s regions and sizes…', {
                                provider: account.providerName,
                            })
                        }}
                    </p>
                    <p
                        v-else-if="optionsError"
                        class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-secondary"
                    >
                        {{ optionsError }}
                        {{ $t('Type the provider’s codes instead.') }}
                    </p>

                    <SettingsRow
                        :label="$t('Region')"
                        :hint="
                            $t('Pick the region closest to the app’s machine.')
                        "
                        label-for="app-elastic-location"
                        :error="errors.location"
                        :stack="narrow"
                    >
                        <SelectMenu
                            v-if="listed && locationOptions.length"
                            id="app-elastic-location"
                            :model-value="location"
                            :options="locationOptions"
                            :placeholder="$t('Pick a region')"
                            :disabled="locked"
                            class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                            @update:model-value="pickLocation"
                        />
                        <div v-else class="dash-field w-[220px]">
                            <input
                                id="app-elastic-location"
                                v-model="location"
                                type="text"
                                maxlength="80"
                                class="font-ui-mono text-[12.5px]"
                                spellcheck="false"
                                autocomplete="off"
                                :disabled="locked || optionsLoading"
                            />
                        </div>
                    </SettingsRow>

                    <SettingsRow
                        :label="$t('Server size')"
                        :hint="
                            chosenHourly !== null
                                ? $t('About :price per worker.', {
                                      price: perHour(chosenHourly, currency),
                                  })
                                : $t(
                                      'Each worker runs on one server this size.',
                                  )
                        "
                        label-for="app-elastic-type"
                        :error="errors.server_type"
                        :stack="narrow"
                    >
                        <SelectMenu
                            v-if="listed && typeOptions.length"
                            id="app-elastic-type"
                            :model-value="serverType"
                            :options="typeOptions"
                            :placeholder="$t('Pick a size')"
                            :disabled="locked"
                            class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                            @update:model-value="pickType"
                        />
                        <div v-else class="dash-field w-[220px]">
                            <input
                                id="app-elastic-type"
                                v-model="serverType"
                                type="text"
                                maxlength="80"
                                class="font-ui-mono text-[12.5px]"
                                spellcheck="false"
                                autocomplete="off"
                                :disabled="locked || optionsLoading"
                            />
                        </div>
                    </SettingsRow>

                    <SettingsRow
                        :label="$t('Image')"
                        :hint="$t('Optional. Ubuntu is picked when blank.')"
                        label-for="app-elastic-image"
                        :error="errors.image"
                        :stack="narrow"
                    >
                        <SelectMenu
                            v-if="listed"
                            id="app-elastic-image"
                            :model-value="image"
                            :options="imageOptions"
                            :placeholder="$t('Automatic (Ubuntu)')"
                            :disabled="locked"
                            class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                            @update:model-value="pickImage"
                        />
                        <div v-else class="dash-field w-[220px]">
                            <input
                                id="app-elastic-image"
                                v-model="image"
                                type="text"
                                maxlength="120"
                                :placeholder="$t('Automatic (Ubuntu)')"
                                class="font-ui-mono text-[12.5px]"
                                spellcheck="false"
                                autocomplete="off"
                                :disabled="locked || optionsLoading"
                            />
                        </div>
                    </SettingsRow>
                </template>

                <SettingsRow
                    :label="$t('Fewest and most workers')"
                    :hint="
                        $t(
                            'The fewest stay running as warm standby. Up to :max.',
                            { max: String(MAX_NODES) },
                        )
                    "
                    :error="errors.min_nodes ?? errors.max_nodes"
                    :stack="narrow"
                >
                    <div class="flex items-center gap-2">
                        <div class="dash-field w-[72px]">
                            <input
                                v-model.number="minNodes"
                                type="number"
                                min="0"
                                :max="MAX_NODES"
                                :aria-label="$t('Fewest workers')"
                                class="font-ui-mono text-[12.5px]"
                                :disabled="locked"
                            />
                        </div>
                        <span class="text-[12.5px] text-fg-muted">{{
                            $t('to')
                        }}</span>
                        <div class="dash-field w-[72px]">
                            <input
                                v-model.number="maxNodes"
                                type="number"
                                min="1"
                                :max="MAX_NODES"
                                :aria-label="$t('Most workers')"
                                class="font-ui-mono text-[12.5px]"
                                :disabled="locked"
                            />
                        </div>
                    </div>
                </SettingsRow>

                <SettingsRow
                    :label="$t('Delete when idle for')"
                    :hint="
                        $t(':min to :max minutes without copies.', {
                            min: String(MIN_IDLE),
                            max: String(MAX_IDLE),
                        })
                    "
                    label-for="app-elastic-idle"
                    :error="errors.idle_minutes"
                    :stack="narrow"
                >
                    <div class="flex items-center gap-2">
                        <div class="dash-field w-[96px]">
                            <input
                                id="app-elastic-idle"
                                v-model.number="idleMinutes"
                                type="number"
                                :min="MIN_IDLE"
                                :max="MAX_IDLE"
                                class="font-ui-mono text-[12.5px]"
                                :disabled="locked"
                            />
                        </div>
                        <span class="text-[12.5px] text-fg-muted">{{
                            $t('minutes')
                        }}</span>
                    </div>
                </SettingsRow>

                <SettingsRow
                    :label="$t('Spend cap')"
                    :hint="
                        $t(
                            'No new worker starts past this hourly total. Blank is no cap.',
                        )
                    "
                    label-for="app-elastic-cap"
                    :error="errors.hourly_cap"
                    :stack="narrow"
                >
                    <div class="flex items-center gap-2">
                        <div class="dash-field w-[96px]">
                            <input
                                id="app-elastic-cap"
                                v-model.number="hourlyCap"
                                type="number"
                                min="0.001"
                                max="10000"
                                step="0.01"
                                :placeholder="$t('No cap')"
                                class="font-ui-mono text-[12.5px]"
                                :disabled="locked"
                            />
                        </div>
                        <span class="text-[12.5px] text-fg-muted">{{
                            currency
                                ? $t(':currency an hour', { currency })
                                : $t('an hour')
                        }}</span>
                    </div>
                </SettingsRow>
            </template>

            <div
                v-if="canManage"
                class="flex items-center justify-end gap-2 py-2.5"
            >
                <DashButton
                    v-if="canAdd"
                    size="sm"
                    icon="plus"
                    :label="$t('Add worker')"
                    :loading="provisioning"
                    :disabled="saving || dirty || !online"
                    @click="provision"
                />
                <DashButton
                    size="sm"
                    variant="primary"
                    :label="$t('Save cloud workers')"
                    :loading="saving"
                    :disabled="
                        !dirty || !online || provisioning || !elastic.enabled
                    "
                    @click="save"
                />
            </div>
        </div>

        <DashTable
            v-if="elastic.nodes.length"
            class="border-t-[0.5px] border-edge-row"
        >
            <template #head>
                <DashTh icon="machines-fill" :width="180" first>{{
                    $t('Machine')
                }}</DashTh>
                <DashTh icon="globe-fill" :width="200">{{
                    $t('Region and size')
                }}</DashTh>
                <DashTh icon="layers-fill" :width="100">{{
                    $t('Copies')
                }}</DashTh>
                <DashTh icon="activity-fill" :width="160">{{
                    $t('Status')
                }}</DashTh>
                <DashTh fill class="border-r-0!" />
            </template>
            <DashTr v-for="node in elastic.nodes" :key="node.id">
                <DashTd first :height="52">
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[12.5px]/[18px] text-fg-primary"
                            >{{ node.name }}</span
                        >
                        <span class="truncate text-[12px]/4 text-fg-muted">{{
                            node.address
                                ? `${node.provider} · ${node.address}`
                                : node.provider
                        }}</span>
                    </span>
                </DashTd>
                <DashTd :height="52">
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate font-ui-mono text-[12px]/4 text-fg-primary"
                            >{{ node.location }} · {{ node.serverType }}</span
                        >
                        <span
                            v-if="node.hourlyCost !== null"
                            class="truncate text-[12px]/4 text-fg-muted"
                            >{{
                                perHour(
                                    Number(node.hourlyCost),
                                    node.currency ?? elastic.currency,
                                )
                            }}</span
                        >
                    </span>
                </DashTd>
                <DashTd :height="52">
                    <span class="text-[12.5px]/[18px] text-fg-secondary">{{
                        copies(node.copies)
                    }}</span>
                </DashTd>
                <DashTd :height="52">
                    <span
                        class="flex min-w-0 flex-col items-start gap-0.5"
                        :title="node.error ?? undefined"
                    >
                        <StatusBadge v-bind="nodeStatus(node)" />
                        <span
                            v-if="node.error"
                            class="max-w-full truncate text-[12px]/4 text-status-down"
                            >{{ node.error }}</span
                        >
                        <span
                            v-else-if="node.state === 'ready' && node.idleSince"
                            class="truncate text-[12px]/4 text-fg-muted"
                            >{{
                                $t('Went idle :when', {
                                    when: timeAgo(node.idleSince),
                                })
                            }}</span
                        >
                    </span>
                </DashTd>
                <DashTd :height="52" class="border-r-0! [&>div]:justify-end">
                    <span
                        v-if="canManage && REMOVABLE.includes(node.state)"
                        class="flex w-full items-center justify-end gap-1.5"
                    >
                        <DashButton
                            v-if="confirming === node.id && removing === null"
                            size="sm"
                            :label="$t('Cancel')"
                            @click="confirming = null"
                        />
                        <DashButton
                            size="sm"
                            :variant="
                                confirming === node.id ? 'danger' : 'secondary'
                            "
                            :label="
                                confirming === node.id
                                    ? $t('Delete server')
                                    : $t('Remove')
                            "
                            :loading="removing === node.id"
                            :disabled="
                                removing !== null && removing !== node.id
                            "
                            @click="remove(node)"
                        />
                    </span>
                </DashTd>
            </DashTr>
        </DashTable>
    </DashTray>
</template>
