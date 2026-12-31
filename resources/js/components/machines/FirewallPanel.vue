<script setup lang="ts">
import FigureStrip from '@/components/dash/FigureStrip.vue';
import type { Figure } from '@/components/dash/FigureStrip.vue';
import SideRail from '@/components/workspace/SideRail.vue';
import { trans } from 'laravel-vue-i18n';
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import type {
    FirewallExposure,
    FirewallView,
} from '@/components/machines/machines';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import { SelectMenu } from '@/components/ui/select';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { describe, errorMessage, jobReason } from '@/lib/errors';
import { toast } from '@/lib/toast';
import { workspacePath } from '@/lib/workspaceRoute';

const props = defineProps<{
    machineId: number;
    machineName: string;
    firewall: FirewallView | null;
    warnings: string[];
    canManage: boolean;
    online: boolean;
}>();

type Port = FirewallView['ports'][number];
type Tone = 'neutral' | 'good' | 'warn' | 'bad';

const exposures: Record<
    FirewallExposure | 'bound',
    { label: string; tone: Tone }
> = {
    open: { label: trans('Open to the internet'), tone: 'neutral' },
    restricted: { label: trans('Some addresses only'), tone: 'good' },
    blocked: { label: trans('Closed by the firewall'), tone: 'good' },
    docker: { label: trans('Published by Docker'), tone: 'warn' },
    unknown: { label: trans('May be open'), tone: 'warn' },
    bound: { label: trans('Listening publicly'), tone: 'neutral' },
};

const toneText: Record<Tone, string> = {
    neutral: 'text-fg-secondary',
    good: 'text-status-live',
    warn: 'text-status-pending',
    bad: 'text-status-down',
};

const toneDot: Record<Tone, string> = {
    neutral: 'bg-fg-faint',
    good: 'bg-status-live',
    warn: 'bg-status-pending',
    bad: 'bg-status-down',
};

function reachable(port: Port): boolean {
    return ['open', 'docker', 'unknown', null].includes(port.exposure);
}

function exposure(port: Port): { label: string; tone: Tone } {
    const found = exposures[port.exposure ?? 'bound'];

    return port.what && reachable(port) ? { ...found, tone: 'bad' } : found;
}

const ports = computed(() => props.firewall?.ports ?? []);
const hasReasons = computed(() => ports.value.some((p) => p.because));
const rules = computed(() =>
    props.firewall?.supported ? props.firewall.rules : [],
);

const counts = computed(() => ({
    open: ports.value.filter(reachable).length,
    restricted: ports.value.filter((p) => p.exposure === 'restricted').length,
    closed: ports.value.filter((p) => p.exposure === 'blocked').length,
    databases: ports.value.filter((p) => p.what && reachable(p)).length,
}));

/** Why the firewall can't be trusted to block anything, or null when it does. */
const problem = computed((): string | null => {
    const f = props.firewall;
    if (!f) return null;
    if (!f.supported) {
        return trans(
            ':unavailable Until then, every port listening publicly is shown as reachable.',
            { unavailable: String(f.unavailable ?? '') },
        );
    }
    if (!f.installed || !f.active || f.backend === 'none') {
        return f.unavailable ?? trans('No firewall is on.');
    }
    if (f.defaultIncoming === null) {
        return (
            f.notes[0] ??
            trans('Couldn’t read :backend’s rules.', {
                backend: String(f.backend),
            })
        );
    }
    if (f.defaultIncoming === 'allow') {
        return trans(
            f.backend === 'ufw'
                ? ':backend is on and allows incoming connections unless a rule says otherwise.'
                : ':backend allows incoming connections unless a rule says otherwise.',
            { backend: String(f.backend ?? '') },
        );
    }

    return null;
});

const state = computed(() => {
    const f = props.firewall;
    if (!f?.supported) return { text: '–', tone: 'text-fg-muted' };
    if (f.backend === 'none') {
        return { text: trans('None set'), tone: 'text-status-pending' };
    }
    if (!f.installed) {
        return { text: trans('Not installed'), tone: 'text-status-pending' };
    }

    return f.active
        ? { text: trans('On'), tone: 'text-status-live' }
        : { text: trans('Off'), tone: 'text-status-pending' };
});

