<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import {
    ArrowLeft,
    Briefcase,
    Check,
    CodeXml,
    Copy,
    Eye,
    LoaderCircle,
    LockKeyhole,
    Server,
} from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import type { Component } from 'vue';
import ExtensionSlot from '@/components/ExtensionSlot.vue';
import ShellCommand from '@/components/workspace/ShellCommand.vue';
import WelcomeBand from '@/components/welcome/WelcomeBand.vue';
import { updateTheme } from '@/composables/useAppearance';
import { track } from '@/lib/analytics';
import { docsUrl } from '@/lib/docs';
import { errorMessage, failIfBad } from '@/lib/errors';
import type { PolicySettings } from '@/lib/machinePolicies';
import { onWorkspace } from '@/lib/workspaceRoute';
import { logout } from '@/routes';
import machinesRoutes from '@/routes/workspace/machines';
import settingsRoutes from '@/routes/workspace/settings';
import welcomeRoutes from '@/routes/workspace/welcome';
import type { Workspace } from '@/types';

// The welcome steps a new workspace goes through before its dashboard: what it runs, what ServerOS
// should do on its servers, then connecting the first one. It's laid out like serveros.com's sign-up
// and onboarding (the form on the navy, the pixel band beside it showing the part of the dashboard
// each step is about), so a self-hosted panel starts the same way. There's no plan to pick.

type Segment = 'own' | 'agency' | 'hosting' | 'exploring';
type Servers = '1' | '2-5' | '6-20' | '20+';
type Step = 'about' | 'control' | 'connect';
type Switch = 'discovery' | 'logs' | 'security_watch' | 'error_reports';

// The panel sends more than these (plans, prices) for older pages; they aren't attributes here.
defineOptions({ inheritAttrs: false });

// What a package adds to the connect step, under the command, until a server joins.
const slotParts = import.meta.glob<Component>(
    '../../../../vendor/serveroshq/*/resources/js/slots/welcome/Welcome/**/*.vue',
    { eager: true, import: 'default' },
);

const props = defineProps<{
    workspace: Workspace;
    answers: {
        segment: Segment | null;
        servers: Servers | null;
        team: boolean | null;
        control: PolicySettings | null;
    };
    presets: Record<Segment, PolicySettings>;
    canConnect: boolean;
    apiUrl: string;
}>();

const steps: Step[] = ['about', 'control', 'connect'];
const step = ref<Step>(
    props.answers.segment === null
        ? 'about'
        : props.answers.control === null
          ? 'control'
          : 'connect',
);
const stepIndex = computed(() => steps.indexOf(step.value));
// "Setting up :workspace", split around the name so it can stand out in any language.
const settingUp = trans('Setting up :workspace', { workspace: '\u0000' }).split(
    '\u0000',
);

const segments: {
    key: Segment;
    icon: Component;
    title: string;
    body: string;
}[] = [
    {
        key: 'own',
        icon: CodeXml,
        title: trans('My own apps and sites'),
        body: trans('A product, side projects or a company’s servers'),
    },
    {
        key: 'agency',
        icon: Briefcase,
        title: trans('Client sites'),
        body: trans('An agency or freelancer looking after clients'),
    },
    {
        key: 'hosting',
        icon: Server,
        title: trans('Hosting for customers'),
        body: trans('VPS, game servers or web hosting you sell'),
    },
    {
        key: 'exploring',
        icon: Eye,
        title: trans('Just looking around'),
        body: trans('Trying it out on a test server'),
    },
];
const serverBands: Servers[] = ['1', '2-5', '6-20', '20+'];

// The band's picture for each step: real screens from the dashboard.
const shots: { step: Step; src: string; shown: number }[] = [
    { step: 'about', src: '/images/welcome/dashboard.webp', shown: 1200 },
    { step: 'control', src: '/images/welcome/services.webp', shown: 690 },
    { step: 'connect', src: '/images/welcome/machines.webp', shown: 1200 },
];

const busy = ref(false);
const failure = ref<string | null>(null);

function show(next: Step): void {
    step.value = next;
    failure.value = null;
    window.scrollTo({ top: 0 });
}

// ---- 1. about ---------------------------------------------------------------

// What ServerOS does on their servers (step 2), set from what they run until they change it.
const control = ref<PolicySettings>({
    ...(props.answers.control ??
        props.presets[props.answers.segment ?? 'own'] ??
        props.presets.own),
});

const segment = ref<Segment | null>(props.answers.segment);
const servers = ref<Servers | null>(props.answers.servers);
const team = ref<boolean | null>(props.answers.team);
const missing = ref<string | null>(null);

watch([segment, servers, team], () => (missing.value = null));

// Picking what they run swaps in its preset, until they've set the switches themselves.
watch(segment, (value) => {
    if (props.answers.control === null && value) {
        control.value = { ...props.presets[value] };
    }
});

function saveAbout(): void {
    if (busy.value) return;
    if (segment.value === null) {
        missing.value = trans('Choose what you’re running.');
        return;
    }
    if (servers.value === null) {
        missing.value = trans('Choose how many servers.');
        return;
    }
    if (team.value === null) {
        missing.value = trans('Choose who’ll use it.');
        return;
    }
    busy.value = true;
    router.post(
        onWorkspace(welcomeRoutes.about(props.workspace.slug)).url,
        { segment: segment.value, servers: servers.value, team: team.value },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                track('welcome_step_completed', {
                    step: 'about',
                    segment: segment.value,
                    servers: servers.value,
                    team: team.value,
                });
                show('control');
            },
            onError: (errors) =>
                (failure.value = Object.values(errors)[0] ?? null),
            onFinish: () => (busy.value = false),
        },
    );
}

