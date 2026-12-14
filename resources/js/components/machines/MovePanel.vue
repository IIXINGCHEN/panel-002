<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import FieldSelect from '@/components/machines/settings/FieldSelect.vue';
import type { FieldOption } from '@/components/machines/settings/FieldSelect.vue';
import SettingsRow from '@/components/machines/settings/SettingsRow.vue';
import { errorMessage, failIfBad } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { workspacePath } from '@/lib/workspaceRoute';
import FilledIcon from '@/components/icons/FilledIcon.vue';

type Verdict = {
    ready: boolean;
    blocking: string[];
    warnings: string[];
};

type Mode = 'machine' | 'apps';

// What moving only the apps would take, what moving the whole machine
// would, and which of the two the check offers first.
type Check = Verdict & {
    apps: { name: string; source: string; domains: string[]; data: string[] }[];
    machine: Verdict;
    mode: Mode;
};

// A whole machine's copy and switch-over.
type Clone = {
    step: string;
    progress: number | null;
    phase: string | null;
    copied: { bytes: number | null; files: number | null } | null;
    lastCopy: { bytes: number | null; files: number | null } | null;
    stopped: number;
    swapped: boolean;
    backBy: string | null;
    oldName: string;
    domains: { tunnel: boolean; cloudflare: string[]; manual: string[] } | null;
};

export type Move = {
    id: number;
    mode: Mode;
    state: string;
    round: number;
    error: string | null;
    from: { id: number; name: string; address: string | null };
    to: { id: number; name: string; address: string | null };
    domains: string[];
    stopped: number;
    firewall: { rule: string; state: string; error: string | null }[];
    tunnel: string | null;
    asksTunnelToken: boolean;
    clone: Clone | null;
    startedAt: string | null;
    apps: {
        name: string;
        state: string;
        error: string | null;
        copies: {
            container: string;
            method: string;
            state: string;
            bytes: number | null;
            error: string | null;
        }[];
    }[];
    can: {
        switch: boolean;
        rollBack: boolean;
        finish: boolean;
        cancel: boolean;
        retry: boolean;
    };
};

type Step = 'switch' | 'rollback' | 'finish' | 'cancel' | 'retry';

const props = defineProps<{
    machineId: number;
    machineName: string;
    targets: { id: number; name: string }[];
    move: Move | null;
    // Whether this panel starts moves (SERVEROS_MOVES); one under way carries on either way.
    enabled: boolean;
}>();

const target = ref<number | null>(props.targets[0]?.id ?? null);
const check = ref<Check | null>(null);
// The whole machine when it can move, or only the apps ServerOS deployed.
const mode = ref<Mode>('machine');
const current = ref<Move | null>(props.move);
const busy = ref(false);
const checking = ref(false);
const problem = ref<string | null>(null);
const confirming = ref<'start' | Step | null>(null);
// The source's Cloudflare Tunnel token, asked for at the switch-over.
const tunnelToken = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;

const options = computed<FieldOption<number | null>[]>(() =>
    props.targets.map((machine) => ({
        value: machine.id,
        label: machine.name,
    })),
);
const targetName = computed(
    () =>
        props.targets.find((machine) => machine.id === target.value)?.name ??
        '',
);
const modes = computed<FilterPill<Mode>[]>(() => [
    { value: 'machine', label: trans('The whole machine') },
    { value: 'apps', label: trans('Only its apps') },
]);
// What the chosen kind of move would take.
const chosen = computed<Verdict | null>(() =>
    check.value === null
        ? null
        : mode.value === 'machine'
          ? check.value.machine
          : check.value,
);
const moving = computed(
    () =>
        current.value !== null &&
        [
            'copying',
            'ready',
            'switching',
            'switched',
            'rolling_back',
            'failed',
        ].includes(current.value.state),
);
// A move still at work, or a cancelled one still clearing the destination.
const working = computed(
    () =>
        current.value !== null &&
        (['copying', 'switching', 'rolling_back'].includes(
            current.value.state,
        ) ||
            current.value.apps.some((app) => app.state === 'removing')),
);

