<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { LoaderCircle } from '@lucide/vue';
import { SolarPower as Power } from '@/lib/solarIcons';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import { daysAgo } from '@/components/updates/updates';
import { localInput, tomorrowEarly } from '@/lib/localInput';
import { toast } from '@/lib/toast';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import LongNames from '@/components/machines/LongNames.vue';
import StaleServicesNote from '@/components/machines/StaleServicesNote.vue';
import {
    suspectLostReply,
    watchForRestart,
} from '@/composables/usePanelRestart';
import UpdateRestartsNote from '@/components/machines/UpdateRestartsNote.vue';
import type { Restarts } from '@/components/machines/StaleServicesNote.vue';
import WhenPicker from '@/components/workspace/WhenPicker.vue';
import TickBox from '@/components/workspace/TickBox.vue';
import { RequestError, errorMessage, failIfBad, jobReason } from '@/lib/errors';
import { onWorkspace } from '@/lib/workspaceRoute';
import { allPicked, toggle, uniqueUpdates } from '@/lib/updatePicks';
import {
    heldBack,
    listUnits,
    mayRestart,
    restartsKnown,
} from '@/lib/updateRestarts';
import type { HeldBack, UpdateService } from '@/lib/updateRestarts';
import machinesRoutes from '@/routes/workspace/machines';
import type { RouteDefinition } from '@/wayfinder';

const props = withDefaults(
    defineProps<{
        machineId: number;
        machineName: string;
        /** Off, it can't be checked or updated now, only planned for. */
        online?: boolean;
    }>(),
    { online: true },
);
const open = defineModel<boolean>('open', { required: true });
const page = usePage<{ workspace: { slug: string } }>();

function machineArgs() {
    return { workspace: page.props.workspace.slug, machine: props.machineId };
}

type Package = {
    name: string;
    from: string | null;
    to: string | null;
    security: boolean;
    archs?: string[];
    services?: UpdateService[] | null;
};
type Report = {
    manager: string | null;
    packages: Package[];
    rebootRequired: boolean;
    restarts?: Restarts | null;
    applied: boolean;
    held?: string[];
};
type Snapshot = {
    checkedAt: string | null;
    complete: boolean;
    rebootRequired: boolean;
    restarts: Restarts | null;
    held: string[];
    packages: Package[];
    canPick: boolean;
    protected?: string[];
};
type JobStatus = {
    state: string;
    canPick: boolean;
    phase: string | null;
    log: string[];
    error: { message?: string; next_step?: string } | null;
    report: Report | null;
    restarts: {
        failed: { unit: string; message: string | null }[];
        after: Restarts | null;
    } | null;
};

type Step =
    | 'checking'
    | 'ready'
    | 'installing'
    | 'done'
    | 'failed'
    | 'rebooting';

const step = ref<Step>('checking');
const report = ref<Report | null>(null);
const log = ref<string[]>([]);
const error = ref<string | null>(null);
const installedSecurityOnly = ref(false);
const doing = ref<'install' | 'restart'>('install');
const refreshing = ref(false);
const checkedAt = ref<string | null>(null);
const held = ref<string[]>([]);
const refreshError = ref<string | null>(null);
const protectedUnits = ref<string[]>([]);
const when = ref<'now' | 'later'>('now');
const at = ref('');
const sending = ref(false);
const formError = ref<string | null>(null);
// Updates that may restart a protected service, waiting for a yes by name.
const heldConfirm = ref<HeldBack[] | null>(null);
const logBox = useTemplateRef<HTMLElement>('logBox');
let pollTimer: ReturnType<typeof setTimeout> | undefined;
let active = false;

// One row per package name: the name is what installs, so it's the key.
const sorted = computed(() => uniqueUpdates(report.value?.packages ?? []));
const security = computed(() => sorted.value.filter((p) => p.security));
const total = computed(() => sorted.value.length);

