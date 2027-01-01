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
import FilterPills from '@/components/dash/FilterPills.vue';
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

export type Steering = 'off' | 'dynamic_latency' | 'geo';
export type SessionAffinity = 'none' | 'cookie' | 'ip_cookie';
export type TlsMode = 'dns01' | 'origin_ca' | 'tunnel';
export type Protocol = 'http' | 'tcp';

export type LoadBalancerOrigin = {
    machineId: number;
    machineName: string;
    address: string | null;
    port: number;
    replicas: number;
    weight: number;
    tunnelTarget: string | null;
    wireguardIp: string | null;
    ports: number[];
    isEntry: boolean;
    healthy: boolean;
};

export type EdgeCandidate = {
    id: number;
    name: string;
    address: string | null;
    proxy: string | null;
    usable: boolean;
    reason: string | null;
};

export type CloudAccount = {
    id: number;
    provider: string;
    providerName: string;
    label: string;
    regions: { id: string; name: string }[];
};

export type LoadBalancerDriver = {
    key: string;
    name: string;
    description: string;
    needsMultiEntry: boolean;
    usable: boolean;
    reason: string | null;
    // What the driver found: Cloudflare's zone, edge candidates, cloud
    // accounts. Extension drivers send their own.
    details: {
        integrationId?: number;
        account?: string;
        zone?: string;
        mode?: string;
        hasLoadBalancing?: boolean;
        fallbackReason?: string | null;
        candidates?: EdgeCandidate[];
        accounts?: CloudAccount[];
        [key: string]: unknown;
    };
};

export type DnsRecord = {
    type: string;
    name: string;
    value: string;
    machine: string;
    weight: number;
};

export type LoadBalancerProps = {
    enabled: boolean;
    recommended: string;
    setting: {
        driver: string;
        steering: Steering;
        sessionAffinity: SessionAffinity;
        tlsMode: TlsMode;
        edgeNodes: number[];
        integrationId: number | null;
        region: string | null;
        protocol: Protocol;
        forceDnsFallback: boolean;
    };
    state: 'idle' | 'syncing' | 'active' | 'degraded' | 'failed' | 'removing';
    mode: string | null;
    address: string | null;
    hostname: string | null;
    error: string | null;
    syncedAt: string | null;
    hasOriginCa: boolean;
    origins: LoadBalancerOrigin[];
    drivers: LoadBalancerDriver[];
    // The saved driver's own props: Cloudflare's notice, the external
    // driver's records and configs.
    details: {
        mode?: string;
        zone?: string | null;
        fallbackNotice?: string | null;
        healthPath?: string;
        expectedStatus?: number;
        dnsRecords?: DnsRecord[];
        haproxy?: string;
        nginx?: string;
        [key: string]: unknown;
    };
};

const props = defineProps<{
    service: string;
    machineId: number;
    canManage: boolean;
    online: boolean;
    loadBalancer: LoadBalancerProps;
}>();

const emit = defineEmits<{ updated: [scaling: Record<string, unknown>] }>();

const narrow = usePageUnder('sm');

// Declared before the watches and computeds that read them.
const driver = ref('entry_proxy');
const steering = ref<Steering>('off');
const sessionAffinity = ref<SessionAffinity>('none');
const tlsMode = ref<TlsMode>('dns01');
const edgeNodes = ref<number[]>([]);
const integrationId = ref<number | null>(null);
const region = ref('');
const protocol = ref<Protocol>('http');
const originCert = ref('');
const originKey = ref('');
const clearOriginCa = ref(false);
const configTab = ref<'dns' | 'haproxy' | 'nginx'>('dns');
const saving = ref(false);
const syncing = ref(false);
const errors = ref<Record<string, string>>({});

let baseline: LoadBalancerProps['setting'] = {
    ...props.loadBalancer.setting,
    edgeNodes: [...props.loadBalancer.setting.edgeNodes],
};