const STATES: Record<string, string> = {
    copying: 'Copying',
    ready: 'Ready to switch over',
    switching: 'Switching over',
    switched: 'Switched over',
    rolling_back: 'Rolling back',
    completed: 'Finished',
    rolled_back: 'Rolled back',
    cancelled: 'Cancelled',
    failed: 'Stopped by a problem',
    deploying: 'Deploying',
    deployed: 'Deployed',
    deploying_domains: 'Adding its domains',
    waiting: 'Waiting',
    sending: 'Sending',
    sent: 'Sent',
    restoring: 'Restoring',
    copied: 'Copied',
    opening: 'Opening',
    opened: 'Opened',
    closing: 'Closing',
    closed: 'Closed',
    removing_domains: 'Taking its domains off',
    removing: 'Removing',
    removed: 'Removed',
};

function label(state: string): string {
    return trans(STATES[state] ?? state);
}

// How a state reads at a glance: done, at work, stopped by a problem, or over.
function tone(state: string): DashStatus {
    if (state === 'failed') return 'down';
    if (['cancelled', 'rolled_back', 'removed', 'closed'].includes(state)) {
        return 'stopped';
    }
    if (
        [
            'ready',
            'switched',
            'completed',
            'deployed',
            'copied',
            'opened',
        ].includes(state)
    ) {
        return 'live';
    }

    return 'deploying';
}

const DOTS: Record<DashStatus, string> = {
    live: 'bg-status-live',
    deploying: 'bg-status-deploying',
    pending: 'bg-status-pending',
    down: 'bg-status-down',
    stopped: 'bg-status-stopped',
};

function size(bytes: number | null | undefined): string {
    if (bytes === null || bytes === undefined) return '';
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    let n = bytes;
    let i = 0;
    while (n >= 1024 && i < units.length - 1) {
        n /= 1024;
        i++;
    }
    return `${n.toFixed(i >= 3 ? 1 : 0)} ${units[i]}`;
}

// A whole machine's first copy, at a glance.
const copy = computed<{
    tone: DashStatus;
    label: string;
    hint: string | null;
} | null>(() => {
    const move = current.value;
    const clone = move?.clone;
    if (!move || !clone) return null;
    if (move.round === 1 && move.state === 'failed') {
        return {
            tone: 'down',
            label: trans('Stopped by a problem'),
            hint: null,
        };
    }
    if (move.state === 'cancelled') {
        return { tone: 'stopped', label: trans('Cancelled'), hint: null };
    }
    if (clone.step === 'receiver') {
        return {
            tone: 'deploying',
            label: trans('Setting up :to', { to: move.to.name }),
            hint: null,
        };
    }
    if (clone.step === 'sending') {
        return {
            tone: 'deploying',
            label:
                clone.progress === null
                    ? trans('Copying')
                    : trans('Copying, :percent%', {
                          percent: String(clone.progress),
                      }),
            hint: trans('Everything on :from keeps running while it copies.', {
                from: move.from.name,
            }),
        };
    }

    return {
        tone: 'live',
        label:
            clone.copied?.bytes != null
                ? trans('Copied :size', { size: size(clone.copied.bytes) })
                : trans('Copied'),
        hint: null,
    };
});

const SWITCH_STEPS = ['final', 'applying', 'rebooting', 'switched'] as const;
type SwitchStep = (typeof SWITCH_STEPS)[number];

function stepLabel(step: SwitchStep): string {
    return {
        final: trans('Last copy'),
        applying: trans('Putting it in place'),
        rebooting: trans('Restarting the new machine'),
        switched: trans('Taking over'),
    }[step];
}

// The switch-over's steps: done, at work, stopped by a problem, or to come.
const switchSteps = computed(() => {
    const move = current.value;
    const clone = move?.clone;
    if (
        !move ||
        !clone ||
        move.round !== 2 ||
        !['switching', 'switched', 'completed', 'failed'].includes(move.state)
    ) {
        return [];
    }
    const at = (SWITCH_STEPS as readonly string[]).indexOf(clone.step);

    return SWITCH_STEPS.map((key, i) => {
        const tone: DashStatus =
            clone.swapped || at > i
                ? 'live'
                : at === i
                  ? move.state === 'failed'
                      ? 'down'
                      : 'deploying'
                  : 'pending';
        let detail: string | null = null;
        if (key === 'final' && at === i && clone.progress !== null) {
            detail = `${clone.progress}%`;
        } else if (key === 'final' && at > i && clone.lastCopy?.bytes != null) {
            detail = size(clone.lastCopy.bytes);
        } else if (key === 'rebooting' && at === i && clone.backBy) {
            detail = trans('waiting until :time', {
                time: new Date(clone.backBy).toLocaleTimeString([], {
                    hour: '2-digit',
                    minute: '2-digit',
                }),
            });
        }

        return { key, tone, label: stepLabel(key), detail };
    });
});