// ---- 2. control -------------------------------------------------------------

const switches: { key: Switch; title: string; body: string }[] = [
    {
        key: 'discovery',
        title: trans('Find what’s running'),
        body: trans('Apps, sites and databases already on your servers.'),
    },
    {
        key: 'logs',
        title: trans('Collect logs'),
        body: trans('Your services’ logs, searchable in one place.'),
    },
    {
        key: 'security_watch',
        title: trans('Security checks'),
        body: trans('SSH settings, failed sign-ins and security updates.'),
    },
    {
        key: 'error_reports',
        title: trans('Error reports'),
        body: trans('Daemon crashes, sent to us with secrets removed.'),
    },
];

function saveControl(): void {
    if (busy.value) return;
    busy.value = true;
    router.post(
        onWorkspace(welcomeRoutes.control(props.workspace.slug)).url,
        { ...control.value },
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                track('welcome_step_completed', {
                    step: 'control',
                    segment: segment.value,
                    ...control.value,
                });
                show('connect');
            },
            onError: (errors) =>
                (failure.value = Object.values(errors)[0] ?? null),
            onFinish: () => (busy.value = false),
        },
    );
}

// ---- 3. connect -------------------------------------------------------------

type ConnectState =
    | 'waiting'
    | 'expired'
    | 'enrolled'
    | 'connected'
    | 'discovered';

const method = ref<'command' | 'api'>(
    props.answers.segment === 'hosting' || props.answers.servers === '20+'
        ? 'api'
        : 'command',
);
const command = ref('');
const commandError = ref('');
const enrolmentId = ref<number | null>(null);
const expiresAt = ref<number | null>(null);
const connectState = ref<ConnectState>('waiting');
const machineName = ref<string | null>(null);
const serviceCount = ref(0);
const discovery = ref(true);
const now = ref(Date.now());
let poller: ReturnType<typeof setInterval> | null = null;
let clock: ReturnType<typeof setInterval> | null = null;

function stopPolling(): void {
    if (poller) clearInterval(poller);
    if (clock) clearInterval(clock);
    poller = null;
    clock = null;
}
onBeforeUnmount(stopPolling);

const connected = computed(() =>
    ['enrolled', 'connected', 'discovered'].includes(connectState.value),
);

const expiry = computed(() => {
    if (connected.value) return trans('Used');
    if (connectState.value === 'expired') return trans('Expired');
    if (expiresAt.value === null) return trans('Works once, for 15 minutes');
    const left = Math.max(0, Math.round((expiresAt.value - now.value) / 1000));

    return trans('Works once · :time left', {
        time: `${Math.floor(left / 60)}:${String(left % 60).padStart(2, '0')}`,
    });
});

type StageState = 'idle' | 'wait' | 'done' | 'expired';

const joinStage = computed<{ state: StageState; title: string; body: string }>(
    () => {
        const name = machineName.value ?? trans('Your server');
        if (connected.value) {
            return {
                state: 'done',
                title: trans(':name is connected', { name }),
                body: trans('You’ll find it under Machines.'),
            };
        }
        if (connectState.value === 'expired') {
            return {
                state: 'expired',
                title: trans('That command expired'),
                body: trans('Get a new one, then run it on the server.'),
            };
        }

        return {
            state: command.value ? 'wait' : 'idle',
            title: trans('Waiting for your server'),
            body: trans(
                'Keep this page open. It shows up here when it connects.',
            ),
        };
    },
);

const findStage = computed<{ state: StageState; title: string; body: string }>(
    () => {
        if (connected.value && !discovery.value) {
            return {
                state: 'idle',
                title: trans('Finding what’s running is off'),
                body: trans('Turn it on in Settings when you want it.'),
            };
        }
        if (connectState.value === 'discovered') {
            return {
                state: 'done',
                title:
                    serviceCount.value === 1
                        ? trans('Found 1 service')
                        : trans('Found :count services', {
                              count: String(serviceCount.value),
                          }),
                body: trans('You’ll find them under Services.'),
            };
        }
        if (connected.value) {
            return {
                state: 'wait',
                title: trans('Finding what’s running'),
                body: trans('Looking at its apps, sites, databases and ports.'),
            };
        }

        return {
            state: 'idle',
            title: trans('Find what’s running'),
            body: trans('Apps, sites and databases, with the ports they use.'),
        };
    },
);

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function poll(): Promise<void> {
    if (enrolmentId.value === null || document.visibilityState !== 'visible')
        return;
    try {
        const route = machinesRoutes.connect.status({
            workspace: props.workspace.slug,
            enrolment: enrolmentId.value,
        });
        const response = await fetch(onWorkspace(route).url, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
            cache: 'no-store',
        });
        if (!response.ok) return;
        const result = await response.json();
        const before = connectState.value;
        connectState.value = result.state;
        machineName.value = result.machineName;
        serviceCount.value = result.services;
        discovery.value = result.discovery ?? true;
        if (result.state !== before && result.state !== 'waiting') {
            track('welcome_connect_state', { state: result.state });
        }
        if (
            result.state === 'expired' ||
            result.state === 'discovered' ||
            (connected.value && !discovery.value)
        ) {
            stopPolling();
        }
    } catch {}
}