function fill(lb: LoadBalancerProps): void {
    const s = lb.setting;
    baseline = { ...s, edgeNodes: [...s.edgeNodes] };
    driver.value = s.driver;
    steering.value = s.steering;
    sessionAffinity.value = s.sessionAffinity;
    tlsMode.value = s.tlsMode;
    edgeNodes.value = [...s.edgeNodes];
    integrationId.value = s.integrationId;
    region.value = s.region ?? '';
    protocol.value = s.protocol;
    originCert.value = '';
    originKey.value = '';
    clearOriginCa.value = false;
}

fill(props.loadBalancer);

const sameIds = (a: number[], b: number[]) =>
    a.length === b.length &&
    [...a].sort().every((id, i) => id === [...b].sort()[i]);

function isDirtyAgainst(s: LoadBalancerProps['setting']): boolean {
    return (
        driver.value !== s.driver ||
        steering.value !== s.steering ||
        sessionAffinity.value !== s.sessionAffinity ||
        tlsMode.value !== s.tlsMode ||
        !sameIds(edgeNodes.value, s.edgeNodes) ||
        integrationId.value !== s.integrationId ||
        region.value.trim() !== (s.region ?? '') ||
        protocol.value !== s.protocol ||
        originCert.value.trim() !== '' ||
        originKey.value.trim() !== '' ||
        clearOriginCa.value
    );
}

const dirty = computed(() => isDirtyAgainst(props.loadBalancer.setting));

// A form nobody has touched follows what's saved (comparing against prior baseline, not incoming props).
watch(
    () => props.loadBalancer,
    (next) => {
        if (!isDirtyAgainst(baseline)) fill(next);
        else {
            baseline = {
                ...next.setting,
                edgeNodes: [...next.setting.edgeNodes],
            };
        }
    },
);

const chosen = computed(
    () =>
        props.loadBalancer.drivers.find((d) => d.key === driver.value) ?? null,
);
// The saved driver's props only describe the driver that was saved.
const savedDetails = computed<LoadBalancerProps['details']>(() =>
    props.loadBalancer.setting.driver === driver.value
        ? props.loadBalancer.details
        : {},
);
const locked = computed(
    () => !props.canManage || saving.value || !props.loadBalancer.enabled,
);

const steeringOptions = computed(() => [
    { value: 'off' as Steering, label: trans('Weighted') },
    { value: 'dynamic_latency' as Steering, label: trans('Dynamic latency') },
    { value: 'geo' as Steering, label: trans('Geo') },
]);
const affinityOptions = computed(() => [
    { value: 'none' as SessionAffinity, label: trans('None') },
    { value: 'cookie' as SessionAffinity, label: trans('Cookie') },
    { value: 'ip_cookie' as SessionAffinity, label: trans('IP cookie') },
]);
const tlsOptions = computed(() => [
    { value: 'dns01' as TlsMode, label: trans('ACME DNS-01') },
    { value: 'origin_ca' as TlsMode, label: trans('Origin CA cert') },
    { value: 'tunnel' as TlsMode, label: trans('Cloudflare Tunnel') },
]);
const protocolOptions = computed(() => [
    { value: 'http' as Protocol, label: trans('HTTP') },
    { value: 'tcp' as Protocol, label: trans('TCP') },
]);
const configTabs = computed(() => [
    { value: 'dns' as const, label: trans('DNS records') },
    { value: 'haproxy' as const, label: trans('HAProxy') },
    { value: 'nginx' as const, label: trans('nginx') },
]);

const cloudflare = computed(() => {
    if (driver.value !== 'cloudflare') return undefined;
    const d = chosen.value?.details;

    return d && !Array.isArray(d) && Object.keys(d).length > 0 ? d : undefined;
});
const fullCloudflare = computed(() => !!cloudflare.value?.hasLoadBalancing);

const candidates = computed<EdgeCandidate[]>(() =>
    driver.value === 'edge_proxy'
        ? (chosen.value?.details.candidates ?? [])
        : [],
);

