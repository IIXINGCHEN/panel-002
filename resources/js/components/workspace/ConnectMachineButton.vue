<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { router, usePage } from '@inertiajs/vue3';
import { ArrowLeft, Check, Plus, X } from '@lucide/vue';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import type { Component } from 'vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import TagPicker from '@/components/tags/TagPicker.vue';
import type { Tag } from '@/components/tags/tags';
import {
    Dialog,
    DialogClose,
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
import ToggleSwitch from '@/components/workspace/ToggleSwitch.vue';
import { useUpgradeLink } from '@/composables/useUpgradeLink';
import { errorMessage, failIfBad } from '@/lib/errors';
import { policyBaseline, policySettings } from '@/lib/machinePolicies';
import type { MachinePolicy } from '@/lib/machinePolicies';
import { toast } from '@/lib/toast';
import { onWorkspace } from '@/lib/workspaceRoute';
import {
    options as connectOptions,
    status as connectStatus,
} from '@/routes/workspace/machines/connect';
import workspaceRoutes from '@/routes/workspace';
import integrationRoutes from '@/routes/workspace/integrations';
import machinesRoutes from '@/routes/workspace/machines';
import settingsRoutes from '@/routes/workspace/settings';
import policyRoutes from '@/routes/workspace/settings/machine-policies';
import type { Workspace, WorkspaceAccess } from '@/types';

const slotParts = import.meta.glob<Component>(
    '../../../../vendor/serveroshq/*/resources/js/slots/workspace/ConnectMachine/**/*.vue',
    { eager: true, import: 'default' },
);

type Props = { size?: 'md' | 'sm' | 'xs' };
const { size = 'md' } = defineProps<Props>();

defineOptions({ inheritAttrs: false });

const page = usePage<{
    workspace: Workspace;
    workspaceAccess: WorkspaceAccess | null;
    appUrl: string;
}>();
const slug = computed(() => page.props.workspace.slug);
const billing = computed(() => page.props.workspace.billing);
const upgrade = useUpgradeLink();
const buttonSize = computed(() => (size === 'md' ? 'md' : 'sm'));
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);
const upgradeLabel = computed(() => {
    if (billing.value.canAddMachine) return null;
    if (billing.value.selfHosted) return null;

    return billing.value.plan === null
        ? trans('Add a card to connect more')
        : trans('Connect more in Billing');
});

type Method = 'command' | 'provider';
type State = 'waiting' | 'expired' | 'enrolled' | 'connected' | 'discovered';
type Options = {
    defaultPolicyId: number;
    policies: MachinePolicy[];
    tags: Tag[];
    clouds?: {
        id: number;
        provider: string;
        name: string;
        label: string;
        canCreate: boolean;
    }[];
};

const open = ref(false);
const method = ref<Method>('command');
const loading = ref(false);
const error = ref('');
const command = ref('');
const expiresAt = ref<number | null>(null);
const enrolmentId = ref<number | null>(null);
const state = ref<State>('waiting');
const madeHere = ref(false);
const full = ref(false);
const now = ref(Date.now());
let timer: ReturnType<typeof setInterval> | null = null;
let clock: ReturnType<typeof setInterval> | null = null;

const options = ref<Options | null>(null);
const optionsError = ref('');
const policyId = ref<number | null>(null);
const tagNames = ref<string[]>([]);
let tagsChanged: ReturnType<typeof setTimeout> | null = null;

const view = ref<'pick' | 'policy'>('pick');
const saving = ref(false);
const formError = ref('');
const newPolicy = ref({
    name: '',
    discovery: true,
    logs: true,
    security_watch: true,
});

const methods: { value: Method; label: string }[] = [
    { value: 'command', label: trans('One command') },
    { value: 'provider', label: trans('From a provider') },
];

const chosenPolicy = computed(
    () => options.value?.policies.find((p) => p.id === policyId.value) ?? null,
);
const inherited = computed(() => options.value?.defaultPolicyId ?? null);

const sends = computed(() => {
    const policy = chosenPolicy.value;
    if (!policy) return '';
    const parts = [trans('Health')];
    if (policy.discovery) parts.push(trans('services'), trans('ports'));
    if (policy.logs) parts.push(trans('logs'));

    return parts.join(', ');
});

const countdown = computed(() => {
    if (expiresAt.value === null) return null;
    const left = Math.max(0, Math.floor((expiresAt.value - now.value) / 1000));

    return `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`;
});

type Tone = 'plain' | 'command' | 'flag' | 'key' | 'string' | 'operator';
type Token = { text: string; tone: Tone };