async function createCommand(): Promise<void> {
    if (!props.canConnect) return;
    commandError.value = '';
    command.value = '';
    expiresAt.value = null;
    connectState.value = 'waiting';
    stopPolling();
    try {
        const url = onWorkspace(
            machinesRoutes.connect(props.workspace.slug),
        ).url;
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({ replace: true }),
        });
        await failIfBad(response);
        const result = await response.json();
        command.value = result.command;
        enrolmentId.value = result.enrolmentId;
        expiresAt.value = Date.parse(result.expiresAt);
        poller = setInterval(poll, 4000);
        clock = setInterval(() => (now.value = Date.now()), 1000);
    } catch (cause) {
        commandError.value = errorMessage(
            cause,
            trans('Could not make an install command.'),
        );
    }
}

watch(
    step,
    (value) => {
        if (value === 'connect' && command.value === '') void createCommand();
    },
    { immediate: true },
);

const copied = ref<'command' | 'snippet' | null>(null);

async function copy(which: 'command' | 'snippet'): Promise<void> {
    copied.value = which;
    try {
        await navigator.clipboard.writeText(
            which === 'command' ? command.value : apiSnippet.value,
        );
        track('welcome_command_copied', { method: method.value });
    } catch {
        copied.value = null;
        failure.value = trans('Could not copy. Select it and copy it by hand.');
        return;
    }
    window.setTimeout(() => (copied.value = null), 1500);
}

const apiKey = ref('');
const apiKeyBusy = ref(false);
const apiKeyError = ref('');

async function createApiKey(): Promise<void> {
    if (apiKeyBusy.value) return;
    apiKeyBusy.value = true;
    apiKeyError.value = '';
    try {
        const url = onWorkspace(
            settingsRoutes.api.keys.store(props.workspace.slug),
        ).url;
        const response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify({ name: 'Provisioning', access: 'write' }),
        });
        await failIfBad(response);
        const result = await response.json();
        apiKey.value = result.secret;
        track('welcome_api_key_created');
    } catch (cause) {
        apiKeyError.value = errorMessage(cause, trans('Could not make a key.'));
    } finally {
        apiKeyBusy.value = false;
    }
}

const apiSnippet = computed(
    () =>
        `curl -X POST ${props.apiUrl} \\\n  -H "Authorization: Bearer ${apiKey.value || 'sos_your_key'}" \\\n  -H "Content-Type: application/json" \\\n  -d '{"expiresInMinutes": 60}'`,
);

// ---- finishing --------------------------------------------------------------

const leaving = ref<'skip' | 'finish' | null>(null);

function finish(skipped: boolean): void {
    if (leaving.value) return;
    leaving.value = skipped && step.value !== 'connect' ? 'skip' : 'finish';
    stopPolling();
    track(skipped ? 'welcome_skipped' : 'welcome_finished', {
        step: step.value,
        connected: connected.value,
    });
    router.post(
        onWorkspace(welcomeRoutes.finish(props.workspace.slug)).url,
        { skipped_at: skipped ? step.value : null },
        { onFinish: () => (leaving.value = null) },
    );
}

function signOut(): void {
    stopPolling();
    router.post(logout().url);
}

track('welcome_viewed', { step: step.value });

// The page is drawn on the navy, whatever the dashboard's theme.
onMounted(() => updateTheme('dark'));
onBeforeUnmount(() =>
    updateTheme(
        (localStorage.getItem('appearance') as Parameters<
            typeof updateTheme
        >[0]) ?? 'system',
    ),
);
</script>