function list(names: string[]): string {
    return names.join(', ');
}

async function request(url: string, body?: object): Promise<unknown> {
    const response = await fetch(url, {
        method: body === undefined ? 'GET' : 'POST',
        credentials: 'same-origin',
        cache: 'no-store',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN':
                document.querySelector<HTMLMetaElement>(
                    'meta[name="csrf-token"]',
                )?.content ?? '',
        },
        body: body === undefined ? undefined : JSON.stringify(body),
    });
    await failIfBad(response);
    return response.json();
}

function choose(value: number | null): void {
    target.value = value;
    check.value = null;
    problem.value = null;
    confirming.value = null;
}

async function run(action: () => Promise<void>): Promise<void> {
    busy.value = true;
    problem.value = null;
    try {
        await action();
    } catch (e) {
        problem.value = errorMessage(e);
    } finally {
        busy.value = false;
    }
}

function runCheck(): Promise<void> {
    checking.value = true;
    return run(async () => {
        const found = (await request(
            workspacePath(`/machines/${props.machineId}/move-check`),
            { to: target.value },
        )) as Check;
        check.value = found;
        mode.value = found.mode;
    }).finally(() => {
        checking.value = false;
    });
}

function start(): Promise<void> {
    return run(async () => {
        current.value = (await request(
            workspacePath(`/machines/${props.machineId}/moves`),
            {
                to: target.value,
                mode: mode.value,
            },
        )) as Move;
        check.value = null;
        confirming.value = null;
    });
}

function step(name: Step): Promise<void> {
    const move = current.value;
    if (move === null) return Promise.resolve();
    return run(async () => {
        current.value = (await request(
            workspacePath(
                `/machines/${props.machineId}/moves/${move.id}/${name}`,
            ),
            name === 'switch' && move.asksTunnelToken
                ? { tunnel_token: tunnelToken.value }
                : {},
        )) as Move;
        confirming.value = null;
        tunnelToken.value = '';
    });
}

function follow(): void {
    clearTimeout(timer);
    const move = current.value;
    if (move === null || !working.value) {
        return;
    }
    timer = setTimeout(async () => {
        try {
            current.value = (await request(
                workspacePath(`/machines/${props.machineId}/moves/${move.id}`),
            )) as Move;
        } catch {
            // Try again on the next round.
        }
        follow();
    }, 5000);
}

watch(working, follow, { immediate: true });
onBeforeUnmount(() => clearTimeout(timer));
</script>