// Shell colours from the website's palette: programs blue, flags violet, quoted values green,
// and the pipe, the end-of-options -- and line breaks quiet.
const TONES: Record<Tone, string> = {
    plain: '',
    command: 'text-[#4c5ee6] dark:text-[#a3b0e5]',
    flag: 'text-[#7c4dff] dark:text-[#c4a8ff]',
    key: 'text-[#7c4dff] dark:text-[#c4a8ff]',
    string: 'text-[#16794a] dark:text-[#7dd3a8]',
    operator: 'text-fg-muted',
};
const PROGRAMS = new Set(['curl', 'wget', 'sudo', 'bash', 'sh']);

function toneOf(word: string): Tone {
    if (PROGRAMS.has(word)) return 'command';
    if (word === '|' || word === '--' || word === '&&') return 'operator';
    if (/^['"]/.test(word)) return 'string';
    if (word.startsWith('-')) return 'flag';

    return 'plain';
}

function shorten(value: string): string {
    const inner = value.replace(/^'|'$/g, '');
    if (full.value || inner.length <= 24) return value;

    return `'${inner.slice(0, 12)}…${inner.slice(-7)}'`;
}

const lines = computed<Token[][]>(() => {
    const words = command.value.match(/'[^']*'|"[^"]*"|\S+/g) ?? [];
    const out: Token[][] = [[]];
    let split = false;

    for (const word of words) {
        if (split && word.startsWith('--'))
            out.push([{ text: '  ', tone: 'plain' }]);
        const line = out[out.length - 1];
        const option = word.match(/^(--?[\w-]+=)(.+)$/);
        if (option) {
            line.push(
                { text: option[1], tone: 'key' },
                {
                    text:
                        option[1] === '--token='
                            ? shorten(option[2])
                            : option[2],
                    tone: 'string',
                },
            );
        } else {
            line.push({ text: word, tone: toneOf(word) });
        }
        if (word === '--') split = true;
    }

    return out;
});

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function loadOptions(force = false): Promise<void> {
    if (options.value && !force) return;
    optionsError.value = '';
    try {
        const response = await failIfBad(
            await fetch(onWorkspace(connectOptions(slug.value)).url, {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            }),
        );
        options.value = (await response.json()) as Options;
        policyId.value ??= options.value.defaultPolicyId;
    } catch (cause) {
        optionsError.value = errorMessage(cause);
    }
}

function stopPolling(): void {
    if (timer) clearInterval(timer);
    timer = null;
}

async function poll(): Promise<void> {
    if (!open.value || enrolmentId.value === null) return;
    try {
        const response = await fetch(
            onWorkspace(
                connectStatus({
                    workspace: slug.value,
                    enrolment: enrolmentId.value,
                }),
            ).url,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            },
        );
        if (!response.ok) return;
        const result = await response.json();
        state.value = result.state;
        if (result.state === 'expired') stopPolling();
        if (['enrolled', 'connected', 'discovered'].includes(result.state)) {
            stopPolling();
            open.value = false;
            toast.success(
                trans(':name is connecting. Follow its setup in Machines.', {
                    name: result.machineName ?? trans('Your machine'),
                }),
            );
            router.reload({ only: ['machines', 'workspace', 'stats'] });
        }
    } catch {}
}

async function makeCommand(): Promise<void> {
    loading.value = true;
    error.value = '';
    state.value = 'waiting';
    full.value = false;
    stopPolling();
    try {
        const response = await fetch(
            onWorkspace(machinesRoutes.connect(slug.value)).url,
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({
                    replace: madeHere.value,
                    policy:
                        policyId.value !== null &&
                        policyId.value !== inherited.value
                            ? policyId.value
                            : null,
                    tags: tagNames.value,
                }),
            },
        );
        await failIfBad(response);
        const result = await response.json();
        command.value = result.command;
        enrolmentId.value = result.enrolmentId;
        expiresAt.value = result.expiresAt
            ? Date.parse(result.expiresAt)
            : null;
        madeHere.value = true;
        timer = setInterval(poll, 4000);
    } catch (cause) {
        error.value = errorMessage(
            cause,
            trans('Could not create an install command.'),
        );
    } finally {
        loading.value = false;
    }
}

function createCommand(): Promise<void> {
    open.value = true;

    return makeCommand();
}

async function copyCommand(): Promise<void> {
    try {
        await navigator.clipboard.writeText(command.value);
        toast.success(trans('Install command copied'));
    } catch {
        full.value = true;
        toast.error(
            trans('Could not copy. Select the command and copy it manually.'),
        );
    }
}