<template>
    <Head :title="$t('Welcome')" />
    <div class="welcome flex min-h-svh font-ui text-white antialiased">
        <div
            class="flex min-w-0 flex-1 flex-col px-5 pt-6 pb-8 sm:px-8 sm:pt-7"
        >
            <header class="flex items-center justify-between gap-4">
                <span class="flex items-center gap-[9px] text-white">
                    <img
                        src="/images/landing/serveros-logo.svg"
                        alt=""
                        class="size-[20px] object-contain"
                    />
                    <span
                        class="text-[19px]/[22px] font-semibold tracking-[-0.03em]"
                        >ServerOS</span
                    >
                </span>
                <button type="button" class="wl-quiet" @click="signOut">
                    {{ $t('Sign out') }}
                </button>
            </header>

            <main
                class="flex flex-1 flex-col items-center justify-center py-14"
            >
                <div class="w-full max-w-[400px]">
                    <!-- Where they are: the workspace, and this step out of three -->
                    <div class="mb-8">
                        <div
                            class="flex items-center justify-between gap-3 text-[12px]/4 text-(--wl-muted)"
                        >
                            <span class="min-w-0 truncate"
                                >{{ settingUp[0]
                                }}<span class="text-white">{{
                                    workspace.name
                                }}</span
                                >{{ settingUp[1] }}</span
                            >
                            <span class="shrink-0 tabular-nums">
                                {{
                                    $t('Step :step of :total', {
                                        step: String(stepIndex + 1),
                                        total: String(steps.length),
                                    })
                                }}
                            </span>
                        </div>
                        <div class="mt-2.5 flex gap-1.5" aria-hidden="true">
                            <span
                                v-for="(name, index) in steps"
                                :key="name"
                                class="wl-bar"
                                :data-on="index <= stepIndex || undefined"
                            />
                        </div>
                    </div>

                    <!-- 1. What they run -->
                    <section v-if="step === 'about'" aria-labelledby="wl-about">
                        <h1 id="wl-about" class="wl-title">
                            {{ $t('What are you running?') }}
                        </h1>
                        <p class="wl-lede">
                            {{
                                $t(
                                    'We’ll set ServerOS up to match. You can change it later.',
                                )
                            }}
                        </p>
                        <p v-if="failure" role="alert" class="wl-alert">
                            {{ failure }}
                        </p>

                        <form
                            class="mt-6"
                            novalidate
                            @submit.prevent="saveAbout"
                        >
                            <fieldset class="wl-card">
                                <legend class="sr-only">
                                    {{ $t('What are you running?') }}
                                </legend>
                                <label
                                    v-for="option in segments"
                                    :key="option.key"
                                    class="wl-option"
                                >
                                    <input
                                        v-model="segment"
                                        type="radio"
                                        name="segment"
                                        :value="option.key"
                                        class="sr-only"
                                    />
                                    <span class="wl-icon">
                                        <component
                                            :is="option.icon"
                                            class="size-4"
                                            aria-hidden="true"
                                        />
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span class="wl-row-title">{{
                                            option.title
                                        }}</span>
                                        <span class="wl-row-body">{{
                                            option.body
                                        }}</span>
                                    </span>
                                    <span class="wl-radio" aria-hidden="true" />
                                </label>
                            </fieldset>

                            <div class="wl-card mt-3">
                                <div
                                    class="wl-row"
                                    role="radiogroup"
                                    aria-labelledby="wl-servers"
                                >
                                    <span
                                        id="wl-servers"
                                        class="text-[13px]/5 text-(--wl-soft)"
                                        >{{ $t('How many servers') }}</span
                                    >
                                    <div class="wl-seg">
                                        <label
                                            v-for="band in serverBands"
                                            :key="band"
                                        >
                                            <input
                                                v-model="servers"
                                                type="radio"
                                                name="servers"
                                                :value="band"
                                                class="sr-only"
                                            />
                                            {{ band.replace('-', '–') }}
                                        </label>
                                    </div>
                                </div>
                                <div
                                    class="wl-row"
                                    role="radiogroup"
                                    aria-labelledby="wl-team"
                                >
                                    <span
                                        id="wl-team"
                                        class="text-[13px]/5 text-(--wl-soft)"
                                        >{{ $t('Who’ll use it') }}</span
                                    >
                                    <div class="wl-seg">
                                        <label>
                                            <input
                                                v-model="team"
                                                type="radio"
                                                name="team"
                                                :value="false"
                                                class="sr-only"
                                            />
                                            {{ $t('Just me') }}
                                        </label>
                                        <label>
                                            <input
                                                v-model="team"
                                                type="radio"
                                                name="team"
                                                :value="true"
                                                class="sr-only"
                                            />
                                            {{ $t('A team') }}
                                        </label>
                                    </div>
                                </div>
                            </div>

                            <p
                                v-if="missing"
                                role="alert"
                                class="mt-3 text-[12px]/4 text-(--wl-danger)"
                            >
                                {{ missing }}
                            </p>
                            <button
                                type="submit"
                                class="wl-btn wl-btn-primary mt-6 w-full"
                                :disabled="busy"
                            >
                                <LoaderCircle
                                    v-if="busy"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                {{ busy ? $t('Saving…') : $t('Continue') }}
                            </button>
                        </form>
                        <p class="mt-5 text-center">
                            <button
                                type="button"
                                class="wl-quiet"
                                :disabled="leaving !== null"
                                @click="finish(true)"
                            >
                                {{ $t('Skip for now') }}
                            </button>
                        </p>
                    </section>

                    <!-- 2. What ServerOS should do -->
                    <section
                        v-else-if="step === 'control'"
                        aria-labelledby="wl-control"
                    >
                        <h1 id="wl-control" class="wl-title">
                            {{ $t('What should ServerOS do?') }}
                        </h1>
                        <p class="wl-lede">
                            {{
                                $t(
                                    'Every server you connect follows these. You can change them in Settings.',
                                )
                            }}
                        </p>
                        <p v-if="failure" role="alert" class="wl-alert">
                            {{ failure }}
                        </p>

                        <form
                            class="mt-6"
                            novalidate
                            @submit.prevent="saveControl"
                        >
                            <div class="wl-card">
                                <label
                                    v-for="item in switches"
                                    :key="item.key"
                                    class="wl-row wl-row-switch cursor-pointer"
                                >
                                    <span class="min-w-0">
                                        <span class="wl-row-title">{{
                                            item.title
                                        }}</span>
                                        <span class="wl-row-body">{{
                                            item.body
                                        }}</span>
                                    </span>
                                    <input
                                        v-model="control[item.key]"
                                        type="checkbox"
                                        role="switch"
                                        class="wl-switch"
                                    />
                                </label>
                            </div>
                            <p
                                class="mt-3 flex items-start gap-2 text-[12px]/4 text-(--wl-muted)"
                            >
                                <LockKeyhole
                                    class="mt-px size-3.5 shrink-0"
                                    aria-hidden="true"
                                />
                                {{
                                    $t(
                                        'Health checks are always on. Files and database contents never leave your server.',
                                    )
                                }}
                            </p>

                            <button
                                type="submit"
                                class="wl-btn wl-btn-primary mt-6 w-full"
                                :disabled="busy"
                            >
                                <LoaderCircle
                                    v-if="busy"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                {{ busy ? $t('Saving…') : $t('Continue') }}
                            </button>
                        </form>
                        <div
                            class="mt-5 flex items-center justify-between gap-3"
                        >
                            <button
                                type="button"
                                class="wl-quiet"
                                @click="show('about')"
                            >
                                <ArrowLeft
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                {{ $t('Back') }}
                            </button>
                            <button
                                type="button"
                                class="wl-quiet"
                                :disabled="leaving !== null"
                                @click="finish(true)"
                            >
                                {{ $t('Skip for now') }}
                            </button>
                        </div>
                    </section>

                    <!-- 3. Connect a server -->
                    <section v-else aria-labelledby="wl-connect">
                        <h1 id="wl-connect" class="wl-title">
                            {{ $t('Connect your first server') }}
                        </h1>
                        <p class="wl-lede">
                            {{
                                $t(
                                    'Run this on the server as root. The first scan only reads, so nothing restarts or changes.',
                                )
                            }}
                        </p>
                        <p v-if="failure" role="alert" class="wl-alert">
                            {{ failure }}
                        </p>

                        <p
                            v-if="!canConnect"
                            class="mt-6 rounded-lg bg-[#f5a524]/10 px-3 py-2.5 text-[13px]/5 text-[#f5c46b]"
                        >
                            {{
                                $t(
                                    'Connecting servers isn’t available just yet. You can do it from Machines later.',
                                )
                            }}
                        </p>

                        <div v-else class="mt-6">
                            <div
                                class="wl-seg wl-seg-full"
                                role="radiogroup"
                                :aria-label="$t('How to connect')"
                            >
                                <label>
                                    <input
                                        v-model="method"
                                        type="radio"
                                        name="method"
                                        value="command"
                                        class="sr-only"
                                    />
                                    {{ $t('One command') }}
                                </label>
                                <label>
                                    <input
                                        v-model="method"
                                        type="radio"
                                        name="method"
                                        value="api"
                                        class="sr-only"
                                    />
                                    {{ $t('Provisioning API') }}
                                </label>
                            </div>

                            <!-- One command -->
                            <div v-if="method === 'command'" class="mt-3">
                                <div
                                    v-if="commandError"
                                    class="wl-alert mt-0! flex items-start gap-3"
                                    role="alert"
                                >
                                    <span class="min-w-0 flex-1">{{
                                        commandError
                                    }}</span>
                                    <button
                                        type="button"
                                        class="wl-btn wl-btn-secondary wl-btn-sm"
                                        @click="createCommand"
                                    >
                                        {{ $t('Try again') }}
                                    </button>
                                </div>
                                <div v-else class="wl-well">
                                    <div
                                        class="px-3.5 py-3 [&_code]:text-[11.5px]/[19px]"
                                    >
                                        <ShellCommand
                                            v-if="command"
                                            :command="command"
                                        />
                                        <code
                                            v-else
                                            class="block font-ui-mono text-[11.5px]/[19px] text-(--wl-muted)"
                                            >{{
                                                $t('Making your command…')
                                            }}</code
                                        >
                                    </div>
                                    <div class="wl-well-foot">
                                        <span
                                            class="text-[12px]/4 text-(--wl-muted) tabular-nums"
                                            >{{ expiry }}</span
                                        >
                                        <button
                                            type="button"
                                            class="wl-btn wl-btn-secondary wl-btn-sm"
                                            :disabled="!command"
                                            @click="copy('command')"
                                        >
                                            <Check
                                                v-if="copied === 'command'"
                                                class="size-3.5 text-(--wl-ok)"
                                                aria-hidden="true"
                                            />
                                            <Copy
                                                v-else
                                                class="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {{
                                                copied === 'command'
                                                    ? $t('Copied')
                                                    : $t('Copy')
                                            }}
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <!-- Provisioning API -->
                            <div v-else class="mt-3">
                                <div
                                    class="wl-card flex items-center gap-3 px-3.5 py-3"
                                >
                                    <p
                                        class="min-w-0 flex-1 text-[12px]/4"
                                        :class="
                                            apiKey
                                                ? 'text-(--wl-ok)'
                                                : apiKeyError
                                                  ? 'text-(--wl-danger)'
                                                  : 'text-(--wl-muted)'
                                        "
                                    >
                                        {{
                                            apiKey
                                                ? $t(
                                                      'Key added below. Copy it now: it won’t be shown again.',
                                                  )
                                                : apiKeyError ||
                                                  $t(
                                                      'Your provisioning script needs an API key to add servers.',
                                                  )
                                        }}
                                    </p>
                                    <button
                                        v-if="!apiKey"
                                        type="button"
                                        class="wl-btn wl-btn-secondary wl-btn-sm"
                                        :disabled="apiKeyBusy"
                                        @click="createApiKey"
                                    >
                                        <LoaderCircle
                                            v-if="apiKeyBusy"
                                            class="size-3.5 animate-spin"
                                            aria-hidden="true"
                                        />
                                        {{
                                            apiKeyBusy
                                                ? $t('Making a key…')
                                                : $t('Create a key')
                                        }}
                                    </button>
                                </div>
                                <div class="wl-well mt-2">
                                    <pre
                                        class="px-3.5 py-3 font-ui-mono text-[11.5px]/[19px] [overflow-wrap:anywhere] whitespace-pre-wrap text-(--wl-soft)"
                                        >{{ apiSnippet }}</pre>
                                    <div class="wl-well-foot">
                                        <span
                                            class="text-[12px]/4 text-(--wl-muted)"
                                            >{{
                                                $t(
                                                    'Each call gives a one-time token for one server.',
                                                )
                                            }}</span
                                        >
                                        <button
                                            type="button"
                                            class="wl-btn wl-btn-secondary wl-btn-sm"
                                            @click="copy('snippet')"
                                        >
                                            <Check
                                                v-if="copied === 'snippet'"
                                                class="size-3.5 text-(--wl-ok)"
                                                aria-hidden="true"
                                            />
                                            <Copy
                                                v-else
                                                class="size-3.5"
                                                aria-hidden="true"
                                            />
                                            {{
                                                copied === 'snippet'
                                                    ? $t('Copied')
                                                    : $t('Copy')
                                            }}
                                        </button>
                                    </div>
                                </div>
                                <p class="mt-3 text-[12px]/4">
                                    <a
                                        :href="
                                            docsUrl(
                                                $page.props.docsUrl,
                                                '/guides/api',
                                            )
                                        "
                                        target="_blank"
                                        rel="noopener"
                                        class="wl-link"
                                        >{{ $t('Read the API guide') }}</a
                                    >
                                </p>
                            </div>

                            <!-- How it's going: the server joining, then what it finds -->
                            <ol
                                v-if="!commandError"
                                class="wl-card mt-4"
                                aria-live="polite"
                            >
                                <li
                                    v-for="(stage, index) in [
                                        joinStage,
                                        findStage,
                                    ]"
                                    :key="index"
                                    class="wl-stage"
                                    :data-state="stage.state"
                                >
                                    <span class="wl-dot" aria-hidden="true">
                                        <LoaderCircle
                                            v-if="stage.state === 'wait'"
                                            class="size-4 animate-spin"
                                        />
                                        <Check
                                            v-else-if="stage.state === 'done'"
                                            class="size-3"
                                            :stroke-width="3"
                                        />
                                    </span>
                                    <span class="min-w-0 flex-1">
                                        <span
                                            class="wl-row-title text-inherit!"
                                            >{{ stage.title }}</span
                                        >
                                        <span class="wl-row-body">{{
                                            stage.body
                                        }}</span>
                                    </span>
                                    <button
                                        v-if="stage.state === 'expired'"
                                        type="button"
                                        class="wl-btn wl-btn-secondary wl-btn-sm"
                                        @click="createCommand"
                                    >
                                        {{ $t('Get a new one') }}
                                    </button>
                                </li>
                            </ol>

                            <ExtensionSlot
                                v-if="!connected"
                                name="welcome/Welcome/connect"
                                :parts="slotParts"
                            />
                        </div>

                        <button
                            type="button"
                            class="wl-btn mt-6 w-full"
                            :class="
                                connected
                                    ? 'wl-btn-primary'
                                    : 'wl-btn-secondary'
                            "
                            :disabled="leaving !== null"
                            @click="finish(!connected)"
                        >
                            <LoaderCircle
                                v-if="leaving === 'finish'"
                                class="size-4 animate-spin"
                                aria-hidden="true"
                            />
                            {{
                                leaving === 'finish'
                                    ? $t('One moment…')
                                    : connected
                                      ? $t('Open dashboard')
                                      : $t('I’ll do this later')
                            }}
                        </button>
                        <div class="mt-5">
                            <button
                                type="button"
                                class="wl-quiet"
                                @click="show('control')"
                            >
                                <ArrowLeft
                                    class="size-3.5"
                                    aria-hidden="true"
                                />
                                {{ $t('Back') }}
                            </button>
                        </div>
                    </section>
                </div>
            </main>
        </div>

        <WelcomeBand class="hidden lg:block">
            <div
                v-for="shot in shots"
                :key="shot.step"
                class="wl-shot"
                :data-on="shot.step === step || undefined"
                :style="{ width: `${shot.shown}px` }"
            >
                <img :src="shot.src" alt="" loading="lazy" decoding="async" />
            </div>
        </WelcomeBand>
    </div>