const selected = ref<string[]>([]);
const canPick = ref(false);
const allSelected = computed(() => allPicked(selected.value, sorted.value));
const picked = computed(() =>
    canPick.value
        ? sorted.value.filter((p) => selected.value.includes(p.name))
        : sorted.value,
);
const pickedKnown = computed(() => restartsKnown(picked.value));
const pickedRestarts = computed(() => mayRestart(picked.value));
const pickedHeld = computed(() => heldBack(picked.value, protectedUnits.value));
const and = computed(() => trans('and'));
const heldUnits = computed(() => [
    ...new Set((heldConfirm.value ?? []).flatMap((h) => h.units)),
]);
const minAt = computed(() =>
    when.value === 'later'
        ? localInput(new Date(Date.now() + 5 * 60_000))
        : undefined,
);
const maxAt = localInput(new Date(Date.now() + 59 * 86_400_000));
watch(when, (value) => {
    if (value === 'later') at.value ||= tomorrowEarly();
});

const others = computed(() => total.value - security.value.length);
/** How many wait and how old the list is, as one line under the title. */
const summary = computed(() => {
    if (!total.value) return trans('Everything is up to date');
    const secure =
        security.value.length === 1
            ? trans('1 security update')
            : trans(':count security updates', {
                  count: String(security.value.length),
              });
    if (!others.value) return secure;
    if (!security.value.length) {
        return total.value === 1
            ? trans('1 update')
            : trans(':count updates', { count: String(total.value) });
    }

    return `${secure} ${trans('and :count other', { count: String(others.value) })}`;
});

function pick(name: string, on: boolean): void {
    selected.value = toggle(selected.value, name, on);
}

function pickAll(on: boolean): void {
    selected.value = on ? sorted.value.map((p) => p.name) : [];
}

function pickSecurity(): void {
    selected.value = security.value.map((p) => p.name);
}

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function post(
    route: RouteDefinition<'post'>,
    body: object = {},
): Promise<string | null> {
    const response = await fetch(onWorkspace(route).url, {
        method: 'POST',
        credentials: 'same-origin',
        headers: {
            Accept: 'application/json',
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': csrf(),
        },
        body: JSON.stringify(body),
    });
    await failIfBad(response);
    const json = await response.json().catch(() => ({}));
    return json.jobId ?? null;
}

function follow(
    jobId: string,
    onUpdate?: (s: JobStatus) => void,
): Promise<JobStatus> {
    return new Promise((resolve) => {
        const tick = async () => {
            if (!active) return;
            try {
                const response = await fetch(
                    onWorkspace(
                        machinesRoutes.updates.show({
                            ...machineArgs(),
                            job: jobId,
                        }),
                    ).url,
                    {
                        credentials: 'same-origin',
                        headers: { Accept: 'application/json' },
                        cache: 'no-store',
                    },
                );
                const status = (await response.json()) as JobStatus;
                onUpdate?.(status);
                if (!['queued', 'running'].includes(status.state)) {
                    resolve(status);
                    return;
                }
            } catch {}
            pollTimer = setTimeout(tick, 1500);
        };
        void tick();
    });
}

function failure(status: JobStatus): string {
    if (status.state === 'stale')
        return trans(
            'The machine stopped answering. Check it’s online and try again.',
        );
    return jobReason(status.error, trans('That didn’t finish. Try again.'));
}

async function snapshot(): Promise<Snapshot | null> {
    try {
        const response = await fetch(
            onWorkspace(machinesRoutes.updates.snapshot(machineArgs())).url,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
                cache: 'no-store',
            },
        );
        return response.ok ? ((await response.json()) as Snapshot) : null;
    } catch {
        return null;
    }
}