const incoming = computed(() => {
    const f = props.firewall;
    if (f?.supported && (!f.installed || !f.active || f.backend === 'none')) {
        return { text: trans('Allowed'), tone: 'text-status-pending' };
    }
    switch (f?.defaultIncoming) {
        case 'deny':
        case 'reject':
            return { text: trans('Blocked'), tone: 'text-fg-primary' };
        case 'limit':
            return { text: trans('Rate limited'), tone: 'text-status-pending' };
        case 'allow':
            return { text: trans('Allowed'), tone: 'text-status-pending' };
        default:
            return { text: '–', tone: 'text-fg-muted' };
    }
});

const verdicts: Record<FirewallView['rules'][number]['verdict'], string> = {
    allow: trans('Allow'),
    limit: trans('Limit'),
    deny: trans('Deny'),
    reject: trans('Reject'),
};

const notes = computed(() => {
    const f = props.firewall;
    const list: { text: string; warn: boolean }[] = [];
    if (f?.unreadable) {
        list.push({
            warn: f.ports.some((p) => p.exposure === 'unknown'),
            text:
                f.unreadable === 1
                    ? trans(
                          '1 rule depends on a network interface or another chain that ServerOS doesn’t check. Ports that rule could open show as “May be open”.',
                      )
                    : trans(
                          ':unreadable rules depend on a network interface or another chain that ServerOS doesn’t check. Ports those rules could open show as “May be open”.',
                          { unreadable: String(f.unreadable) },
                      ),
        });
    }
    // The notice above already says the first note when the rules couldn't be read.
    const said = problem.value === f?.notes[0] ? f?.notes[0] : undefined;
    for (const note of [
        ...(f?.notes ?? []).filter((n) => n !== said),
        ...props.warnings,
    ]) {
        list.push({ text: note, warn: false });
    }

    return list;
});

const canChange = computed(
    () => props.canManage && props.online && props.firewall?.supported === true,
);

const busy = ref<string | null>(null);
let poll: ReturnType<typeof setTimeout> | undefined;
onBeforeUnmount(() => clearTimeout(poll));

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function change(
    action: 'open' | 'close',
    port: number,
    proto: string,
): Promise<void> {
    if (busy.value) return;
    const key = `${port}/${proto}`;
    busy.value = key;

    try {
        const response = await fetch(
            workspacePath(`/machines/${props.machineId}/firewall`),
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({ action, port, proto }),
            },
        );
        const body = await response.json().catch(() => ({}));
        if (response.status !== 202) {
            throw new Error(describe(response.status, body));
        }
        await follow(body.jobId, key, action);
    } catch (e) {
        toast.error(errorMessage(e));
    } finally {
        busy.value = null;
    }
}

function follow(
    jobId: string,
    key: string,
    action: 'open' | 'close',
): Promise<void> {
    let tries = 0;

    return new Promise((resolve, reject) => {
        const check = async () => {
            try {
                const response = await fetch(
                    workspacePath(
                        `/machines/${props.machineId}/firewall/${jobId}`,
                    ),
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                    },
                );
                const job = await response.json();
                if (job.state === 'succeeded') {
                    toast.success(
                        action === 'open'
                            ? trans(':key is open to the internet.', {
                                  key: String(key),
                              })
                            : trans(':key is closed to the internet.', {
                                  key: String(key),
                              }),
                    );
                    router.reload({
                        only: ['machine'],
                        onFinish: () => resolve(),
                    });

                    return;
                }
                if (
                    [
                        'failed',
                        'refused',
                        'timed_out',
                        'cancelled',
                        'stale',
                    ].includes(job.state)
                ) {
                    setTimeout(
                        () => router.reload({ only: ['machine'] }),
                        8000,
                    );
                    reject(
                        new Error(
                            jobReason(
                                job.error,
                                trans('The machine didn’t change :key.', {
                                    key: String(key),
                                }),
                            ),
                        ),
                    );

                    return;
                }
                if (++tries >= 60) {
                    reject(
                        new Error(
                            'The machine is taking a while. The change will show here when it’s done.',
                        ),
                    );

                    return;
                }
                poll = setTimeout(check, 1500);
            } catch (e) {
                reject(e);
            }
        };
        poll = setTimeout(check, 1000);
    });
}