</template>

<style scoped>
.welcome {
    --wl-ground: #14131e;
    --wl-surface: #1a1927;
    --wl-sunk: #0f0e18;
    --wl-royal: #4455d9;
    --wl-muted: #8b8e98;
    --wl-soft: #b4b6c0;
    --wl-ok: #7ee2a8;
    --wl-danger: #ff9592;
    --wl-ease: cubic-bezier(0.23, 1, 0.32, 1);
    background: var(--wl-ground);
}

.wl-title {
    font-size: 24px;
    line-height: 30px;
    font-weight: 500;
    letter-spacing: -0.03em;
    text-wrap: balance;
}
.wl-lede {
    margin-top: 8px;
    font-size: 13px;
    line-height: 20px;
    color: var(--wl-muted);
    text-wrap: pretty;
}
.wl-alert {
    margin-top: 24px;
    border-radius: 8px;
    background: rgb(255 149 146 / 0.1);
    padding: 10px 12px;
    font-size: 13px;
    line-height: 20px;
    color: var(--wl-danger);
    box-shadow: inset 0 0 0 0.5px rgb(255 149 146 / 0.25);
}
.wl-link {
    color: #fff;
    text-decoration: underline;
    text-decoration-color: rgb(255 255 255 / 0.25);
    text-underline-offset: 3px;
}
.wl-link:hover {
    text-decoration-color: rgb(255 255 255 / 0.7);
}