async function check(): Promise<void> {
    error.value = null;
    formError.value = null;
    heldConfirm.value = null;
    refreshError.value = null;
    const kept = await snapshot();
    if (!active) return;
    if (kept?.checkedAt) {
        report.value = {
            manager: null,
            packages: kept.packages,
            rebootRequired: kept.rebootRequired,
            restarts: kept.restarts,
            applied: false,
        };
        pickAll(true);
        canPick.value = kept.canPick;
        checkedAt.value = kept.checkedAt;
        held.value = kept.held;
        protectedUnits.value = kept.protected ?? [];
        step.value = 'ready';
        if (!props.online) {
            when.value = 'later';
            return;
        }
        refreshing.value = true;
    } else {
        report.value = null;
        step.value = 'checking';
    }
    try {
        const jobId = await post(machinesRoutes.updates.check(machineArgs()));
        if (!jobId) throw new Error('Couldn’t start the check.');
        const status = await follow(jobId);
        if (status.state !== 'succeeded' || !status.report) {
            throw new Error(failure(status));
        }
        if (!active || (step.value !== 'ready' && step.value !== 'checking')) {
            return;
        }
        report.value = status.report;
        pickAll(true);
        canPick.value = status.canPick;
        checkedAt.value = new Date().toISOString();
        held.value = status.report.held ?? held.value;
        step.value = 'ready';
    } catch (cause) {
        if (!active) return;
        if (refreshing.value && step.value === 'ready') {
            refreshError.value = errorMessage(cause);
        } else {
            error.value = errorMessage(cause);
            step.value = 'failed';
        }
    } finally {
        refreshing.value = false;
    }
}

async function requestInstall(
    body: object,
): Promise<{ jobId?: string; heldBack?: HeldBack[] }> {
    const response = await fetch(
        onWorkspace(machinesRoutes.updates.install(machineArgs())).url,
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrf(),
            },
            body: JSON.stringify(body),
        },
    );
    if (response.status === 409) {
        const json = await response
            .clone()
            .json()
            .catch(() => ({}));
        if (Array.isArray(json.heldBack)) return { heldBack: json.heldBack };
    }
    await failIfBad(response);
    return (await response.json().catch(() => ({}))) as { jobId?: string };
}

async function install(confirmProtected = false): Promise<void> {
    const packages = allSelected.value ? null : [...selected.value];
    const onlySecurity =
        packages !== null &&
        security.value.length > 0 &&
        packages.length === security.value.length &&
        security.value.every((p) => packages.includes(p.name));
    const later = when.value === 'later';
    if (sending.value || (later && !at.value)) return;
    sending.value = true;
    formError.value = null;
    try {
        const sent = await requestInstall({
            ...(packages
                ? { security_only: onlySecurity, packages }
                : { security_only: false }),
            ...(later ? { at: new Date(at.value).toISOString() } : {}),
            ...(confirmProtected ? { confirm_protected: true } : {}),
        });
        if (sent.heldBack) {
            heldConfirm.value = sent.heldBack;
            return;
        }
        heldConfirm.value = null;
        if (later) {
            toast.success(
                trans('Updates planned for :when on :machineName.', {
                    when: new Date(at.value).toLocaleString(),
                    machineName: String(props.machineName),
                }),
            );
            open.value = false;
            router.reload({ only: ['overview'] });
            return;
        }
        if (!sent.jobId) throw new Error('Couldn’t start the install.');
        step.value = 'installing';
        doing.value = 'install';
        installedSecurityOnly.value = onlySecurity;
        error.value = null;
        log.value = [];
        const status = await follow(sent.jobId, (s) => (log.value = s.log));
        if (status.state !== 'succeeded') throw new Error(failure(status));
        report.value = status.report;
        step.value = 'done';
        toast.success(
            trans('Updates installed on :machineName.', {
                machineName: String(props.machineName),
            }),
        );
    } catch (cause) {
        if (!active) return;
        if (step.value === 'ready') {
            formError.value = errorMessage(cause);
        } else {
            error.value = errorMessage(cause);
            step.value = 'failed';
        }
    } finally {
        sending.value = false;
    }
}