const closing = ref<Port | null>(null);
const closeOpen = computed({
    get: () => closing.value !== null,
    set: (value) => {
        if (!value) closing.value = null;
    },
});

function confirmClose(): void {
    const port = closing.value;
    closing.value = null;
    if (port) void change('close', port.port, port.proto);
}

function closeRefusal(port: Port): string | null {
    if (port.ssh) return trans('SSH stays open so nobody gets locked out.');
    if (port.exposure === 'docker') {
        return trans(
            'Docker publishes this port, so the firewall can’t close it. Publish it on 127.0.0.1 instead.',
        );
    }

    return props.firewall?.unavailable ?? null;
}

const changing = ref(false);
const customPort = ref<number | null>(null);
const customProto = ref('tcp');
const customValid = computed(
    () =>
        customPort.value !== null &&
        Number.isInteger(customPort.value) &&
        customPort.value >= 1 &&
        customPort.value <= 65535,
);

function openCustom(): void {
    if (!customValid.value) return;
    changing.value = false;
    void change('open', customPort.value as number, customProto.value);
}

function closeCustom(): void {
    if (!customValid.value) return;
    const port = customPort.value as number;
    const listening = props.firewall?.ports.find(
        (p) => p.port === port && p.proto === customProto.value,
    );
    const candidate = listening ?? {
        port,
        proto: customProto.value,
        process: null,
        exposure: null,
        because: null,
        what: null,
        ssh: port === 22,
    };
    const refusal = closeRefusal(candidate);
    if (refusal) {
        toast.error(refusal);

        return;
    }
    changing.value = false;
    closing.value = candidate;
}

const RULES_SHOWN = 8;
const allRules = ref(false);
const shownRules = computed(() =>
    allRules.value ? rules.value : rules.value.slice(0, RULES_SHOWN),
);

const { isNew } = useDashboardDesign();

// What the firewall does, then what can be reached through it.
const figures = computed<Figure[]>(() => {
    const f = props.firewall;
    const list: Figure[] = [];
    if (f?.supported) {
        const added = f.rules.filter((rule) => rule.managed).length;
        list.push(
            {
                key: 'state',
                label: trans('Firewall'),
                value: state.value.text,
                tone: state.value.tone,
                detail: f.backend && f.backend !== 'none' ? f.backend : null,
            },
            {
                key: 'incoming',
                label: trans('Incoming'),
                value: incoming.value.text,
                tone: incoming.value.tone,
                title: trans('When no rule matches'),
            },
            {
                key: 'rules',
                label: trans('Rules'),
                value: f.rules.length,
                detail: added
                    ? trans(':count added by ServerOS', {
                          count: String(added),
                      })
                    : null,
            },
        );
    }
    if (ports.value.length) {
        list.push(
            {
                key: 'open',
                label: trans('Open ports'),
                value: counts.value.open,
            },
            {
                key: 'restricted',
                label: trans('Some addresses'),
                value: counts.value.restricted,
            },
            {
                key: 'closed',
                label: trans('Closed ports'),
                value: counts.value.closed,
            },
            {
                key: 'databases',
                label: trans('Databases open'),
                value: counts.value.databases,
                tone: counts.value.databases ? 'text-status-down' : undefined,
            },
        );
    }

    return list;
});
</script>