<template>
    <DashTray
        panel-class="gap-1 px-[18px] pt-3 pb-1"
        icon="machines-fill"
        :title="$t('Move to another machine')"
    >
        <template v-if="current" #actions>
            <StatusBadge
                :status="tone(current.state)"
                :label="label(current.state)"
            />
        </template>

        <SettingsRow
            :label="$t('Machine file')"
            :hint="
                enabled || current
                    ? $t(
                          'The apps ServerOS deployed on :name and their settings, without the settings’ values.',
                          { name: machineName },
                      )
                    : $t(
                          'The machine file lists the apps ServerOS deployed on :name and their settings, without the settings’ values. Build and start commands are in it as written. Check what a move to another machine would take. Nothing is changed on either machine.',
                          { name: machineName },
                      )
            "
        >
            <a
                :href="workspacePath(`/machines/${machineId}/machine-file`)"
                class="dash-button dash-button--secondary dash-button--sm"
                download
            >
                <FilledIcon name="download" class="size-3.5" />
                {{ $t('Download') }}
            </a>
        </SettingsRow>

        <SettingsRow
            v-if="!moving"
            :label="$t('Move it')"
            :hint="
                targets.length === 0
                    ? $t(
                          'Add another machine to this workspace to check a move.',
                      )
                    : enabled || current
                      ? $t(
                            'Copies everything on :name to a fresh machine, or only the apps ServerOS deployed. :name keeps running until you switch over, and stays there to roll back to.',
                            { name: machineName },
                        )
                      : null
            "
        >
            <template v-if="targets.length > 0">
                <FieldSelect
                    :model-value="target"
                    :options="options"
                    :label="$t('Machine to move to')"
                    :width="180"
                    :disabled="busy"
                    @update:model-value="choose"
                />
                <DashButton
                    size="sm"
                    :label="checking ? $t('Checking…') : $t('Check the move')"
                    :loading="checking"
                    :disabled="busy || target === null"
                    @click="runCheck"
                />
            </template>
        </SettingsRow>

        <p
            v-if="problem"
            class="py-2.5 text-[12px]/4 text-status-down"
            role="alert"
        >
            {{ problem }}
        </p>

        <SettingsRow v-if="check && chosen && !moving" stack>
            <template #label>
                <div class="flex flex-col gap-1.5" role="status">
                    <FilterPills
                        v-if="check.machine.ready"
                        v-model="mode"
                        class="mb-1 self-start"
                        :options="modes"
                        :label="$t('What to move')"
                    />
                    <span
                        class="text-[13px]/5 tracking-[-0.005em]"
                        :class="
                            chosen.ready
                                ? 'text-fg-primary'
                                : 'text-status-down'
                        "
                    >
                        {{
                            chosen.ready
                                ? $t('Nothing blocks a move to :to.', {
                                      to: targetName,
                                  })
                                : $t('This move can’t start yet.')
                        }}
                    </span>
                    <ul
                        v-if="chosen.blocking.length"
                        class="flex list-disc flex-col gap-1 pl-4 text-[12px]/4 text-status-down"
                    >
                        <li v-for="line in chosen.blocking" :key="line">
                            {{ line }}
                        </li>
                    </ul>
                    <ul
                        v-if="chosen.warnings.length"
                        class="flex list-disc flex-col gap-1 pl-4 text-[12px]/4 text-fg-muted"
                    >
                        <li v-for="line in chosen.warnings" :key="line">
                            {{ line }}
                        </li>
                    </ul>
                    <template v-if="!check.machine.ready">
                        <span class="pt-1 text-[12px]/4 text-fg-secondary">
                            {{
                                $t(
                                    'Only the apps ServerOS deployed can move to :to. The whole machine can’t, because:',
                                    { to: targetName },
                                )
                            }}
                        </span>
                        <ul
                            class="flex list-disc flex-col gap-1 pl-4 text-[12px]/4 text-fg-muted"
                        >
                            <li
                                v-for="line in check.machine.blocking"
                                :key="line"
                            >
                                {{ line }}
                            </li>
                        </ul>
                    </template>
                    <span
                        v-if="chosen.ready && !enabled"
                        class="text-[12px]/4 text-fg-muted"
                    >
                        {{
                            $t(
                                'Moving apps isn’t turned on for this panel. Set SERVEROS_MOVES=true in its environment to start one.',
                            )
                        }}
                    </span>
                    <span
                        v-if="chosen.ready && enabled && confirming === 'start'"
                        class="text-[12px]/4 text-fg-muted"
                    >
                        {{
                            mode === 'machine'
                                ? $t(
                                      'Everything on :from is copied to :to while it keeps running. Nothing on :from changes until you switch over.',
                                      { to: targetName, from: machineName },
                                  )
                                : $t(
                                      'Each app is deployed on :to without its domains, and its data is copied there. Nothing on :from changes until you switch over.',
                                      { to: targetName, from: machineName },
                                  )
                        }}
                    </span>
                </div>
            </template>
            <div v-if="chosen.ready && enabled" class="flex gap-2">
                <DashButton
                    v-if="confirming !== 'start'"
                    size="sm"
                    variant="primary"
                    :label="$t('Start the move')"
                    :disabled="busy"
                    @click="confirming = 'start'"
                />
                <template v-else>
                    <DashButton
                        size="sm"
                        :label="$t('Not now')"
                        :disabled="busy"
                        @click="confirming = null"
                    />
                    <DashButton
                        size="sm"
                        variant="primary"
                        :label="$t('Yes, start moving')"
                        :loading="busy"
                        :disabled="busy"
                        @click="start"
                    />
                </template>
            </div>
        </SettingsRow>

        <template v-if="current">
            <SettingsRow
                :label="
                    $t(':from to :to', {
                        from: current.from.name,
                        to: current.to.name,
                    })
                "
                :hint="
                    current.startedAt
                        ? $t('Started :time', {
                              time: timeAgo(current.startedAt),
                          })
                        : null
                "
            >
                <template v-if="current.error" #below>
                    <p
                        class="pt-1.5 text-[12px]/4 text-status-down"
                        role="alert"
                    >
                        {{ current.error }}
                    </p>
                </template>
            </SettingsRow>

            <template v-if="current.mode === 'machine' && copy">
                <SettingsRow
                    :label="
                        $t('Copy of everything on :from', {
                            from: current.from.name,
                        })
                    "
                    :hint="copy.hint"
                >
                    <span
                        class="flex items-center gap-1.5 text-[12px]/4 text-fg-secondary tabular-nums"
                    >
                        <span
                            class="size-1.5 rounded-full"
                            :class="DOTS[copy.tone]"
                            aria-hidden="true"
                        />
                        {{ copy.label }}
                    </span>
                </SettingsRow>
                <SettingsRow
                    v-if="switchSteps.length"
                    stack
                    :label="$t('Switch-over')"
                >
                    <ol class="flex flex-col gap-1.5" aria-live="polite">
                        <li
                            v-for="item in switchSteps"
                            :key="item.key"
                            class="flex items-center gap-2 text-[12px]/4 tabular-nums"
                        >
                            <span
                                class="size-1.5 shrink-0 rounded-full"
                                :class="DOTS[item.tone]"
                                aria-hidden="true"
                            />
                            <span
                                :class="
                                    item.tone === 'pending'
                                        ? 'text-fg-muted'
                                        : 'text-fg-secondary'
                                "
                                >{{ item.label }}</span
                            >
                            <span v-if="item.detail" class="text-fg-muted"
                                >· {{ item.detail }}</span
                            >
                        </li>
                    </ol>
                </SettingsRow>
            </template>

            <SettingsRow v-for="app in current.apps" :key="app.name">
                <template #label>
                    <span
                        class="truncate text-[13px]/5 tracking-[-0.005em] text-fg-primary"
                        >{{ app.name }}</span
                    >
                    <span
                        v-for="copy in app.copies"
                        :key="copy.container"
                        class="truncate text-[12px]/4 text-fg-muted tabular-nums"
                    >
                        <span class="font-ui-mono text-[11.5px]">{{
                            copy.container
                        }}</span>
                        · {{ copy.method }} · {{ label(copy.state)
                        }}<template v-if="copy.bytes !== null">
                            · {{ size(copy.bytes) }}</template
                        >
                    </span>
                </template>
                <span
                    class="flex items-center gap-1.5 text-[12px]/4 text-fg-secondary"
                >
                    <span
                        class="size-1.5 rounded-full"
                        :class="DOTS[tone(app.state)]"
                        aria-hidden="true"
                    />
                    {{ label(app.state) }}
                </span>
                <template #below>
                    <p
                        v-if="app.error"
                        class="pt-1.5 text-[12px]/4 text-status-down"
                        role="alert"
                    >
                        {{ app.error }}
                    </p>
                    <template v-for="copy in app.copies" :key="copy.container">
                        <p
                            v-if="copy.error"
                            class="pt-1.5 text-[12px]/4 text-status-down"
                            role="alert"
                        >
                            {{ copy.error }}
                        </p>
                    </template>
                </template>
            </SettingsRow>

            <SettingsRow
                v-if="current.firewall.length"
                :label="$t('Ports opened on :to', { to: current.to.name })"
                :hint="
                    current.firewall.some((e) => e.state === 'failed')
                        ? $t(
                              'Some ports couldn’t be opened on :to. Open them in its firewall yourself.',
                              { to: current.to.name },
                          )
                        : null
                "
            >
                <span
                    class="font-ui-mono text-[12px]/4 text-fg-secondary tabular-nums"
                >
                    <template
                        v-for="(entry, i) in current.firewall"
                        :key="entry.rule"
                    >
                        {{ i > 0 ? ', ' : '' }}{{ entry.rule }}
                        <span class="font-sans text-fg-muted"
                            >({{ label(entry.state) }})</span
                        >
                    </template>
                </span>
            </SettingsRow>

            <SettingsRow stack>
                <template #label>
                    <div
                        class="flex flex-col gap-1.5 text-[12px]/4 text-fg-muted"
                        aria-live="polite"
                    >
                        <template v-if="current.mode !== 'machine'">
                            <span
                                v-if="
                                    current.state === 'switched' &&
                                    current.tunnel === 'moved'
                                "
                            >
                                {{
                                    $t(
                                        'Traffic now goes through the Cloudflare Tunnel on :to, so DNS doesn’t need changing. :from’s apps stay stopped, ready to roll back to.',
                                        {
                                            to: current.to.name,
                                            from: current.from.name,
                                        },
                                    )
                                }}
                            </span>
                            <span
                                v-else-if="
                                    current.state === 'switched' &&
                                    current.domains.length
                                "
                            >
                                {{
                                    $t(
                                        'Point :domains at :address (:to). Each certificate is issued once its domain points there. :from’s apps stay stopped, ready to roll back to.',
                                        {
                                            domains: current.domains.join(', '),
                                            address: current.to.address ?? '',
                                            to: current.to.name,
                                            from: current.from.name,
                                        },
                                    )
                                }}
                            </span>
                            <span
                                v-if="
                                    current.state === 'rolled_back' &&
                                    current.domains.length &&
                                    current.tunnel === null
                                "
                            >
                                {{
                                    $t(
                                        'If you pointed :domains at :to, point them back at :address (:from). Records in a connected Cloudflare account were pointed back for you.',
                                        {
                                            domains: current.domains.join(', '),
                                            address: current.from.address ?? '',
                                            to: current.to.name,
                                            from: current.from.name,
                                        },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'switch'">
                                {{
                                    $t(
                                        'This stops :from’s apps (its databases keep running), copies their data to :to again and gives the apps their domains there. They’re down from now until the domains point at :to. You’ll get alerts that :from’s apps stopped. Rolling back starts them again, but anything written on :to after the switch-over stays there.',
                                        {
                                            from: current.from.name,
                                            to: current.to.name,
                                        },
                                    )
                                }}
                            </span>
                            <span
                                v-if="
                                    confirming === 'switch' &&
                                    current.asksTunnelToken
                                "
                            >
                                {{
                                    $t(
                                        'Paste the token of :from’s Cloudflare Tunnel, so the tunnel moves with the apps.',
                                        { from: current.from.name },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'rollback'">
                                {{
                                    $t(
                                        'This starts :from’s apps again, and keeps trying until they have if :from is offline. The copies on :to lose their domains, and records in a connected Cloudflare account point back at :from. Anything written on :to since the switch-over isn’t copied back.',
                                        {
                                            from: current.from.name,
                                            to: current.to.name,
                                        },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'cancel'">
                                {{
                                    $t(
                                        'The apps this move deployed on :to are removed from it, with the data copied there. Nothing on :from changes.',
                                        { to: current.to.name },
                                    )
                                }}
                            </span>
                        </template>
                        <template v-else-if="current.clone">
                            <template v-if="current.state === 'switched'">
                                <span v-if="current.clone.domains?.tunnel">
                                    {{
                                        $t(
                                            'Traffic goes through the Cloudflare Tunnel, which moved with everything else, so DNS doesn’t need changing.',
                                        )
                                    }}
                                </span>
                                <span
                                    v-if="
                                        current.clone.domains?.cloudflare.length
                                    "
                                >
                                    {{
                                        $t(
                                            ':domains point at :address now, through your Cloudflare account.',
                                            {
                                                domains: list(
                                                    current.clone.domains
                                                        .cloudflare,
                                                ),
                                                address:
                                                    current.from.address ?? '',
                                            },
                                        )
                                    }}
                                </span>
                                <span
                                    v-if="current.clone.domains?.manual.length"
                                >
                                    {{
                                        $t(
                                            'Point :domains at :address, the new machine’s address.',
                                            {
                                                domains: list(
                                                    current.clone.domains
                                                        .manual,
                                                ),
                                                address:
                                                    current.from.address ?? '',
                                            },
                                        )
                                    }}
                                </span>
                                <span>
                                    {{
                                        $t(
                                            'The old machine is “:old”, stopped. Remove it once you’re happy, or roll back to it.',
                                            { old: current.clone.oldName },
                                        )
                                    }}
                                </span>
                            </template>
                            <span
                                v-if="
                                    current.state === 'rolled_back' &&
                                    current.clone.domains?.manual.length
                                "
                            >
                                {{
                                    $t(
                                        'If you pointed :domains at the new machine, point them back at :address. Records in a connected Cloudflare account were pointed back for you.',
                                        {
                                            domains: list(
                                                current.clone.domains.manual,
                                            ),
                                            address: current.from.address ?? '',
                                        },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'switch'">
                                {{
                                    $t(
                                        'This stops everything on :from except the system itself, copies what changed to :to, puts it in place and restarts :to. Your apps and sites are down until :to is back, usually a few minutes. Then :from is the new machine, and the old one is kept, stopped, as “:old”.',
                                        {
                                            from: current.from.name,
                                            to: current.to.name,
                                            old: current.clone.oldName,
                                        },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'rollback'">
                                {{
                                    $t(
                                        'This puts :from back on the old machine and starts what was stopped there, and stops everything on the new one. Records in a connected Cloudflare account point back at the old machine. Anything written on the new machine since the switch-over isn’t copied back.',
                                        { from: current.from.name },
                                    )
                                }}
                            </span>
                            <span v-if="confirming === 'cancel'">
                                {{
                                    $t(
                                        'The copy sent to :to is deleted from it. Nothing on :from changes.',
                                        {
                                            to: current.to.name,
                                            from: current.from.name,
                                        },
                                    )
                                }}
                            </span>
                        </template>
                    </div>
                </template>
                <label
                    v-if="confirming === 'switch' && current.asksTunnelToken"
                    class="dash-field max-w-md"
                >
                    <span class="sr-only">{{ $t('Tunnel token') }}</span>
                    <input
                        v-model="tunnelToken"
                        type="password"
                        autocomplete="off"
                        spellcheck="false"
                        :placeholder="
                            $t('eyJhIjoi… or the whole install command')
                        "
                        :disabled="busy"
                    />
                </label>
                <div class="ml-auto flex flex-wrap justify-end gap-2">
                    <template v-if="confirming === null">
                        <DashButton
                            v-if="current.can.cancel"
                            size="sm"
                            :label="$t('Cancel the move')"
                            :disabled="busy"
                            @click="confirming = 'cancel'"
                        />
                        <DashButton
                            v-if="current.can.rollBack"
                            size="sm"
                            :label="$t('Roll back')"
                            :disabled="busy"
                            @click="confirming = 'rollback'"
                        />
                        <DashButton
                            v-if="current.can.retry"
                            size="sm"
                            :label="$t('Try again')"
                            :loading="busy"
                            :disabled="busy"
                            @click="step('retry')"
                        />
                        <DashButton
                            v-if="current.can.finish"
                            size="sm"
                            variant="primary"
                            :label="$t('Finish the move')"
                            :loading="busy"
                            :disabled="busy"
                            @click="step('finish')"
                        />
                        <DashButton
                            v-if="current.can.switch"
                            size="sm"
                            variant="primary"
                            :label="$t('Switch over')"
                            :disabled="busy"
                            @click="confirming = 'switch'"
                        />
                    </template>
                    <template v-else-if="confirming !== 'start'">
                        <DashButton
                            size="sm"
                            :label="$t('Not now')"
                            :disabled="busy"
                            @click="confirming = null"
                        />
                        <DashButton
                            size="sm"
                            :variant="
                                confirming === 'cancel' ? 'danger' : 'primary'
                            "
                            :label="
                                confirming === 'switch'
                                    ? $t('Yes, switch over')
                                    : confirming === 'rollback'
                                      ? $t('Yes, roll back')
                                      : $t('Yes, cancel it')
                            "
                            :loading="busy"
                            :disabled="
                                busy ||
                                (confirming === 'switch' &&
                                    current.asksTunnelToken &&
                                    tunnelToken.trim() === '')
                            "
                            @click="step(confirming as Step)"
                        />
                    </template>
                </div>
            </SettingsRow>
        </template>
    </DashTray>
</template>