async function restartServices(): Promise<void> {
    const before = report.value;
    step.value = 'installing';
    doing.value = 'restart';
    error.value = null;
    log.value = [];
    try {
        const jobId = await post(machinesRoutes.updates.restart(machineArgs()));
        if (!jobId) throw new Error('Couldn’t start the restart.');
        const status = await follow(jobId, (s) => (log.value = s.log));
        const after = status.restarts?.after ?? null;
        const failed = status.restarts?.failed ?? [];
        if (status.state !== 'succeeded') {
            // A restart that failed part way still says what's left and what didn't come back.
            if (before && after) {
                report.value = {
                    ...before,
                    restarts: after,
                    rebootRequired: after.reboot.length > 0,
                };
            }
            throw new Error(
                failed.length
                    ? `${failure(status)} ${trans(
                          'These didn’t come back up: :units',
                          { units: failed.map((f) => f.unit).join(', ') },
                      )}`
                    : failure(status),
            );
        }
        if (before) {
            report.value = {
                ...before,
                restarts: after,
                rebootRequired: after
                    ? after.reboot.length > 0
                    : before.rebootRequired,
            };
        }
        step.value = 'done';
        if (failed.length) {
            toast.error(
                trans('These didn’t come back up: :units', {
                    units: failed.map((f) => f.unit).join(', '),
                }),
            );
        } else {
            toast.success(
                trans('Services restarted on :machineName.', {
                    machineName: String(props.machineName),
                }),
            );
        }
    } catch (cause) {
        if (!active) return;
        error.value = (cause as Error).message;
        step.value = 'failed';
    }
}

async function reboot(): Promise<void> {
    try {
        await post(machinesRoutes.reboot(machineArgs()));
        watchForRestart();
        step.value = 'rebooting';
        toast.success(
            trans('Restarting :machineName. Alerts are held for 10 minutes.', {
                machineName: String(props.machineName),
            }),
        );
    } catch (cause) {
        // The machine may host the panel and have gone down before the reply got out.
        suspectLostReply(cause instanceof RequestError ? cause.status : null);
        toast.error(errorMessage(cause));
    }
}

watch(
    () => log.value.length,
    async () => {
        await nextTick();
        if (logBox.value) logBox.value.scrollTop = logBox.value.scrollHeight;
    },
);

watch(
    open,
    (value) => {
        active = value;
        clearTimeout(pollTimer);
        if (value && step.value !== 'installing') {
            void check();
        }
    },
    { immediate: true },
);