/* Buttons, as the sign-in pages draw them on the navy */
.wl-btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 6px;
    height: 36px;
    padding-inline: 14px;
    border-radius: 8px;
    border: 0.5px solid transparent;
    font-size: 13px;
    line-height: 20px;
    font-weight: 500;
    letter-spacing: -0.01em;
    white-space: nowrap;
    cursor: pointer;
    box-shadow:
        0 1px 2px rgb(0 0 0 / 0.45),
        0 3px 4px -2px rgb(0 0 0 / 0.3);
    transition:
        filter 150ms var(--wl-ease),
        transform 150ms var(--wl-ease);
}
.wl-btn:active {
    transform: scale(0.97);
}
.wl-btn:disabled {
    cursor: default;
    opacity: 0.6;
}
.wl-btn-primary {
    color: #fff;
    background: var(--wl-royal);
    border-color: var(--wl-royal);
    box-shadow:
        inset 0 1px 0 rgb(255 255 255 / 0.14),
        0 1px 2px rgb(0 0 0 / 0.45),
        0 3px 4px -2px rgb(0 0 0 / 0.3);
}
.wl-btn-secondary {
    color: #fff;
    background: linear-gradient(to bottom, #262536, #1f1e2d);
    border-color: #343349;
}
.wl-btn-sm {
    flex-shrink: 0;
    height: 28px;
    padding-inline: 10px;
    border-radius: 6px;
    font-size: 12px;
}
.wl-quiet {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    font-size: 13px;
    line-height: 20px;
    color: var(--wl-muted);
    cursor: pointer;
    transition: color 150ms var(--wl-ease);
}
.wl-quiet:hover {
    color: #fff;
}
@media (hover: hover) and (pointer: fine) {
    .wl-btn-primary:hover:not(:disabled) {
        background: #5566e3;
        border-color: #5566e3;
    }
    .wl-btn-secondary:hover:not(:disabled) {
        filter: brightness(1.12);
    }
}
@media (pointer: coarse) {
    .wl-btn:not(.wl-btn-sm) {
        height: 44px;
    }
}
.wl-btn:focus-visible,
.wl-quiet:focus-visible,
.wl-link:focus-visible {
    outline: 2px solid var(--wl-muted);
    outline-offset: 2px;
}

/* Progress */
.wl-bar {
    flex: 1 1 0%;
    height: 3px;
    border-radius: 999px;
    background: rgb(255 255 255 / 0.1);
    transition: background-color 300ms var(--wl-ease);
}
.wl-bar[data-on] {
    background: #6d7cf0;
}

/* Cards on the navy: a raised surface, rows split by hairlines */
.wl-card {
    min-width: 0;
    overflow: hidden;
    border-radius: 10px;
    background: var(--wl-surface);
    box-shadow:
        inset 0 0 0 0.5px rgb(255 255 255 / 0.1),
        0 1px 2px rgb(0 0 0 / 0.35);
}
.wl-card > :not(legend) + :not(legend) {
    border-top: 0.5px solid rgb(255 255 255 / 0.07);
}
.wl-row {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 8px 16px;
    padding: 10px 10px 10px 14px;
}
.wl-row-switch {
    flex-wrap: nowrap;
    padding-right: 14px;
}
.wl-row-title {
    display: block;
    font-size: 13px;
    line-height: 20px;
    font-weight: 500;
    letter-spacing: -0.01em;
    color: #fff;
}
.wl-row-body {
    display: block;
    font-size: 12px;
    line-height: 16px;
    color: var(--wl-muted);
}

/* What they run: one row each, picked like a radio */
.wl-option {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 11px 14px 11px 12px;
    cursor: pointer;
    transition: background-color 150ms var(--wl-ease);
}
.wl-option:has(:checked) {
    background: rgb(68 85 217 / 0.14);
}
.wl-option:has(:focus-visible) {
    outline: 2px solid var(--wl-muted);
    outline-offset: -2px;
}
.wl-icon {
    display: grid;
    flex-shrink: 0;
    place-items: center;
    width: 30px;
    height: 30px;
    border-radius: 8px;
    color: var(--wl-muted);
    background: #222132;
    box-shadow: inset 0 0 0 0.5px rgb(255 255 255 / 0.1);
    transition:
        color 150ms var(--wl-ease),
        background-color 150ms var(--wl-ease);
}
.wl-option:has(:checked) .wl-icon {
    color: #fff;
    background: var(--wl-royal);
    box-shadow: inset 0 1px 0 rgb(255 255 255 / 0.16);
}
.wl-radio {
    position: relative;
    flex-shrink: 0;
    width: 16px;
    height: 16px;
    border-radius: 999px;
    box-shadow: inset 0 0 0 1px rgb(255 255 255 / 0.22);
    transition: background-color 150ms var(--wl-ease);
}
.wl-radio::after {
    content: '';
    position: absolute;
    inset: 5px;
    border-radius: 999px;
    background: #fff;
    scale: 0;
    transition: scale 200ms var(--wl-ease);
}
.wl-option:has(:checked) .wl-radio {
    background: var(--wl-royal);
    box-shadow: none;
}
.wl-option:has(:checked) .wl-radio::after {
    scale: 1;
}

/* Segmented control: a well, with the choice raised in it */
.wl-seg {
    display: inline-flex;
    gap: 2px;
    padding: 2px;
    border-radius: 9px;
    background: var(--wl-sunk);
    box-shadow:
        inset 0 0 0 0.5px rgb(255 255 255 / 0.08),
        inset 0 1px 2px rgb(0 0 0 / 0.45);
}
.wl-seg-full {
    display: flex;
    width: 100%;
}
.wl-seg-full > label {
    flex: 1 1 0%;
}
.wl-seg > label {
    display: grid;
    place-items: center;
    height: 28px;
    min-width: 38px;
    padding-inline: 10px;
    border-radius: 7px;
    font-size: 12px;
    line-height: 16px;
    color: var(--wl-muted);
    white-space: nowrap;
    cursor: pointer;
    transition: color 150ms var(--wl-ease);
}
.wl-seg > label:has(:checked) {
    color: #fff;
    background: linear-gradient(to bottom, #2c2b3e, #252434);
    box-shadow:
        inset 0 0 0 0.5px #3a3950,
        inset 0 1px 0 rgb(255 255 255 / 0.06),
        0 1px 2px rgb(0 0 0 / 0.4);
}
.wl-seg > label:has(:focus-visible) {
    outline: 2px solid var(--wl-muted);
    outline-offset: 1px;
}
@media (hover: hover) and (pointer: fine) {
    .wl-option:hover:not(:has(:checked)) {
        background: rgb(255 255 255 / 0.025);
    }
    .wl-seg > label:hover {
        color: #fff;
    }
}
@media (pointer: coarse) {
    .wl-seg > label {
        height: 40px;
        font-size: 14px;
    }
}

/* Switch */
.wl-switch {
    appearance: none;
    position: relative;
    flex-shrink: 0;
    width: 36px;
    height: 20px;
    border-radius: 999px;
    background-color: #2a2a3a;
    box-shadow:
        inset 0 0 0 0.5px #3a3a4d,
        inset 0 1px 2px rgb(0 0 0 / 0.4);
    cursor: pointer;
    transition: background-color 150ms var(--wl-ease);
}
.wl-switch::before {
    content: '';
    position: absolute;
    top: 2px;
    left: 2px;
    width: 16px;
    height: 16px;
    border-radius: 999px;
    background-color: var(--wl-muted);
    box-shadow: 0 1px 2px rgb(0 0 0 / 0.5);
    transition:
        translate 250ms var(--wl-ease),
        background-color 150ms var(--wl-ease);
}
.wl-switch:checked {
    background-color: var(--wl-royal);
    box-shadow: inset 0 1px 0 rgb(255 255 255 / 0.14);
}
.wl-switch:checked::before {
    translate: 16px 0;
    background-color: #fff;
}
.wl-switch:focus-visible {
    outline: 2px solid var(--wl-muted);
    outline-offset: 2px;
}

/* The command, sunk into the page like the sign-in fields */
.wl-well {
    overflow: hidden;
    border-radius: 10px;
    background: var(--wl-sunk);
    box-shadow:
        inset 0 0 0 0.5px rgb(255 255 255 / 0.1),
        inset 0 1px 2px rgb(0 0 0 / 0.45);
}
.wl-well-foot {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 6px 6px 6px 14px;
    border-top: 0.5px solid rgb(255 255 255 / 0.07);
}

/* How it's going: waiting spins, done ticks green, the rest wait their turn */
.wl-stage {
    display: flex;
    align-items: center;
    gap: 12px;
    padding: 11px 10px 11px 14px;
    color: #fff;
}
.wl-stage[data-state='idle'] {
    color: var(--wl-muted);
}
.wl-dot {
    display: grid;
    flex-shrink: 0;
    place-items: center;
    width: 18px;
    height: 18px;
    border-radius: 999px;
    box-shadow: inset 0 0 0 1px rgb(255 255 255 / 0.18);
}
.wl-stage[data-state='wait'] .wl-dot {
    color: #8e9bff;
    box-shadow: none;
}
.wl-stage[data-state='done'] .wl-dot {
    color: #0b1a10;
    background: var(--wl-ok);
    box-shadow: none;
}
.wl-stage[data-state='expired'] .wl-dot {
    box-shadow: inset 0 0 0 1px rgb(255 255 255 / 0.3);
}

/* The band: one real screen per step, swapped as the steps change */
.wl-shot {
    position: absolute;
    top: 24%;
    left: 10%;
    overflow: hidden;
    border: 1px solid rgb(255 255 255 / 0.16);
    border-right: 0;
    background: #181818;
    box-shadow:
        0 1px 2px rgb(20 19 30 / 0.5),
        0 32px 80px -24px rgb(20 19 30 / 0.85);
    opacity: 0;
    translate: 0 12px;
    transition:
        opacity 420ms var(--wl-ease),
        translate 520ms var(--wl-ease);
}
.wl-shot[data-on] {
    opacity: 1;
    translate: 0 0;
}
.wl-shot img {
    display: block;
    width: 100%;
    height: auto;
    user-select: none;
}
@media (prefers-reduced-motion: reduce) {
    .wl-shot {
        translate: 0 0;
        transition: opacity 200ms linear;
    }
}
</style>