<template>
    <div class="flex min-h-full flex-col" :class="{ 'xl:flex-row': !isNew }">
        <div class="flex min-w-0 flex-col gap-3 px-6 py-4 xl:flex-1">
            <div
                v-if="problem"
                class="flex items-start gap-2.5 rounded-[10px] border-[0.5px] border-[rgba(245,168,51,0.22)] bg-[rgba(245,168,51,0.07)] px-[18px] py-3 text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                role="status"
            >
                <FilledIcon
                    name="info-fill"
                    :size="15"
                    class="mt-[3px] shrink-0 text-status-pending"
                />
                <p>{{ problem }}</p>
            </div>

            <FigureStrip
                v-if="isNew && figures.length"
                icon="lock-fill"
                :label="$t('Firewall')"
                :figures="figures"
            />
            <p
                v-for="note in isNew ? notes : []"
                :key="note.text"
                class="px-1 text-[12px]/[18px] tracking-[-0.005em]"
                :class="note.warn ? 'text-status-pending' : 'text-fg-muted'"
            >
                {{ note.text }}
            </p>

            <DashTray
                icon="lock-fill"
                :title="$t('Listening ports')"
                guide="/guides/firewall"
                :guide-label="$t('What do these mean?')"
                :meta="
                    ports.length && !isNew
                        ? $t(':open of :total open to the internet', {
                              open: String(counts.open),
                              total: String(ports.length),
                          })
                        : null
                "
                panel-class="px-[18px] pt-2 pb-1"
            >
                <template v-if="canChange" #actions>
                    <DashButton
                        size="sm"
                        icon="plus-fill"
                        :label="$t('Open or close a port')"
                        :disabled="busy !== null"
                        @click="changing = true"
                    />
                </template>

                <div v-if="ports.length" class="overflow-x-auto">
                    <div class="flex min-w-[640px] flex-col">
                        <div
                            class="flex h-8 items-center gap-3 border-b-[0.5px] border-edge-tabs text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                        >
                            <span class="w-[96px] shrink-0">{{
                                $t('Port')
                            }}</span>
                            <span
                                :class="
                                    hasReasons
                                        ? 'w-[150px] shrink-0'
                                        : 'min-w-0 flex-1'
                                "
                                >{{ $t('Program') }}</span
                            >
                            <span v-if="hasReasons" class="min-w-0 flex-1">{{
                                $t('Because of')
                            }}</span>
                            <span class="w-[172px] shrink-0">{{
                                $t('From the internet')
                            }}</span>
                            <span v-if="canChange" class="w-[64px] shrink-0" />
                        </div>

                        <div
                            v-for="port in ports"
                            :key="`${port.port}/${port.proto}`"
                            class="flex h-[46px] items-center gap-3 border-b-[0.5px] border-edge-tabs last:border-b-0"
                        >
                            <span
                                class="w-[96px] shrink-0 font-ui-mono text-[12.5px]/5 text-fg-primary tabular-nums"
                                >{{ port.port
                                }}<span class="text-fg-faint"
                                    >/{{ port.proto }}</span
                                ></span
                            >
                            <span
                                class="flex items-baseline gap-1.5"
                                :class="
                                    hasReasons
                                        ? 'w-[150px] shrink-0'
                                        : 'min-w-0 flex-1'
                                "
                            >
                                <span
                                    class="truncate text-[13px]/5 tracking-[-0.005em] text-fg-primary"
                                    >{{
                                        port.what ??
                                        port.process ??
                                        $t('Unknown process')
                                    }}</span
                                >
                                <span
                                    v-if="port.what && port.process"
                                    class="truncate font-ui-mono text-[11px] text-fg-faint"
                                    >{{ port.process }}</span
                                >
                            </span>
                            <span
                                v-if="hasReasons"
                                class="min-w-0 flex-1 truncate text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                                :title="port.because ?? undefined"
                                >{{ port.because ?? '–' }}</span
                            >
                            <span
                                class="flex w-[172px] shrink-0 items-center gap-2 text-[13px]/5 tracking-[-0.005em]"
                                :class="toneText[exposure(port).tone]"
                            >
                                <span
                                    class="size-1.5 shrink-0 rounded-full"
                                    :class="toneDot[exposure(port).tone]"
                                    aria-hidden="true"
                                />
                                <span class="truncate">{{
                                    exposure(port).label
                                }}</span>
                            </span>
                            <span
                                v-if="canChange"
                                class="flex w-[64px] shrink-0 justify-end"
                            >
                                <DashButton
                                    v-if="
                                        port.exposure === 'blocked' ||
                                        port.exposure === 'restricted'
                                    "
                                    size="sm"
                                    :label="$t('Open')"
                                    :loading="
                                        busy === `${port.port}/${port.proto}`
                                    "
                                    :disabled="busy !== null"
                                    @click="
                                        change('open', port.port, port.proto)
                                    "
                                />
                                <DashButton
                                    v-else
                                    size="sm"
                                    :label="$t('Close')"
                                    :loading="
                                        busy === `${port.port}/${port.proto}`
                                    "
                                    :disabled="
                                        busy !== null ||
                                        closeRefusal(port) !== null
                                    "
                                    :title="closeRefusal(port) ?? undefined"
                                    @click="closing = port"
                                />
                            </span>
                        </div>
                    </div>
                </div>
                <p
                    v-else
                    class="py-5 text-center text-[13px]/5 tracking-[-0.005em] text-fg-muted"
                >
                    {{ $t('Nothing is listening beyond the machine itself.') }}
                </p>
            </DashTray>

            <DashTray
                v-if="rules.length"
                icon="table-fill"
                :title="$t('Rules')"
                guide="/guides/firewall#rules"
                :guide-label="$t('How rules work')"
                :meta="
                    $t('In the order :backend checks them', {
                        backend: String(firewall?.backend ?? ''),
                    })
                "
                panel-class="px-[18px] pt-1 pb-1"
            >
                <div class="overflow-x-auto">
                    <div class="flex min-w-[560px] flex-col">
                        <div
                            v-for="(rule, index) in shownRules"
                            :key="index"
                            class="flex min-h-[42px] items-center gap-3 border-b-[0.5px] border-edge-tabs py-2 last:border-b-0"
                        >
                            <span
                                class="w-5 shrink-0 text-right text-[12px]/4 text-fg-faint tabular-nums"
                                >{{ index + 1 }}</span
                            >
                            <span
                                class="min-w-0 flex-1 font-ui-mono text-[12px]/5 break-all text-fg-primary"
                                >{{ rule.text }}</span
                            >
                            <span
                                class="flex shrink-0 items-center gap-1.5 text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                            >
                                <span
                                    v-if="rule.managed"
                                    class="flex h-5 items-center rounded-[6px] border-[0.5px] border-edge-card bg-surface-badge px-1.5"
                                    >{{ $t('Added by ServerOS') }}</span
                                >
                                <span
                                    v-if="rule.ipv6"
                                    class="flex h-5 items-center rounded-[6px] border-[0.5px] border-edge-card bg-surface-badge px-1.5"
                                    >{{ $t('IPv6 only') }}</span
                                >
                                <span
                                    v-if="rule.opaque"
                                    class="flex h-5 items-center rounded-[6px] border-[0.5px] border-[rgba(245,168,51,0.3)] bg-[rgba(245,168,51,0.08)] px-1.5 text-status-pending"
                                    :title="
                                        $t(
                                            'This rule depends on a network interface or another chain that ServerOS doesn’t check, so ServerOS can’t tell which connections it allows. ServerOS never changes it, and ports it could open show as “May be open”.',
                                        )
                                    "
                                    >{{ $t('Partly checked') }}</span
                                >
                            </span>
                            <span
                                class="w-[52px] shrink-0 text-right text-[13px]/5 tracking-[-0.005em]"
                                :class="
                                    rule.verdict === 'allow' ||
                                    rule.verdict === 'limit'
                                        ? 'text-fg-secondary'
                                        : 'text-fg-muted'
                                "
                                >{{ verdicts[rule.verdict] }}</span
                            >
                        </div>
                    </div>
                </div>
                <button
                    v-if="rules.length > RULES_SHOWN"
                    type="button"
                    class="flex h-9 w-full cursor-pointer items-center justify-center border-t-[0.5px] border-edge-tabs text-[12.5px]/4 tracking-[-0.005em] text-fg-tertiary hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :aria-expanded="allRules"
                    @click="allRules = !allRules"
                >
                    {{
                        allRules
                            ? $t('Show fewer')
                            : $t('Show all :count rules', {
                                  count: String(rules.length),
                              })
                    }}
                </button>
            </DashTray>
        </div>

        <SideRail v-if="!isNew">
            <section
                v-if="firewall?.supported || !firewall"
                class="flex flex-col gap-2.5"
            >
                <h2
                    class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                >
                    {{ $t('Firewall') }}
                </h2>
                <template v-if="firewall?.supported">
                    <div
                        v-for="row in [
                            {
                                key: 'backend',
                                label: $t('Uses'),
                                detail: $t('Set in daemon.toml'),
                                value:
                                    firewall.backend === 'none'
                                        ? $t('Nothing')
                                        : (firewall.backend ?? '–'),
                                tone: 'text-fg-primary',
                            },
                            {
                                key: 'state',
                                label: $t('State'),
                                detail: $t('Whether it filters anything'),
                                value: state.text,
                                tone: state.tone,
                            },
                            {
                                key: 'incoming',
                                label: $t('Incoming'),
                                detail: $t('When no rule matches'),
                                value: incoming.text,
                                tone: incoming.tone,
                            },
                            {
                                key: 'rules',
                                label: $t('Rules'),
                                detail:
                                    firewall.rules.filter((r) => r.managed)
                                        .length === 1
                                        ? $t('1 added by ServerOS')
                                        : $t(':count added by ServerOS', {
                                              count: String(
                                                  firewall.rules.filter(
                                                      (r) => r.managed,
                                                  ).length,
                                              ),
                                          }),
                                value: String(firewall.rules.length),
                                tone: 'text-fg-primary tabular-nums',
                            },
                        ]"
                        :key="row.key"
                        class="flex items-center gap-2.5"
                    >
                        <span class="flex min-w-0 flex-1 flex-col">
                            <span
                                class="text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                                >{{ row.label }}</span
                            >
                            <span
                                class="text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                                >{{ row.detail }}</span
                            >
                        </span>
                        <span
                            class="text-[13px]/5 tracking-[-0.005em]"
                            :class="row.tone"
                            >{{ row.value }}</span
                        >
                    </div>
                </template>
                <p
                    v-else
                    class="text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                >
                    {{
                        $t('Shows up after :name’s first scan.', {
                            name: machineName,
                        })
                    }}
                </p>
            </section>

            <section v-if="ports.length" class="flex flex-col gap-2.5">
                <h2
                    class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                >
                    {{ $t('From the internet') }}
                </h2>
                <div
                    class="grid grid-cols-2 overflow-hidden rounded-[7px] border-[0.5px] border-edge-card bg-surface-field shadow-field"
                >
                    <span
                        v-for="(cell, index) in [
                            {
                                label: $t('Open ports'),
                                value: counts.open,
                                tone: 'text-fg-primary',
                            },
                            {
                                label: $t('Some addresses'),
                                value: counts.restricted,
                                tone: 'text-fg-primary',
                            },
                            {
                                label: $t('Closed ports'),
                                value: counts.closed,
                                tone: 'text-fg-primary',
                            },
                            {
                                label: $t('Databases open'),
                                value: counts.databases,
                                tone: counts.databases
                                    ? 'text-status-down'
                                    : 'text-fg-primary',
                            },
                        ]"
                        :key="index"
                        class="flex flex-col px-2.5 py-2"
                        :class="[
                            index % 2 === 1
                                ? 'border-l-[0.5px] border-edge-card'
                                : '',
                            index > 1
                                ? 'border-t-[0.5px] border-edge-card'
                                : '',
                        ]"
                    >
                        <span
                            class="text-[12px]/4 tracking-[-0.005em] text-fg-muted"
                            >{{ cell.label }}</span
                        >
                        <span
                            class="text-[15px]/5 font-medium tracking-[-0.01em] tabular-nums"
                            :class="cell.tone"
                            >{{ cell.value }}</span
                        >
                    </span>
                </div>
                <p class="text-[12px]/4 tracking-[-0.005em] text-fg-muted">
                    {{
                        $t(
                            'Ports listening beyond :name itself, as of its last scan.',
                            { name: machineName },
                        )
                    }}
                </p>
            </section>

            <section v-if="notes.length" class="flex flex-col gap-2">
                <h2
                    class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                >
                    {{ $t('Notes') }}
                </h2>
                <p
                    v-for="note in notes"
                    :key="note.text"
                    class="text-[12px]/[18px] tracking-[-0.005em]"
                    :class="note.warn ? 'text-status-pending' : 'text-fg-muted'"
                >
                    {{ note.text }}
                </p>
            </section>
        </SideRail>

        <Dialog v-model:open="changing">
            <DialogContent
                class="workspace-panel ds-modal gap-0 !rounded-[12px] p-0 font-ui text-fg-primary sm:max-w-md"
                :show-close-button="false"
            >
                <form @submit.prevent="openCustom">
                    <div class="flex flex-col gap-1 px-5 pt-[18px] pb-4">
                        <DialogTitle
                            class="text-[16px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                            >{{
                                $t('Open or close a port on :name', {
                                    name: machineName,
                                })
                            }}</DialogTitle
                        >
                        <DialogDescription
                            class="text-[13px]/5 text-fg-tertiary"
                        >
                            {{
                                $t(
                                    'ServerOS changes :backend’s rules, then reads them again to check the port changed.',
                                    {
                                        backend: String(
                                            firewall?.backend ?? '',
                                        ),
                                    },
                                )
                            }}
                        </DialogDescription>
                    </div>
                    <div class="flex flex-col gap-3 px-5 pb-5">
                        <div class="flex flex-wrap gap-1.5">
                            <button
                                v-for="preset in firewall?.presets ?? []"
                                :key="preset.label"
                                type="button"
                                class="flex h-7 cursor-pointer items-center gap-1.5 rounded-[7px] border-[0.5px] px-2.5 text-[12.5px]/4 tracking-[-0.005em] focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                :class="
                                    customPort === preset.port &&
                                    customProto === preset.proto
                                        ? 'border-fg-tertiary bg-surface-hover text-fg-primary'
                                        : 'border-edge-card bg-surface-field text-fg-secondary shadow-field hover:text-fg-primary'
                                "
                                @click="
                                    customPort = preset.port;
                                    customProto = preset.proto;
                                "
                            >
                                {{ preset.label }}
                                <span class="font-ui-mono text-fg-faint">{{
                                    preset.port
                                }}</span>
                            </button>
                        </div>
                        <div class="flex gap-2">
                            <label class="dash-field flex-1">
                                <span class="sr-only">{{ $t('Port') }}</span>
                                <input
                                    v-model.number="customPort"
                                    type="number"
                                    min="1"
                                    max="65535"
                                    :placeholder="$t('Port, like 8080')"
                                    class="font-ui-mono tabular-nums"
                                />
                            </label>
                            <SelectMenu
                                v-model="customProto"
                                :aria-label="$t('Protocol')"
                                :options="[
                                    { value: 'tcp', label: $t('tcp') },
                                    { value: 'udp', label: $t('udp') },
                                ]"
                                class="h-8 w-[96px] rounded-[7px] border-[0.5px] border-edge-card bg-surface-field pr-[9px] pl-2.5 text-[13px]/5 text-fg-primary shadow-field"
                            />
                        </div>
                    </div>
                    <div
                        class="flex items-center justify-end gap-2 border-t-[0.5px] border-edge bg-surface-card-footer py-3 pr-4 pl-5"
                    >
                        <DashButton
                            :label="$t('Close port')"
                            :disabled="
                                !customValid ||
                                busy !== null ||
                                !!firewall?.unavailable
                            "
                            :title="firewall?.unavailable ?? undefined"
                            @click="closeCustom"
                        />
                        <DashButton
                            type="submit"
                            variant="primary"
                            :label="$t('Open port')"
                            :disabled="!customValid || busy !== null"
                        />
                    </div>
                </form>
            </DialogContent>
        </Dialog>

        <Dialog v-model:open="closeOpen">
            <DialogContent
                class="workspace-panel ds-modal gap-0 !rounded-[12px] p-0 font-ui text-fg-primary sm:max-w-md"
                :show-close-button="false"
            >
                <div class="flex flex-col gap-1 px-5 pt-[18px] pb-4">
                    <DialogTitle
                        class="text-[16px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                        >{{
                            $t('Close :port/:proto on :machineName?', {
                                port: String(closing?.port ?? ''),
                                proto: String(closing?.proto ?? ''),
                                machineName,
                            })
                        }}</DialogTitle
                    >
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'Anything that reaches :value from outside this machine is cut off: other servers, your own computer, visitors. Programs on the machine itself can still connect.',
                                {
                                    value:
                                        closing?.what ??
                                        closing?.process ??
                                        'it',
                                },
                            )
                        }}
                    </DialogDescription>
                </div>
                <div
                    class="flex items-center justify-end gap-2 border-t-[0.5px] border-edge bg-surface-card-footer py-3 pr-4 pl-5"
                >
                    <DashButton :label="$t('Cancel')" @click="closing = null" />
                    <DashButton
                        variant="danger"
                        :label="$t('Close port')"
                        @click="confirmClose"
                    />
                </div>
            </DialogContent>
        </Dialog>
    </div>
</template>