function pickPolicy(id: number): void {
    if (id === policyId.value) return;
    policyId.value = id;
    void makeCommand();
}

watch(tagNames, () => {
    if (tagsChanged) clearTimeout(tagsChanged);
    if (!open.value || !madeHere.value) return;
    tagsChanged = setTimeout(() => void makeCommand(), 500);
});

function startPolicy(): void {
    const base = chosenPolicy.value ?? policyBaseline;
    newPolicy.value = {
        name: '',
        discovery: base.discovery,
        logs: base.logs,
        security_watch: base.security_watch,
    };
    formError.value = '';
    view.value = 'policy';
}

async function create(
    url: string,
    body: Record<string, unknown>,
    pick: (fresh: Options, name: string) => void,
): Promise<void> {
    saving.value = true;
    formError.value = '';
    try {
        await failIfBad(
            await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify(body),
            }),
        );
        await loadOptions(true);
        if (options.value) pick(options.value, String(body.name).trim());
        view.value = 'pick';
        void makeCommand();
    } catch (cause) {
        formError.value = errorMessage(cause);
    } finally {
        saving.value = false;
    }
}

function savePolicy(): Promise<void> {
    const { name, ...picks } = newPolicy.value;

    return create(
        onWorkspace(policyRoutes.store(slug.value)).url,
        {
            ...policySettings(chosenPolicy.value ?? policyBaseline),
            ...picks,
            name,
            applies_to: [],
        },
        (fresh, created) => {
            policyId.value =
                fresh.policies.find((p) => p.name === created)?.id ??
                policyId.value;
        },
    );
}

const policiesUrl = computed(
    () => onWorkspace(settingsRoutes.machinePolicies(slug.value)).url,
);

watch(open, (value) => {
    if (value) {
        void loadOptions();
        now.value = Date.now();
        clock = setInterval(() => (now.value = Date.now()), 1000);

        return;
    }
    stopPolling();
    if (clock) clearInterval(clock);
    clock = null;
    command.value = '';
    expiresAt.value = null;
    enrolmentId.value = null;
    method.value = 'command';
    view.value = 'pick';
    madeHere.value = false;
    if (tagsChanged) clearTimeout(tagsChanged);
    tagsChanged = null;
    tagNames.value = [];
    policyId.value = options.value?.defaultPolicyId ?? null;
});

watch(countdown, (value) => {
    if (value === '0:00' && state.value === 'waiting') {
        state.value = 'expired';
        stopPolling();
    }
});

onBeforeUnmount(() => {
    stopPolling();
    if (tagsChanged) clearTimeout(tagsChanged);
    if (clock) clearInterval(clock);
});

defineExpose({ connect: createCommand });

const fieldClass =
    'h-8 w-full rounded-[7px] border-[0.5px] border-edge-field bg-surface-field px-2.5 font-ui text-[13px]/5 text-fg-primary shadow-field outline-none placeholder:text-fg-faint focus:border-edge-checkbox-hover';
</script>