const accounts = computed<CloudAccount[]>(() =>
    driver.value === 'cloud_lb' ? (chosen.value?.details.accounts ?? []) : [],
);
const account = computed(
    () => accounts.value.find((a) => a.id === integrationId.value) ?? null,
);
const accountOptions = computed<SelectMenuOption<number>[]>(() =>
    accounts.value.map((a) => ({
        value: a.id,
        label: a.label,
        hint: a.providerName,
    })),
);
const regionOptions = computed<SelectMenuOption<string>[]>(() =>
    (account.value?.regions ?? []).map((r) => ({
        value: r.id,
        label: r.name,
        hint: r.id,
    })),
);

// A region from another account doesn't carry over.
watch(integrationId, (next, prev) => {
    if (prev === undefined || next === prev) return;
    const regions = account.value?.regions ?? [];
    if (!regions.length || !regions.some((r) => r.id === region.value))
        region.value = '';
});

function pickAccount(value: number | string | null): void {
    integrationId.value = value === null || value === '' ? null : Number(value);
}

function modeLabel(mode: string | null | undefined): string | null {
    if (mode === 'cloudflare_lb')
        return trans('It runs as a Cloudflare Load Balancer.');
    if (mode === 'cloudflare_dns')
        return trans('It runs as free proxied multi-origin DNS.');

    return null;
}

const status = computed<{ status: DashStatus; label: string }>(() => {
    switch (props.loadBalancer.state) {
        case 'active':
            return { status: 'live', label: trans('Active') };
        case 'syncing':
            return { status: 'deploying', label: trans('Syncing') };
        case 'degraded':
            return { status: 'pending', label: trans('Degraded') };
        case 'failed':
            return { status: 'down', label: trans('Failed') };
        case 'removing':
            return { status: 'deploying', label: trans('Removing') };
        default:
            return { status: 'pending', label: trans('Not set up') };
    }
});

const configured = computed(() => props.loadBalancer.state !== 'idle');
const targetAddress = computed(
    () => props.loadBalancer.address ?? props.loadBalancer.hostname ?? '',
);

function weight(value: number): string {
    return `${Math.round(value * 1000) / 10}%`;
}

function copies(n: number): string {
    return n === 1
        ? trans('1 copy')
        : trans(':count copies', { count: String(n) });
}

function copy(value: string): void {
    void navigator.clipboard.writeText(value).then(
        () => toast.success(trans('Copied.')),
        () => toast.error(trans('Couldn’t copy. Select the text instead.')),
    );
}

const dnsText = computed(() =>
    (savedDetails.value.dnsRecords ?? [])
        .map((r) => `${r.name} ${r.type} ${r.value}`)
        .join('\n'),
);
// What the Copy button copies: the records, or the config shown.
const configText = computed<string>(() => {
    if (configTab.value === 'dns') return dnsText.value;
    const snippet = savedDetails.value[configTab.value];

    return typeof snippet === 'string' ? snippet : '';
});

const base = computed(() =>
    workspacePath(
        `/machines/${props.machineId}/apps/${encodeURIComponent(props.service)}/scaling/load-balancer`,
    ),
);

