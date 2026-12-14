<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashTray from '@/components/dash/DashTray.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import type { DashStatus } from '@/components/dash/StatusBadge.vue';
import FieldSelect from '@/components/machines/settings/FieldSelect.vue';
import type { FieldOption } from '@/components/machines/settings/FieldSelect.vue';
import SettingsRow from '@/components/machines/settings/SettingsRow.vue';
import { errorMessage, failIfBad } from '@/lib/errors';
import { timeAgo } from '@/lib/timeAgo';
import { workspacePath } from '@/lib/workspaceRoute';
import FilledIcon from '@/components/icons/FilledIcon.vue';

type Check = {
    ready: boolean;
    apps: { name: string; source: string; domains: string[]; data: string[] }[];
    blocking: string[];
    warnings: string[];
};

export type Move = {
    id: number;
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

function size(bytes: number | null): string {
    if (bytes === null) return '';
    const units = ['B', 'KiB', 'MiB', 'GiB', 'TiB'];
    let n = bytes;
    let i = 0;
    while (n >= 1024 && i < units.length - 1) {
        n /= 1024;
        i++;
    }
    return `${n.toFixed(i >= 3 ? 1 : 0)} ${units[i]}`;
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
        check.value = (await request(
            workspacePath(`/machines/${props.machineId}/move-check`),
            { to: target.value },
        )) as Check;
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
            :label="$t('Move its apps')"
            :hint="
                targets.length === 0
                    ? $t(
                          'Add another machine to this workspace to check a move.',
                      )
                    : enabled || current
                      ? $t(
                            'Deploys the apps ServerOS runs on :name to another machine and copies their data. :name keeps running until you switch over, and stays there to roll back to.',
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

        <SettingsRow v-if="check && !moving" stack>
            <template #label>
                <div class="flex flex-col gap-1.5" role="status">
                    <span
                        class="text-[13px]/5 tracking-[-0.005em]"
                        :class="
                            check.ready ? 'text-fg-primary' : 'text-status-down'
                        "
                    >
                        {{
                            check.ready
                                ? $t('Nothing blocks a move to :to.', {
                                      to: targetName,
                                  })
                                : $t('This move can’t start yet.')
                        }}
                    </span>
                    <ul
                        v-if="check.blocking.length"
                        class="flex list-disc flex-col gap-1 pl-4 text-[12px]/4 text-status-down"
                    >
                        <li v-for="line in check.blocking" :key="line">
                            {{ line }}
                        </li>
                    </ul>
                    <ul
                        v-if="check.warnings.length"
                        class="flex list-disc flex-col gap-1 pl-4 text-[12px]/4 text-fg-muted"
                    >
                        <li v-for="line in check.warnings" :key="line">
                            {{ line }}
                        </li>
                    </ul>
                    <span
                        v-if="check.ready && !enabled"
                        class="text-[12px]/4 text-fg-muted"
                    >
                        {{
                            $t(
                                'Moving apps isn’t turned on for this panel. Set SERVEROS_MOVES=true in its environment to start one.',
                            )
                        }}
                    </span>
                    <span
                        v-if="check.ready && enabled && confirming === 'start'"
                        class="text-[12px]/4 text-fg-muted"
                    >
                        {{
                            $t(
                                'Each app is deployed on :to without its domains, and its data is copied there. Nothing on :from changes until you switch over.',
                                { to: targetName, from: machineName },
                            )
                        }}
                    </span>
                </div>
            </template>
            <div v-if="check.ready && enabled" class="flex gap-2">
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