<template>
    <DashButton
        v-if="upgradeLabel && canManage && upgrade"
        v-bind="$attrs"
        :size="buttonSize"
        icon="open-fill"
        :href="upgrade.href"
        :label="upgradeLabel"
    />
    <DashButton
        v-else-if="canManage && !upgradeLabel"
        v-bind="$attrs"
        variant="primary"
        :size="buttonSize"
        :icon="Plus"
        @click="createCommand"
    >
        <slot>{{ $t('Connect machine') }}</slot>
    </DashButton>

    <Dialog v-model:open="open">
        <DialogContent
            :show-close-button="false"
            class="ds-modal workspace-panel flex max-h-[calc(100svh-2rem)] flex-col gap-0 overflow-hidden p-0 font-ui text-fg-primary sm:max-w-[560px]"
        >
            <header class="flex shrink-0 items-start gap-3 px-5 pt-5">
                <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                    <DialogTitle
                        class="text-[16px]/6 font-medium tracking-[-0.01em] text-fg-primary"
                        >{{ $t('Connect a machine') }}</DialogTitle
                    >
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">{{
                        $t('Any Linux server you manage, from any provider.')
                    }}</DialogDescription>
                </span>
                <GuideButton
                    to="/guides/installing-the-daemon#what-the-installer-does"
                    :label="$t('What does it install?')"
                    folds
                />
                <DialogClose
                    class="-mt-1 -mr-1.5 flex size-7 shrink-0 cursor-pointer items-center justify-center rounded-[7px] text-fg-muted transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                    :aria-label="$t('Close')"
                >
                    <X class="size-4" :stroke-width="1.75" />
                </DialogClose>
            </header>

            <div class="min-h-0 flex-1 overflow-y-auto">
                <div class="px-5 pt-4">
                    <div
                        class="flex gap-0.5 rounded-[9px] bg-black/[0.045] p-0.5 dark:bg-white/[0.05]"
                        role="tablist"
                        :aria-label="$t('How to connect')"
                    >
                        <button
                            v-for="item in methods"
                            :key="item.value"
                            type="button"
                            role="tab"
                            :aria-selected="method === item.value"
                            class="flex h-[30px] min-w-0 flex-1 cursor-pointer items-center justify-center rounded-[7px] px-3 text-[13px]/5 font-medium whitespace-nowrap transition-colors focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                            :class="
                                method === item.value
                                    ? 'bg-surface-main text-fg-primary shadow-[0_1px_2px_rgb(0_0_0/0.12)] ring-[0.5px] ring-edge-control'
                                    : 'text-fg-muted hover:text-fg-primary'
                            "
                            @click="method = item.value"
                        >
                            <span class="truncate">{{ item.label }}</span>
                        </button>
                    </div>
                </div>

                <div
                    v-if="method === 'provider' && options?.clouds?.length"
                    class="flex flex-col gap-3 p-5"
                >
                    <p class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'Make a server that joins on its own, or import one you have.',
                            )
                        }}
                    </p>
                    <div
                        class="flex flex-col rounded-[10px] border-[0.5px] border-edge-card bg-surface-card"
                    >
                        <div
                            v-for="cloud in options.clouds"
                            :key="cloud.id"
                            class="flex items-center gap-2.5 border-t-[0.5px] border-edge px-3 py-2.5 first:border-t-0"
                        >
                            <BrandLogo :name="cloud.provider" />
                            <span class="flex min-w-0 flex-1 flex-col">
                                <span
                                    class="truncate text-[13px]/5 font-medium text-fg-primary"
                                    >{{ cloud.label }}</span
                                >
                                <span class="text-[12px]/4 text-fg-muted">{{
                                    cloud.name
                                }}</span>
                            </span>
                            <DashButton
                                size="sm"
                                :label="$t('Import')"
                                :href="
                                    onWorkspace(
                                        integrationRoutes.show({
                                            workspace: slug,
                                            integration: cloud.id,
                                        }),
                                    ).url
                                "
                            />
                            <DashButton
                                v-if="cloud.canCreate"
                                size="sm"
                                variant="primary"
                                :icon="Plus"
                                :label="$t('New server')"
                                :href="
                                    onWorkspace(
                                        integrationRoutes.show(
                                            {
                                                workspace: slug,
                                                integration: cloud.id,
                                            },
                                            { query: { new: 1 } },
                                        ),
                                    ).url
                                "
                            />
                        </div>
                    </div>
                </div>

                <div
                    v-else-if="method === 'provider'"
                    class="flex flex-col items-start gap-2 p-5"
                >
                    <p class="text-[13.5px]/5 font-medium text-fg-primary">
                        {{ $t('Connect a cloud account first') }}
                    </p>
                    <p class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'Connect Hetzner Cloud in Integrations, then make servers that join on their own, or import the ones you have.',
                            )
                        }}
                    </p>
                    <DashButton
                        size="sm"
                        variant="primary"
                        class="mt-1"
                        :label="$t('Open Integrations')"
                        :href="
                            onWorkspace(workspaceRoutes.integrations(slug)).url
                        "
                    />
                </div>

                <form
                    v-else-if="view === 'policy'"
                    class="flex flex-col gap-4 p-5"
                    @submit.prevent="savePolicy"
                >
                    <button
                        type="button"
                        class="flex w-fit cursor-pointer items-center gap-1.5 rounded-sm text-[13px]/5 text-fg-muted hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                        @click="view = 'pick'"
                    >
                        <ArrowLeft class="size-3.5" :stroke-width="1.75" />
                        {{ $t('New policy') }}
                    </button>
                    <label class="flex flex-col gap-1.5">
                        <span class="text-[12.5px]/4 text-fg-tertiary">{{
                            $t('Name')
                        }}</span>
                        <input
                            v-model="newPolicy.name"
                            type="text"
                            maxlength="60"
                            required
                            autofocus
                            :placeholder="$t('e.g. Production')"
                            :class="fieldClass"
                        />
                    </label>
                    <div class="dash-card flex flex-col">
                        <label
                            v-for="[key, title, body] in [
                                [
                                    'discovery',
                                    $t('Services and ports'),
                                    $t(
                                        'What runs, whether it’s up, and the ports it listens on',
                                    ),
                                ],
                                [
                                    'logs',
                                    $t('Logs'),
                                    $t('Service logs, as they are'),
                                ],
                                [
                                    'security_watch',
                                    $t('Security checks'),
                                    $t(
                                        'SSH settings, failed sign-ins and whether security updates are on',
                                    ),
                                ],
                            ] as const"
                            :key="key"
                            class="flex cursor-pointer items-center gap-4 border-b-[0.5px] border-edge-row px-4 py-2.5 last:border-b-0"
                        >
                            <span class="flex min-w-0 grow flex-col">
                                <span
                                    class="text-[13px]/5 font-medium text-fg-primary"
                                    >{{ title }}</span
                                >
                                <span
                                    class="text-[12.5px]/4 text-fg-tertiary"
                                    >{{ body }}</span
                                >
                            </span>
                            <ToggleSwitch
                                v-model="newPolicy[key]"
                                :label="title"
                            />
                        </label>
                    </div>
                    <p class="text-[12.5px]/4 text-fg-muted">
                        {{
                            $t(
                                'Health is always sent. Updates and the rest copy :name; change them in Manage policies.',
                                {
                                    name:
                                        chosenPolicy?.name ?? $t('the default'),
                                },
                            )
                        }}
                    </p>
                    <p
                        v-if="formError"
                        role="alert"
                        class="text-[13px]/5 text-status-down"
                    >
                        {{ formError }}
                    </p>
                    <div class="flex justify-end gap-2">
                        <DashButton
                            size="sm"
                            :label="$t('Cancel')"
                            @click="view = 'pick'"
                        />
                        <DashButton
                            size="sm"
                            type="submit"
                            :label="$t('Create policy')"
                            :loading="saving"
                            :disabled="!newPolicy.name.trim()"
                        />
                    </div>
                </form>

                <div v-else class="flex flex-col gap-2.5 p-5">
                    <div
                        class="flex flex-wrap items-baseline justify-between gap-x-3 gap-y-0.5"
                    >
                        <p class="text-[13px]/5 text-fg-secondary">
                            {{
                                $t(
                                    'Run this on the server, as root or with sudo.',
                                )
                            }}
                        </p>
                        <span
                            v-if="countdown && state !== 'expired'"
                            class="text-[12px]/4 text-fg-faint tabular-nums"
                            >{{
                                $t('One use · expires in :time', {
                                    time: countdown,
                                })
                            }}</span
                        >
                    </div>
                    <div
                        class="min-h-[100px] overflow-x-auto rounded-[10px] border-[0.5px] border-edge-card bg-surface-well px-4 py-3.5"
                    >
                        <p
                            v-if="loading"
                            class="flex items-center gap-2 text-[13px]/5 text-fg-tertiary"
                        >
                            {{ $t('Preparing a one-use install command…') }}
                        </p>
                        <div
                            v-else-if="error"
                            class="flex flex-col items-start gap-2"
                        >
                            <p
                                role="alert"
                                class="text-[13px]/5 text-status-down"
                            >
                                {{ error }}
                            </p>
                            <DashButton
                                size="sm"
                                :label="$t('Try again')"
                                @click="makeCommand"
                            />
                        </div>
                        <code
                            v-else-if="command"
                            class="block font-ui-mono text-[12px]/5 whitespace-pre text-fg-primary"
                            :class="{ 'break-all whitespace-pre-wrap': full }"
                            :aria-label="command"
                            ><span
                                v-for="(line, index) in lines"
                                :key="index"
                                class="block"
                                ><template v-for="(token, at) in line" :key="at"
                                    ><span :class="TONES[token.tone]">{{
                                        token.text
                                    }}</span
                                    >{{
                                        at < line.length - 1 &&
                                        token.tone !== 'key' &&
                                        token.text !== '  '
                                            ? ' '
                                            : ''
                                    }}</template
                                ><span
                                    v-if="index < lines.length - 1"
                                    class="text-fg-muted"
                                    >{{ ' \\' }}</span
                                ></span
                            ></code
                        >
                    </div>
                    <div
                        class="flex items-center gap-3 pt-1"
                        aria-live="polite"
                    >
                        <p
                            v-if="state === 'expired'"
                            class="flex min-w-0 flex-1 flex-wrap items-center gap-x-2 text-[12.5px]/5"
                        >
                            <span class="text-status-pending">{{
                                $t('This command expired')
                            }}</span>
                            <button
                                type="button"
                                class="cursor-pointer text-fg-secondary underline underline-offset-2 hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-(--ds-ring)"
                                @click="makeCommand"
                            >
                                {{ $t('Make a new command') }}
                            </button>
                        </p>
                        <p
                            v-else
                            class="flex min-w-0 flex-1 items-center gap-2 text-[12.5px]/5 text-fg-muted"
                        >
                            <span
                                class="size-1.5 shrink-0 animate-pulse rounded-full bg-dash-blue motion-reduce:animate-none"
                                aria-hidden="true"
                            />
                            <span class="truncate">{{
                                $t('Waiting for the machine to connect…')
                            }}</span>
                        </p>
                        <DashButton
                            variant="primary"
                            icon="copy"
                            :label="$t('Copy command')"
                            :disabled="!command || state === 'expired'"
                            @click="copyCommand"
                        />
                    </div>
                </div>
            </div>

            <div
                v-if="method === 'command' && view === 'pick'"
                class="flex shrink-0 flex-wrap items-center gap-2 border-t-[0.5px] border-edge-row px-5 py-3"
            >
                <span class="text-[12.5px]/[18px] text-fg-tertiary">{{
                    $t('Policy')
                }}</span>
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <button
                            type="button"
                            class="flex h-7 max-w-48 cursor-pointer items-center gap-1.5 rounded-[7px] border-[0.5px] border-edge-control bg-surface-control pr-2 pl-2.5 text-[12.5px]/[18px] font-medium text-fg-primary shadow-card transition-colors hover:border-edge-strong focus-visible:outline-2 focus-visible:outline-(--ds-ring) disabled:opacity-60"
                            :disabled="!options"
                        >
                            <span class="truncate">{{
                                chosenPolicy?.name ?? $t('Default policy')
                            }}</span>
                            <FilledIcon
                                name="chevrons-up-down"
                                :size="12"
                                class="text-fg-muted"
                            />
                        </button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent
                        class="ds-modal min-w-52 font-ui"
                        align="start"
                    >
                        <DropdownMenuItem
                            v-for="policy in options?.policies ?? []"
                            :key="policy.id"
                            @select="pickPolicy(policy.id)"
                        >
                            {{ policy.name }}
                            <span
                                v-if="policy.isDefault"
                                class="text-[12px] text-fg-muted"
                                >{{ $t('Default') }}</span
                            >
                            <Check
                                v-if="policy.id === policyId"
                                class="ml-auto size-3.5"
                            />
                        </DropdownMenuItem>
                        <DropdownMenuSeparator />
                        <DropdownMenuItem @select="startPolicy">
                            <Plus class="size-4" :stroke-width="1.75" />
                            {{ $t('New policy…') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem as-child>
                            <a :href="policiesUrl">
                                <FilledIcon name="settings-fill" />
                                {{ $t('Manage policies') }}
                            </a>
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
                <span class="ml-2 text-[12.5px]/[18px] text-fg-tertiary">{{
                    $t('Tags')
                }}</span>
                <TagPicker
                    v-model="tagNames"
                    :tags="options?.tags ?? []"
                    :disabled="!options"
                />
                <span class="grow" />
                <span
                    v-if="optionsError"
                    class="text-[12px]/4 text-status-down"
                    role="alert"
                    >{{ optionsError }}</span
                >
                <span v-else class="text-[12px]/4 text-fg-faint">{{
                    sends
                }}</span>
            </div>

            <footer
                class="flex shrink-0 flex-col gap-1 border-t-[0.5px] border-edge-row px-5 py-3 text-[12px]/[18px] text-fg-muted"
            >
                <p v-if="method === 'command'">
                    {{
                        $t(
                            'Needs Linux with systemd, sudo, curl and outbound HTTPS. The daemon runs as root.',
                        ) + ' '
                    }}
                    <a
                        :href="`${page.props.appUrl}/install.sh`"
                        target="_blank"
                        rel="noopener"
                        class="text-fg-secondary underline underline-offset-2 hover:text-fg-primary"
                        >{{ $t('Read the install script') }}</a
                    >.
                </p>
                <ExtensionSlot
                    name="workspace/ConnectMachine/footer"
                    :parts="slotParts"
                />
            </footer>
        </DialogContent>
    </Dialog>
</template>