async function save(): Promise<void> {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        // Every driver's fields go each time, so switching back keeps them.
        const body: Record<string, unknown> = {
            driver: driver.value,
            steering: steering.value,
            session_affinity: sessionAffinity.value,
            tls_mode: tlsMode.value,
            edge_nodes: edgeNodes.value,
            integration_id: integrationId.value,
            region: region.value.trim() || null,
            protocol: protocol.value,
            force_dns_fallback: props.loadBalancer.setting.forceDnsFallback,
        };
        if (driver.value === 'cloudflare' && tlsMode.value === 'origin_ca') {
            if (clearOriginCa.value) body.clear_origin_ca = true;
            else if (originCert.value.trim() || originKey.value.trim()) {
                body.origin_ca_cert = originCert.value;
                body.origin_ca_key = originKey.value;
            }
        }
        const answer = await sendJson(base.value, 'PUT', body);
        if (answer.ok) {
            // Never kept on the page once sent.
            originCert.value = '';
            originKey.value = '';
            clearOriginCa.value = false;
            emit('updated', answer.body);
            const lb = answer.body.loadBalancer as
                | LoadBalancerProps
                | undefined;
            if (lb?.state === 'failed')
                toast.error(
                    lb.error ??
                        trans('Saved, but the load balancer didn’t sync.'),
                );
            else toast.success(trans('Load balancer saved.'));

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

async function sync(): Promise<void> {
    if (syncing.value) return;
    syncing.value = true;
    try {
        const answer = await sendJson(`${base.value}/sync`, 'POST');
        if (!answer.ok) {
            toast.error(describe(answer.status, answer.body));

            return;
        }
        emit('updated', answer.body);
        const lb = answer.body.loadBalancer as LoadBalancerProps | undefined;
        if (lb?.state === 'failed')
            toast.error(lb.error ?? trans('The load balancer didn’t sync.'));
        else toast.success(trans('Load balancer synced.'));
    } catch (cause) {
        toast.error(errorMessage(cause));
    } finally {
        syncing.value = false;
    }
}

const edgeError = computed(
    () =>
        errors.value.edge_nodes ??
        Object.entries(errors.value).find(([k]) =>
            k.startsWith('edge_nodes.'),
        )?.[1] ??
        null,
);
</script>

<template>
    <DashTray icon="globe-fill" :title="$t('Load balancer')">
        <template #actions>
            <StatusBadge v-bind="status" />
        </template>
        <div class="flex flex-col px-[18px] pt-1 pb-1">
            <p
                v-if="!loadBalancer.enabled"
                class="border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px] text-fg-secondary"
            >
                {{ $t('Load balancing isn’t enabled on this workspace.') }}
            </p>

            <!-- What runs now -->
            <div
                v-if="configured"
                class="flex flex-col gap-1 border-b-[0.5px] border-edge-tabs pt-1 pb-2.5 text-[12.5px]/[18px]"
            >
                <p class="text-fg-secondary">
                    <span v-if="targetAddress">
                        {{
                            $t('Traffic reaches :address.', {
                                address: targetAddress,
                            })
                        }}
                    </span>
                    <span v-if="modeLabel(loadBalancer.mode)">
                        {{ modeLabel(loadBalancer.mode) }}
                    </span>
                    <span v-if="loadBalancer.syncedAt" class="text-fg-muted">
                        {{
                            $t('Synced :when.', {
                                when: timeAgo(loadBalancer.syncedAt),
                            })
                        }}
                    </span>
                </p>
                <p v-if="loadBalancer.error" class="text-status-down">
                    {{ loadBalancer.error }}
                </p>
            </div>

            <!-- Driver -->
            <SettingsRow
                :label="$t('How traffic is shared')"
                :hint="
                    $t(
                        'Where requests enter before they reach the app’s copies.',
                    )
                "
                :error="errors.driver ?? errors.lb"
                :stack="true"
            >
                <div
                    role="radiogroup"
                    :aria-label="$t('How traffic is shared')"
                    class="flex flex-col gap-2"
                >
                    <label
                        v-for="option in loadBalancer.drivers"
                        :key="option.key"
                        class="flex items-start gap-2 text-[12.5px]/[18px]"
                        :class="
                            option.usable || option.key === driver
                                ? 'cursor-pointer'
                                : 'cursor-not-allowed opacity-60'
                        "
                    >
                        <input
                            v-model="driver"
                            type="radio"
                            name="app-lb-driver"
                            class="mt-[3px]"
                            :value="option.key"
                            :disabled="
                                locked ||
                                (!option.usable && option.key !== driver)
                            "
                        />
                        <span class="flex min-w-0 flex-col">
                            <span class="flex items-center gap-1.5">
                                <span class="text-fg-primary">{{
                                    option.name
                                }}</span>
                                <span
                                    v-if="
                                        option.key === loadBalancer.recommended
                                    "
                                    class="rounded-[5px] border-[0.5px] border-edge-row bg-surface-well px-1.5 text-[11px]/4 text-fg-secondary"
                                    >{{ $t('Recommended') }}</span
                                >
                            </span>
                            <span class="text-[12px]/[17px] text-fg-muted">{{
                                option.description
                            }}</span>
                            <span
                                v-if="!option.usable && option.reason"
                                class="text-[12px]/[17px] text-fg-secondary"
                                >{{ option.reason }}</span
                            >
                        </span>
                    </label>
                </div>
            </SettingsRow>

            <!-- Cloudflare -->
            <template v-if="driver === 'cloudflare' && cloudflare">
                <SettingsRow
                    :label="$t('Cloudflare zone')"
                    :hint="
                        fullCloudflare
                            ? $t(
                                  'Health checks and weighted origins through Cloudflare Load Balancing.',
                              )
                            : (cloudflare.fallbackReason ?? null)
                    "
                    :stack="narrow"
                >
                    <div class="flex flex-wrap items-center gap-2">
                        <span
                            class="font-ui-mono text-[12.5px] text-fg-primary"
                            >{{ cloudflare.zone }}</span
                        >
                        <span
                            class="rounded-[5px] border-[0.5px] border-edge-row bg-surface-well px-1.5 text-[11px]/4 text-fg-secondary"
                            >{{
                                fullCloudflare
                                    ? $t('Cloudflare Load Balancer')
                                    : $t('Free proxied multi-origin DNS')
                            }}</span
                        >
                    </div>
                </SettingsRow>
                <p
                    v-if="savedDetails.fallbackNotice"
                    class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-secondary"
                >
                    {{ savedDetails.fallbackNotice }}
                </p>
                <template v-if="fullCloudflare">
                    <SettingsRow
                        :label="$t('Steering')"
                        :hint="
                            $t(
                                'How Cloudflare picks a machine for each visitor.',
                            )
                        "
                        :error="errors.steering"
                        :stack="narrow"
                    >
                        <FilterPills
                            v-model="steering"
                            :options="steeringOptions"
                            :label="$t('Steering')"
                            :inert="locked || undefined"
                            :class="{ 'opacity-60': locked }"
                        />
                    </SettingsRow>
                    <SettingsRow
                        :label="$t('Session affinity')"
                        :hint="
                            $t(
                                'Keeps a visitor on the same machine between requests.',
                            )
                        "
                        :error="errors.session_affinity"
                        :stack="narrow"
                    >
                        <FilterPills
                            v-model="sessionAffinity"
                            :options="affinityOptions"
                            :label="$t('Session affinity')"
                            :inert="locked || undefined"
                            :class="{ 'opacity-60': locked }"
                        />
                    </SettingsRow>
                </template>
                <SettingsRow
                    :label="$t('Origin TLS')"
                    :hint="
                        tlsMode === 'dns01'
                            ? $t(
                                  'Each machine gets its own certificate through a Cloudflare DNS check.',
                              )
                            : tlsMode === 'origin_ca'
                              ? $t(
                                    'Every machine serves one Cloudflare Origin CA certificate.',
                                )
                              : $t(
                                    'Machines are reached through their Cloudflare Tunnel, with no open ports.',
                                )
                    "
                    :error="errors.tls_mode"
                    :stack="narrow"
                >
                    <FilterPills
                        v-model="tlsMode"
                        :options="tlsOptions"
                        :label="$t('Origin TLS')"
                        :inert="locked || undefined"
                        :class="{ 'opacity-60': locked }"
                    />
                </SettingsRow>
                <SettingsRow
                    v-if="tlsMode === 'origin_ca'"
                    :label="$t('Origin CA certificate')"
                    :hint="
                        loadBalancer.hasOriginCa
                            ? $t(
                                  'A certificate is saved. Paste a new one to replace it.',
                              )
                            : $t(
                                  'Paste the certificate and private key from Cloudflare, as PEM blocks.',
                              )
                    "
                    :error="errors.origin_ca_cert ?? errors.origin_ca_key"
                    :stack="true"
                >
                    <div class="flex flex-col gap-2">
                        <div
                            v-if="loadBalancer.hasOriginCa"
                            class="flex flex-wrap items-center gap-x-3 gap-y-1 text-[12.5px]/[18px]"
                        >
                            <span class="text-fg-primary">{{
                                $t('Origin CA certificate saved')
                            }}</span>
                            <label
                                class="flex items-center gap-2 text-fg-secondary"
                            >
                                <input
                                    v-model="clearOriginCa"
                                    type="checkbox"
                                    :disabled="locked"
                                />
                                {{ $t('Remove certificate') }}
                            </label>
                        </div>
                        <template v-if="!clearOriginCa">
                            <div class="dash-field h-auto! items-start py-2">
                                <textarea
                                    v-model="originCert"
                                    rows="3"
                                    class="resize-y font-ui-mono text-[12px]/[17px]"
                                    placeholder="-----BEGIN CERTIFICATE-----"
                                    spellcheck="false"
                                    autocomplete="off"
                                    :aria-label="$t('Certificate')"
                                    :disabled="locked"
                                />
                            </div>
                            <div class="dash-field h-auto! items-start py-2">
                                <textarea
                                    v-model="originKey"
                                    rows="3"
                                    class="resize-y font-ui-mono text-[12px]/[17px]"
                                    placeholder="-----BEGIN PRIVATE KEY-----"
                                    spellcheck="false"
                                    autocomplete="off"
                                    :aria-label="$t('Private key')"
                                    :disabled="locked"
                                />
                            </div>
                        </template>
                    </div>
                </SettingsRow>
            </template>

            <!-- Dedicated edge proxies -->
            <SettingsRow
                v-if="driver === 'edge_proxy'"
                :label="$t('Edge machines')"
                :hint="
                    $t(
                        'Their proxies serve the app’s domains and send requests to every copy over the private network.',
                    )
                "
                :error="edgeError"
                :stack="true"
            >
                <div v-if="candidates.length" class="flex flex-col gap-1.5">
                    <label
                        v-for="node in candidates"
                        :key="node.id"
                        class="flex flex-wrap items-center gap-x-2 text-[12.5px]/[18px] text-fg-primary"
                    >
                        <input
                            v-model="edgeNodes"
                            type="checkbox"
                            :value="node.id"
                            :disabled="
                                locked ||
                                (!node.usable && !edgeNodes.includes(node.id))
                            "
                        />
                        <span>{{ node.name }}</span>
                        <span v-if="node.proxy" class="text-fg-muted">{{
                            node.proxy
                        }}</span>
                        <span
                            v-if="node.address"
                            class="font-ui-mono text-[12px] text-fg-muted"
                            >{{ node.address }}</span
                        >
                        <span
                            v-if="!node.usable && node.reason"
                            class="text-fg-secondary"
                            >{{ node.reason }}</span
                        >
                    </label>
                </div>
                <p v-else class="text-[12.5px]/[18px] text-fg-muted">
                    {{
                        chosen?.reason ??
                        $t('No machine can act as an edge yet.')
                    }}
                </p>
            </SettingsRow>

            <!-- Cloud provider load balancer -->
            <template v-if="driver === 'cloud_lb'">
                <SettingsRow
                    :label="$t('Account')"
                    :hint="$t('The load balancer is created in this account.')"
                    label-for="app-lb-account"
                    :error="errors.integration_id"
                    :stack="narrow"
                >
                    <SelectMenu
                        id="app-lb-account"
                        :model-value="integrationId"
                        :options="accountOptions"
                        :placeholder="$t('Pick an account')"
                        :disabled="locked || !accounts.length"
                        class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                        @update:model-value="pickAccount"
                    />
                </SettingsRow>
                <SettingsRow
                    v-if="account"
                    :label="$t('Region')"
                    :hint="
                        regionOptions.length
                            ? $t('Pick the region closest to the machines.')
                            : $t(
                                  'Regions couldn’t be listed. Type the provider’s region code.',
                              )
                    "
                    label-for="app-lb-region"
                    :error="errors.region"
                    :stack="narrow"
                >
                    <SelectMenu
                        v-if="regionOptions.length"
                        id="app-lb-region"
                        v-model="region"
                        :options="regionOptions"
                        :placeholder="$t('Pick a region')"
                        :disabled="locked"
                        class="h-[30px] w-[220px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                    />
                    <div v-else class="dash-field w-[220px]">
                        <input
                            id="app-lb-region"
                            v-model="region"
                            type="text"
                            maxlength="80"
                            class="font-ui-mono text-[12.5px]"
                            spellcheck="false"
                            autocomplete="off"
                            :disabled="locked"
                        />
                    </div>
                </SettingsRow>
                <SettingsRow
                    :label="$t('Protocol')"
                    :hint="
                        protocol === 'http'
                            ? $t('The load balancer reads each request.')
                            : $t(
                                  'The load balancer passes connections through as they are.',
                              )
                    "
                    :error="errors.protocol"
                    :stack="narrow"
                >
                    <FilterPills
                        v-model="protocol"
                        :options="protocolOptions"
                        :label="$t('Protocol')"
                        :inert="locked || undefined"
                        :class="{ 'opacity-60': locked }"
                    />
                </SettingsRow>
            </template>

            <!-- External or your own -->
            <template v-if="driver === 'external'">
                <p
                    v-if="loadBalancer.setting.driver !== 'external'"
                    class="border-b-[0.5px] border-edge-tabs py-2.5 text-[12.5px]/[18px] text-fg-muted"
                >
                    {{
                        $t(
                            'Save to see each machine’s address and configs to copy.',
                        )
                    }}
                </p>
                <template v-else>
                    <SettingsRow
                        :label="$t('Health check')"
                        :hint="
                            $t(
                                'Your load balancer should expect :status from it.',
                                {
                                    status: String(
                                        savedDetails.expectedStatus ?? 200,
                                    ),
                                },
                            )
                        "
                        :stack="narrow"
                    >
                        <span
                            class="font-ui-mono text-[12.5px] text-fg-primary"
                            >{{ savedDetails.healthPath ?? '/' }}</span
                        >
                    </SettingsRow>
                    <div
                        class="flex flex-col gap-2 border-b-[0.5px] border-edge-tabs py-2.5"
                    >
                        <div class="flex items-center gap-2">
                            <FilterPills
                                v-model="configTab"
                                :options="configTabs"
                                :label="$t('Config')"
                            />
                            <span class="grow" />
                            <DashButton
                                size="sm"
                                icon="copy"
                                :label="$t('Copy')"
                                :disabled="!configText"
                                @click="copy(configText)"
                            />
                        </div>
                        <template v-if="configTab === 'dns'">
                            <p
                                v-if="!savedDetails.dnsRecords?.length"
                                class="text-[12.5px]/[18px] text-fg-muted"
                            >
                                {{
                                    $t(
                                        'No machine has a public address to point a record at yet.',
                                    )
                                }}
                            </p>
                            <DashTable
                                v-else
                                class="rounded-[8px] border-[0.5px] border-edge-row"
                            >
                                <template #head>
                                    <DashTh :width="70" first>{{
                                        $t('Type')
                                    }}</DashTh>
                                    <DashTh fill>{{ $t('Name') }}</DashTh>
                                    <DashTh :width="150">{{
                                        $t('Value')
                                    }}</DashTh>
                                    <DashTh :width="80" class="border-r-0!">{{
                                        $t('Weight')
                                    }}</DashTh>
                                </template>
                                <DashTr
                                    v-for="record in savedDetails.dnsRecords"
                                    :key="`${record.type}-${record.value}`"
                                >
                                    <DashTd first>
                                        <span
                                            class="font-ui-mono text-[12px]/4 text-fg-primary"
                                            >{{ record.type }}</span
                                        >
                                    </DashTd>
                                    <DashTd>
                                        <span class="flex min-w-0 flex-col">
                                            <span
                                                class="truncate font-ui-mono text-[12px]/4 text-fg-primary"
                                                >{{ record.name }}</span
                                            >
                                            <span
                                                class="text-[12px]/4 text-fg-muted"
                                                >{{ record.machine }}</span
                                            >
                                        </span>
                                    </DashTd>
                                    <DashTd>
                                        <span
                                            class="font-ui-mono text-[12px]/4 text-fg-primary"
                                            >{{ record.value }}</span
                                        >
                                    </DashTd>
                                    <DashTd>
                                        <span
                                            class="font-ui-mono text-[12px]/4 text-fg-secondary"
                                            >{{ record.weight }}</span
                                        >
                                    </DashTd>
                                </DashTr>
                            </DashTable>
                        </template>
                        <pre
                            v-else
                            class="max-h-[280px] overflow-auto rounded-[8px] border-[0.5px] border-edge-row bg-surface-well px-3 py-2.5 font-ui-mono text-[12px]/[18px] text-fg-primary"
                            >{{ configText }}</pre>
                    </div>
                </template>
            </template>

            <div
                v-if="canManage"
                class="flex items-center justify-end gap-2 py-2.5"
            >
                <DashButton
                    v-if="configured && loadBalancer.enabled"
                    size="sm"
                    :label="$t('Sync now')"
                    :loading="syncing"
                    :disabled="saving || !online"
                    @click="sync"
                />
                <DashButton
                    size="sm"
                    variant="primary"
                    :label="$t('Save load balancer')"
                    :loading="saving"
                    :disabled="
                        !dirty ||
                        !online ||
                        syncing ||
                        !loadBalancer.enabled ||
                        !chosen?.usable
                    "
                    @click="save"
                />
            </div>
        </div>

        <!-- Live origins -->
        <DashTable
            v-if="loadBalancer.origins.length"
            class="border-t-[0.5px] border-edge-row"
        >
            <template #head>
                <DashTh icon="machines-fill" :width="160" first>{{
                    $t('Machine')
                }}</DashTh>
                <DashTh icon="globe-fill" fill>{{
                    $t('Address or tunnel')
                }}</DashTh>
                <DashTh icon="layers-fill" :width="100">{{
                    $t('Copies')
                }}</DashTh>
                <DashTh :width="80">{{ $t('Weight') }}</DashTh>
                <DashTh icon="activity-fill" :width="120" class="border-r-0!">{{
                    $t('Status')
                }}</DashTh>
            </template>
            <DashTr
                v-for="origin in loadBalancer.origins"
                :key="origin.machineId"
            >
                <DashTd first>
                    <span class="flex min-w-0 flex-col">
                        <span
                            class="truncate text-[12.5px]/[18px] text-fg-primary"
                            >{{ origin.machineName }}</span
                        >
                        <span
                            v-if="origin.isEntry"
                            class="text-[12px]/4 text-fg-muted"
                            >{{ $t('Entry machine') }}</span
                        >
                    </span>
                </DashTd>
                <DashTd>
                    <span
                        class="truncate font-ui-mono text-[12px]/4 text-fg-secondary"
                        >{{
                            origin.address ??
                            origin.tunnelTarget ??
                            origin.wireguardIp ??
                            $t('No address')
                        }}</span
                    >
                </DashTd>
                <DashTd>
                    <span class="text-[12.5px]/[18px] text-fg-secondary">{{
                        copies(origin.replicas)
                    }}</span>
                </DashTd>
                <DashTd>
                    <span
                        class="font-ui-mono text-[12px]/4 text-fg-secondary"
                        >{{ weight(origin.weight) }}</span
                    >
                </DashTd>
                <DashTd>
                    <StatusBadge
                        :status="origin.healthy ? 'live' : 'down'"
                        :label="
                            origin.healthy ? $t('Serving') : $t('Not reporting')
                        "
                    />
                </DashTd>
            </DashTr>
        </DashTable>
    </DashTray>
</template>