onBeforeUnmount(() => {
    active = false;
    clearTimeout(pollTimer);
});
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[min(calc(100dvh-2rem),760px)] flex-col font-ui text-foreground *:shrink-0 sm:max-w-xl"
        >
            <DialogHeader>
                <DialogTitle>{{
                    $t('Update :name', { name: machineName })
                }}</DialogTitle>
                <DialogDescription>
                    {{
                        $t(
                            'System packages only. Your apps and databases in Docker aren’t touched.',
                        )
                    }}
                </DialogDescription>
            </DialogHeader>

            <p
                v-if="step === 'checking'"
                class="flex items-center gap-2 py-6 text-[13px]/5 text-(--ds-text-muted)"
                role="status"
            >
                <LoaderCircle
                    class="size-3.5 animate-spin motion-reduce:animate-none"
                    :stroke-width="2"
                />
                {{ $t('Checking for updates. This can take a minute.') + ' ' }}
            </p>

            <template v-else-if="step === 'ready' && report">
                <div
                    class="-mx-6 flex min-h-0 shrink! flex-col gap-4 overflow-y-auto overscroll-contain border-b border-(--ds-divider) px-6 pb-4 *:shrink-0"
                >
                    <p
                        v-if="!online && total"
                        class="rounded-[10px] bg-(--ds-amber)/10 px-3.5 py-2.5 text-[13px]/5 text-(--ds-amber)"
                        role="status"
                    >
                        {{
                            $t(
                                'It’s offline, so nothing can install now. Plan it for later instead. If it’s still offline then, it’s skipped.',
                            )
                        }}
                    </p>

                    <div
                        class="flex flex-wrap items-baseline gap-x-3 text-[13px]/5"
                    >
                        <span class="font-medium">{{ summary }}</span>
                        <span class="text-(--ds-text-muted)" role="status">
                            <template v-if="refreshing">
                                <LoaderCircle
                                    class="mr-1 inline size-3 animate-spin motion-reduce:animate-none"
                                    :stroke-width="2"
                                />
                                {{ $t('Checking for anything newer…') }}
                            </template>
                            <template v-else-if="checkedAt">{{
                                $t('Checked :when', {
                                    when: daysAgo(checkedAt),
                                })
                            }}</template>
                        </span>
                    </div>
                    <p
                        v-if="refreshError"
                        class="text-[13px]/5 text-(--ds-amber)"
                    >
                        {{
                            $t('Checking again didn’t work: :error', {
                                error: refreshError,
                            })
                        }}
                    </p>

                    <div
                        v-if="canPick && total > 1"
                        class="-mb-1 flex items-center gap-3 text-[13px]/5"
                    >
                        <label
                            class="flex cursor-pointer items-center gap-2 text-(--ds-text-secondary) select-none"
                        >
                            <TickBox
                                :model-value="allSelected"
                                @update:model-value="pickAll"
                            />
                            {{ $t('Select all') + ' ' }}
                        </label>
                        <button
                            v-if="security.length && security.length < total"
                            type="button"
                            class="cursor-pointer rounded-sm font-medium text-(--ds-text-muted) hover:text-(--ds-text) focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                            @click="pickSecurity"
                        >
                            {{ ' ' + $t('Security only') + ' ' }}
                        </button>
                    </div>

                    <ul
                        v-if="total"
                        class="max-h-64 divide-y divide-(--ds-divider) overflow-y-auto rounded-[10px] border border-(--ds-border)"
                        :aria-label="$t('Waiting updates')"
                    >
                        <li v-for="pkg in sorted" :key="pkg.name">
                            <label
                                :class="
                                    canPick
                                        ? 'cursor-pointer grid-cols-[auto_minmax(0,1fr)_auto] hover:bg-(--ds-row-hover)'
                                        : 'grid-cols-[minmax(0,1fr)_auto]'
                                "
                                class="grid items-center gap-3 px-3.5 py-2 text-[13px]/5"
                            >
                                <TickBox
                                    v-if="canPick"
                                    :model-value="selected.includes(pkg.name)"
                                    :aria-label="
                                        $t('Install :name', {
                                            name: String(pkg.name),
                                        })
                                    "
                                    @update:model-value="
                                        (on: boolean) => pick(pkg.name, on)
                                    "
                                />
                                <span class="flex min-w-0 items-center gap-2">
                                    <span
                                        class="truncate font-ui-mono text-xs/5"
                                        >{{ pkg.name }}</span
                                    >
                                    <span
                                        v-if="(pkg.archs?.length ?? 0) > 1"
                                        class="hidden shrink-0 font-ui-mono text-[11px]/5 text-(--ds-text-faint) sm:inline"
                                        >{{ pkg.archs!.join(', ') }}</span
                                    >
                                    <span
                                        v-if="pkg.security && others"
                                        class="shrink-0 rounded-[4px] bg-(--ds-amber)/12 px-1.5 text-[11px]/4.5 font-medium text-(--ds-amber)"
                                        >{{ $t('Security') }}</span
                                    >
                                </span>
                                <span
                                    class="truncate font-ui-mono text-[11px]/5 text-(--ds-text-faint)"
                                    :title="`${pkg.from ?? ''} → ${pkg.to ?? ''}`"
                                    ><template v-if="total <= 5 && pkg.from"
                                        >{{ pkg.from }} → </template
                                    >{{ pkg.to }}</span
                                >
                            </label>
                        </li>
                    </ul>

                    <LongNames
                        v-if="held.length"
                        v-slot="{ names }"
                        :names="held"
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            $t(
                                'Held at their version, so updates leave them be: :names',
                                { names },
                            )
                        }}
                    </LongNames>
                    <StaleServicesNote
                        v-if="report.restarts"
                        :restarts="report.restarts"
                        :busy="refreshing"
                        @restart="restartServices"
                    />
                    <p
                        v-else-if="report.rebootRequired"
                        class="text-[13px]/5 text-(--ds-amber)"
                    >
                        {{
                            ' ' +
                            $t(
                                'An earlier update is waiting for a restart to finish.',
                            ) +
                            ' '
                        }}
                    </p>
                    <template v-if="total && pickedKnown">
                        <UpdateRestartsNote :restarts="pickedRestarts" />
                        <p
                            v-if="!pickedRestarts.some((r) => r.running)"
                            class="text-[13px]/5 text-(--ds-text-muted)"
                        >
                            {{
                                $t(
                                    'Nothing running here belongs to these updates.',
                                )
                            }}
                        </p>
                    </template>
                    <p
                        v-for="h in heldConfirm ? [] : pickedHeld"
                        :key="h.name"
                        class="text-[13px]/5 text-(--ds-amber)"
                    >
                        {{
                            when === 'later'
                                ? $t(
                                      'Held back: :name, because it may restart :units',
                                      {
                                          name: h.name,
                                          units: listUnits(h.units, and),
                                      },
                                  )
                                : $t(
                                      ':name may restart :units, which this machine protects. You’ll be asked to confirm.',
                                      {
                                          name: h.name,
                                          units: listUnits(h.units, and),
                                      },
                                  )
                        }}
                    </p>
                    <p
                        v-if="!canPick && total > 1"
                        class="text-[13px]/5 text-(--ds-text-muted)"
                    >
                        {{
                            ' ' +
                            $t(
                                'To pick which updates to install, update this machine’s daemon first:',
                            )
                        }}
                        <code class="font-ui-mono text-xs text-(--ds-text)"
                            >sudo serverosd update</code
                        >
                    </p>
                </div>

                <div
                    v-if="heldConfirm"
                    class="flex flex-col gap-2 rounded-[10px] border border-(--ds-amber)/40 px-3.5 py-3 text-[13px]/5"
                    role="alert"
                >
                    <p class="font-medium">
                        {{
                            $t(
                                'This may restart :units, which this machine protects.',
                                { units: listUnits(heldUnits, and) },
                            )
                        }}
                    </p>
                    <p class="text-(--ds-text-muted)">
                        {{
                            $t(
                                'Install anyway, or go back and leave those updates out.',
                            )
                        }}
                    </p>
                    <div class="flex flex-wrap justify-end gap-2">
                        <AppButton size="sm" @click="heldConfirm = null">
                            {{ $t('Back') }}
                        </AppButton>
                        <AppButton
                            size="sm"
                            variant="primary"
                            :disabled="sending"
                            @click="install(true)"
                        >
                            {{
                                $t('Restart :units and install', {
                                    units: listUnits(heldUnits, and),
                                })
                            }}
                        </AppButton>
                    </div>
                </div>

                <div
                    v-if="total && !heldConfirm"
                    class="flex flex-wrap items-center gap-3 text-[13px]/5"
                >
                    <span class="font-medium text-(--ds-text-muted)">{{
                        $t('When')
                    }}</span>
                    <div class="ds-segments" role="group">
                        <button
                            type="button"
                            class="cursor-pointer disabled:cursor-not-allowed disabled:opacity-40"
                            :aria-pressed="when === 'now'"
                            :disabled="!online"
                            @click="when = 'now'"
                        >
                            {{ $t('Now') }}
                        </button>
                        <button
                            type="button"
                            class="cursor-pointer"
                            :aria-pressed="when === 'later'"
                            @click="when = 'later'"
                        >
                            {{ $t('Later') }}
                        </button>
                    </div>
                    <WhenPicker
                        v-if="when === 'later'"
                        v-model="at"
                        :min="minAt"
                        :max="maxAt"
                        :label="$t('Install at')"
                    />
                </div>
                <p v-if="formError" class="text-[13px]/5 text-(--ds-red)">
                    {{ formError }}
                </p>

                <div
                    v-if="!heldConfirm"
                    class="flex flex-wrap items-center justify-end gap-2"
                >
                    <AppButton
                        v-if="report.rebootRequired"
                        size="sm"
                        :disabled="!online"
                        @click="reboot"
                    >
                        <Power
                            class="size-3.5 opacity-60"
                            :stroke-width="1.75"
                        />
                        {{ $t('Restart machine') + ' ' }}
                    </AppButton>
                    <AppButton
                        v-if="total"
                        size="sm"
                        variant="primary"
                        :disabled="
                            selected.length === 0 ||
                            refreshing ||
                            sending ||
                            (when === 'later' && !at)
                        "
                        @click="install()"
                    >
                        {{
                            selected.length === 0
                                ? $t('Pick updates to install')
                                : when === 'later'
                                  ? $t('Plan the install')
                                  : allSelected
                                    ? total === 1
                                        ? $t('Install update')
                                        : $t('Install all :total', {
                                              total: String(total),
                                          })
                                    : $t('Install :selectedCount of :total', {
                                          selectedCount: String(
                                              selected.length,
                                          ),
                                          total: String(total),
                                      })
                        }}
                    </AppButton>
                    <AppButton v-else size="sm" @click="open = false">
                        {{ ' ' + $t('Done') + ' ' }}
                    </AppButton>
                </div>
            </template>

            <template v-else-if="step === 'installing' || step === 'done'">
                <p class="flex items-center gap-2 text-[13px]/5" role="status">
                    <LoaderCircle
                        v-if="step === 'installing'"
                        class="size-3.5 animate-spin text-(--ds-text-muted) motion-reduce:animate-none"
                        :stroke-width="2"
                    />
                    <span
                        v-else
                        class="size-2 rounded-full bg-(--ds-green)"
                        aria-hidden="true"
                    />
                    <span class="font-medium">{{
                        doing === 'restart'
                            ? step === 'installing'
                                ? $t('Restarting services…')
                                : $t('Services restarted')
                            : step === 'installing'
                              ? installedSecurityOnly
                                  ? $t('Installing security updates…')
                                  : 'Installing updates…'
                              : $t('Updates installed')
                    }}</span>
                    <span
                        v-if="step === 'installing'"
                        class="text-(--ds-text-muted)"
                        >{{ $t('You can close this; it keeps going.') }}</span
                    >
                </p>
                <div
                    class="-mx-6 flex min-h-0 shrink! flex-col gap-4 overflow-y-auto overscroll-contain border-b border-(--ds-divider) px-6 pb-4 *:shrink-0"
                >
                    <pre
                        ref="logBox"
                        class="max-h-64 min-h-24 overflow-auto rounded-[10px] bg-(--ds-code) px-3.5 py-3 font-ui-mono text-[11px]/4.5 whitespace-pre-wrap text-(--ds-text-secondary)"
                        >{{ log.join('\n') || $t('Starting…') }}</pre>
                    <StaleServicesNote
                        v-if="step === 'done' && report?.restarts"
                        :restarts="report.restarts"
                        @restart="restartServices"
                    />
                    <p
                        v-else-if="step === 'done' && report?.rebootRequired"
                        class="text-[13px]/5 text-(--ds-amber)"
                    >
                        {{
                            ' ' +
                            $t(
                                'Some updates finish after a restart, usually the kernel. Restarting takes your services offline for a minute or two.',
                            ) +
                            ' '
                        }}
                    </p>
                </div>
                <div
                    v-if="step === 'done'"
                    class="flex items-center justify-end gap-2"
                >
                    <AppButton
                        v-if="report?.rebootRequired"
                        size="sm"
                        variant="primary"
                        @click="reboot"
                    >
                        <Power
                            class="size-3.5 opacity-70"
                            :stroke-width="1.75"
                        />
                        {{ $t('Restart now') + ' ' }}
                    </AppButton>
                    <AppButton size="sm" @click="open = false">
                        {{ report?.rebootRequired ? $t('Later') : $t('Done') }}
                    </AppButton>
                </div>
            </template>

            <p
                v-else-if="step === 'rebooting'"
                class="py-4 text-[13px]/5 text-(--ds-text-secondary)"
            >
                {{
                    $t(
                        ':machineName is restarting. It shows as online again in a minute or two. Alerts about it are held for 10 minutes.',
                        { machineName },
                    ) + ' '
                }}
            </p>

            <template v-else-if="step === 'failed'">
                <p class="text-[13px]/5 text-(--ds-red)">{{ error }}</p>
                <pre
                    v-if="log.length"
                    class="max-h-48 overflow-auto rounded-[10px] bg-(--ds-code) px-3.5 py-3 font-ui-mono text-[11px]/4.5 whitespace-pre-wrap text-(--ds-text-secondary)"
                    >{{ log.slice(-40).join('\n') }}</pre>
                <div class="flex justify-end">
                    <AppButton size="sm" @click="check">{{
                        $t('Check again')
                    }}</AppButton>
                </div>
            </template>
        </DialogContent>
    </Dialog>
</template>
