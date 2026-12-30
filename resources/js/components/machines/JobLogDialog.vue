<script setup lang="ts">
import { ArrowUpRight } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import {
    computed,
    nextTick,
    onBeforeUnmount,
    ref,
    useTemplateRef,
    watch,
} from 'vue';
import type { JobState } from '@/components/apps/appTypes';
import DeploySteps from '@/components/apps/DeploySteps.vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import DeployLog from '@/components/deployments/DeployLog.vue';
import InputError from '@/components/InputError.vue';
import JobStatusBadge from '@/components/machines/JobStatusBadge.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AppButton from '@/components/workspace/AppButton.vue';
import { Link, usePage } from '@inertiajs/vue3';
import { appButtonClasses } from '@/lib/appButton';
import SubmitButton from '@/components/workspace/SubmitButton.vue';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
import { useDeploySteps } from '@/composables/useDeploySteps';
import { deployBadge } from '@/lib/deployment';
import { describe, errorMessage, jobReason } from '@/lib/errors';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import agentsRoutes from '@/routes/workspace/agents';
import machinesRoutes from '@/routes/workspace/machines';

export type DaemonJob = {
    id: string;
    kind: string;
    service: string | null;
    command?: string | null;
    state: string;
    phase: string | null;
    progress: number | null;
    /** What a deploy is made from, or null for any other job. */
    source?: 'template' | 'compose' | 'image' | 'code' | null;
    /** Where a deploy answers in a browser, when it has a domain. */
    url?: string | null;
    /** Null until the log dialog asks for it. A console command includes its output. */
    log: string[] | null;
    result: Record<string, unknown> | null;
    error: {
        phase?: string;
        message?: string;
        next_step?: string;
        output_tail?: string[];
    } | null;
    explanation?: {
        cause: string;
        fix: string;
        command?: string;
        alternative?: string;
        install?: { label: string; packages: string[] };
    } | null;
    createdAt: string | null;
    updatedAt: string | null;
    retryable: boolean;
    stale: boolean;
    /** Its app was removed after this deploy. */
    removed?: boolean;
    /** Its app has a page, even if it never ran: settings and removing it are there. */
    appPage?: boolean;
};

const props = defineProps<{
    job: DaemonJob | null;
    machineId: number;
    canManage: boolean;
}>();

// Agents can pick up a failed job with its log, when they're turned on.
const agentsPage = usePage<{
    agentsPreview?: boolean;
    workspace: { slug: string };
}>();
const agentsPreview = computed(() => agentsPage.props.agentsPreview === true);

function fixWithAgentUrl(jobId: string): string {
    return onWorkspace(
        agentsRoutes.index(agentsPage.props.workspace.slug, {
            query: { from: `job:${jobId}` },
        }),
    ).url;
}

const appUrl = computed(() =>
    props.job?.appPage && props.job.service
        ? onWorkspace(
              machinesRoutes.services.show({
                  workspace: agentsPage.props.workspace.slug,
                  machine: props.machineId,
                  service: `app:${props.job.service}`,
              }),
          ).url
        : null,
);

const copiedInstall = ref(false);
function copyInstall(): void {
    const command = props.job?.explanation?.command;
    if (!command) return;
    void navigator.clipboard.writeText(command).then(() => {
        copiedInstall.value = true;
        window.setTimeout(() => (copiedInstall.value = false), 1500);
    });
}

const emit = defineEmits<{
    retried: [jobId: string];
    changed: [];
    openLibrary: [];
}>();

const open = defineModel<boolean>('open', { default: false });

const { isNew } = useDashboardDesign();
/** Where it's got to, from the log's own checks: sooner than the page hears of it. */
const fresh = ref<Pick<
    DaemonJob,
    'id' | 'state' | 'phase' | 'progress'
> | null>(null);
const now = computed(() => {
    const job = props.job;
    if (!job) return null;
    const going = ['queued', 'running'].includes(job.state);

    return {
        ...job,
        ...(going && fresh.value?.id === job.id ? fresh.value : {}),
        source: job.source ?? undefined,
    };
});
const stepped = useDeploySteps(() =>
    isNew.value && open.value && !props.job?.stale ? now.value : null,
);
const badge = computed(() =>
    now.value && isNew.value && ['deploy', 'rollback'].includes(now.value.kind)
        ? deployBadge({
              ...now.value,
              kind: now.value.kind as 'deploy' | 'rollback',
              state: (now.value.stale ? 'stale' : now.value.state) as JobState,
          })
        : null,
);

const succeeded = computed(() => now.value?.state === 'succeeded');
const active = computed(
    () => props.job?.state === 'queued' || props.job?.state === 'running',
);
const failed = computed(() =>
    ['failed', 'refused', 'timed_out', 'cancelled'].includes(
        props.job?.state ?? '',
    ),
);

const canRetry = computed(
    () =>
        props.canManage &&
        !!props.job?.retryable &&
        (!active.value || props.job.stale),
);
const canStopWaiting = computed(
    () => props.canManage && active.value && !!props.job?.stale,
);
const retryLabel = computed(() =>
    props.job?.state === 'succeeded'
        ? trans('Redeploy')
        : trans('Retry deploy'),
);

const started = computed(() =>
    props.job?.createdAt
        ? new Date(props.job.createdAt).toLocaleString()
        : null,
);

const logBox = useTemplateRef<HTMLElement>('logBox');
let following = true;
const fetchedLog = ref<{ id: string; lines: string[] } | null>(null);
let logPoll: ReturnType<typeof setInterval> | undefined;

const lines = computed(() => {
    const fetched = fetchedLog.value;
    if (fetched && fetched.id === props.job?.id) return fetched.lines;

    return props.job?.log ?? [];
});
const waitingForLog = computed(
    () =>
        props.job != null &&
        props.job.log == null &&
        fetchedLog.value?.id !== props.job.id,
);

function onLogScroll(): void {
    const box = logBox.value;

    if (box) {
        following = box.scrollHeight - box.scrollTop - box.clientHeight < 24;
    }
}

async function loadLog(): Promise<void> {
    const id = props.job?.id;
    if (!open.value || !id || props.job?.log != null) return;

    try {
        const response = await fetch(
            workspacePath(`/machines/${props.machineId}/jobs/${id}`),
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            },
        );
        if (!response.ok || props.job?.id !== id) return;
        const body = (await response.json()) as { log?: unknown } & Pick<
            DaemonJob,
            'state' | 'phase' | 'progress'
        >;
        fresh.value = {
            id,
            state: body.state,
            phase: body.phase,
            progress: body.progress,
        };
        if (active.value && !['queued', 'running'].includes(body.state)) {
            emit('changed');
        }
        fetchedLog.value = {
            id,
            lines: Array.isArray(body.log)
                ? body.log.filter(
                      (line): line is string => typeof line === 'string',
                  )
                : [],
        };
    } catch {
        // The next poll tries again. The rest of the job is already on the page.
    }
}

function stopLogPoll(): void {
    clearInterval(logPoll);
    logPoll = undefined;
}

function syncLogPoll(): void {
    stopLogPoll();
    if (!open.value || props.job?.log != null) return;
    void loadLog();
    if (active.value) logPoll = setInterval(() => void loadLog(), 1500);
}

watch([open, () => props.job?.id, active], syncLogPoll);
onBeforeUnmount(stopLogPoll);

watch(
    () => lines.value.length,
    () => {
        if (following) {
            void nextTick(() => {
                if (logBox.value) {
                    logBox.value.scrollTop = logBox.value.scrollHeight;
                }
            });
        }
    },
    { immediate: true },
);

watch(open, (isOpen) => {
    if (isOpen) {
        following = true;
        error.value = null;
        void nextTick(() => {
            if (logBox.value) {
                logBox.value.scrollTop = logBox.value.scrollHeight;
            }
        });
    }
});

const busy = ref<'retry' | 'stop' | null>(null);
const error = ref<string | null>(null);

async function post(action: 'retry' | 'abandon'): Promise<string | null> {
    const response = await fetch(
        workspacePath(
            `/machines/${props.machineId}/jobs/${props.job?.id}/${action}`,
        ),
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN':
                    document.querySelector<HTMLMetaElement>(
                        'meta[name="csrf-token"]',
                    )?.content ?? '',
            },
        },
    );
    const body = await response.json().catch(() => ({}));

    if (!response.ok) {
        error.value = describe(response.status, body);

        return null;
    }

    return body.jobId ?? null;
}

async function retry(): Promise<void> {
    if (!canRetry.value || busy.value) {
        return;
    }

    busy.value = 'retry';
    error.value = null;

    try {
        const jobId = await post('retry');

        if (jobId) {
            emit('retried', jobId);
        }
    } catch (cause) {
        error.value = errorMessage(cause);
    } finally {
        busy.value = null;
    }
}

const installing = ref<'installing' | 'retrying' | null>(null);

function csrf(): string {
    return (
        document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')
            ?.content ?? ''
    );
}

async function installAndRetry(): Promise<void> {
    const install = props.job?.explanation?.install;
    if (!install || installing.value || busy.value) {
        return;
    }

    installing.value = 'installing';
    error.value = null;

    try {
        const response = await fetch(
            workspacePath(`/machines/${props.machineId}/updates`),
            {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': csrf(),
                },
                body: JSON.stringify({
                    security_only: false,
                    packages: install.packages,
                }),
            },
        );
        const body = await response.json().catch(() => ({}));
        if (!response.ok || !body.jobId) {
            error.value = describe(response.status, body);

            return;
        }

        for (let checks = 0; checks < 300; checks++) {
            await new Promise((resolve) => window.setTimeout(resolve, 2000));
            const status = await fetch(
                workspacePath(
                    `/machines/${props.machineId}/updates/${body.jobId}`,
                ),
                {
                    credentials: 'same-origin',
                    headers: { Accept: 'application/json' },
                },
            )
                .then((r) => r.json())
                .catch(() => null);

            if (status?.state === 'succeeded') {
                break;
            }
            if (
                [
                    'failed',
                    'refused',
                    'timed_out',
                    'cancelled',
                    'stale',
                ].includes(status?.state)
            ) {
                error.value = status?.error?.message
                    ? trans('The install didn’t work: :message', {
                          message: jobReason(status.error, ''),
                      })
                    : trans(
                          'The install didn’t work. Try the command above on the machine instead.',
                      );

                return;
            }
        }

        installing.value = 'retrying';
        const jobId = await post('retry');
        if (jobId) {
            emit('retried', jobId);
        }
    } catch (cause) {
        error.value = errorMessage(cause);
    } finally {
        installing.value = null;
    }
}

async function stopWaiting(): Promise<void> {
    if (!canStopWaiting.value || busy.value) {
        return;
    }

    busy.value = 'stop';
    error.value = null;

    try {
        if (await post('abandon')) {
            emit('changed');
        }
    } catch (cause) {
        error.value = errorMessage(cause);
    } finally {
        busy.value = null;
    }
}
</script>

<template>
    <Dialog v-model:open="open">
        <DialogContent
            v-if="job"
            class="workspace-panel ds-modal top-[10%] translate-y-0 gap-0 overflow-hidden p-0 font-ui text-(--ds-text) sm:max-w-2xl"
            :show-close-button="false"
        >
            <div
                class="flex h-12 items-center gap-2.5 border-b border-(--ds-border) px-4"
            >
                <DialogTitle class="truncate text-sm font-medium">
                    {{ job.service ?? $t('Deploy') }}
                </DialogTitle>
                <StatusBadge v-if="badge" v-bind="badge" />
                <JobStatusBadge
                    v-else
                    :state="job.state"
                    :phase="job.phase"
                    :progress="job.progress"
                />
                <span
                    v-if="started"
                    class="ml-auto hidden text-xs text-(--ds-text-faint) sm:inline"
                >
                    {{ started }}
                </span>
                <kbd
                    class="rounded-[5px] border border-(--ds-border-hover) px-1.25 py-px text-[11px]/3.5 text-(--ds-text-muted)"
                    :class="{ 'ml-auto sm:ml-0': true }"
                    aria-hidden="true"
                >
                    Esc
                </kbd>
            </div>
            <DialogDescription class="sr-only">
                {{
                    ' ' +
                    $t(
                        'The deploy’s log, its error if it failed, and actions to retry it.',
                    ) +
                    ' '
                }}
            </DialogDescription>

            <div class="flex max-h-[70vh] flex-col gap-4 overflow-y-auto p-4">
                <DeploySteps
                    v-if="stepped && now"
                    :key="job.id"
                    class="-mt-4"
                    :row="now"
                />
                <div
                    v-else-if="active && job.progress !== null"
                    class="h-1 overflow-hidden rounded-full bg-(--ds-hover)"
                    role="progressbar"
                    :aria-valuenow="job.progress"
                    aria-valuemin="0"
                    aria-valuemax="100"
                >
                    <div
                        class="h-full rounded-full bg-(--ds-amber) transition-[width] duration-500 ease-out"
                        :style="{ width: `${job.progress}%` }"
                    />
                </div>

                <p
                    v-if="active && job.stale"
                    class="text-[13px]/5 text-(--ds-text-secondary)"
                >
                    {{
                        ' ' +
                        $t(
                            'No news from the daemon for over 10 minutes. It may have restarted, or never received this job.',
                        )
                    }}
                    <template v-if="job.retryable">
                        {{
                            ' ' + $t('You can retry it, or stop waiting.') + ' '
                        }}
                    </template>
                    <template v-else>{{
                        $t('You can stop waiting on it.')
                    }}</template>
                </p>

                <DeployLog
                    v-if="badge && lines.length"
                    :key="`log-${job.id}`"
                    :lines="lines"
                    class="max-h-[34vh] flex-none! overflow-hidden rounded-[10px] border border-(--ds-border)"
                />
                <div
                    v-else-if="!stepped"
                    ref="logBox"
                    class="max-h-[45vh] min-h-32 overflow-y-auto rounded-[10px] border border-(--ds-border) bg-(--ds-code) py-2.5 font-ui-mono text-xs/5"
                    role="log"
                    :aria-label="$t('Deploy log')"
                    aria-live="polite"
                    @scroll="onLogScroll"
                >
                    <p
                        v-if="lines.length === 0"
                        class="px-3.5 text-(--ds-text-faint)"
                    >
                        {{
                            active || waitingForLog
                                ? $t('Waiting for the daemon to start…')
                                : $t('This job didn’t log anything.')
                        }}
                    </p>
                    <div
                        v-for="(line, index) in lines"
                        :key="index"
                        class="flex gap-3 px-3.5 hover:bg-white/3"
                    >
                        <span
                            class="w-6 shrink-0 text-right text-(--ds-text-faint) select-none"
                            >{{ index + 1 }}</span
                        >
                        <span
                            class="min-w-0 break-words whitespace-pre-wrap text-(--ds-text-secondary)"
                            >{{ line }}</span
                        >
                    </div>
                </div>

                <div
                    v-if="job.error"
                    class="flex flex-col gap-2 rounded-[10px] border border-(--ds-border) bg-(--ds-field)/50 p-3.5"
                >
                    <p class="text-[13px]/5 font-medium text-(--ds-red)">
                        {{
                            job.explanation?.cause ??
                            job.error.message ??
                            (job.kind === 'deploy'
                                ? $t('The deploy failed.')
                                : $t('That didn’t finish.'))
                        }}
                    </p>
                    <div
                        v-if="job.explanation"
                        class="flex flex-col gap-2 text-[13px]/5 text-(--ds-text-secondary)"
                    >
                        <p>{{ job.explanation.fix }}</p>
                        <div
                            v-if="job.explanation.install && canManage"
                            class="flex items-center gap-2"
                        >
                            <SubmitButton
                                size="sm"
                                :processing="installing !== null"
                                @click="installAndRetry"
                            >
                                {{
                                    installing === 'installing'
                                        ? $t('Installing…')
                                        : installing === 'retrying'
                                          ? $t('Retrying the deploy…')
                                          : $t(':label and retry', {
                                                label: String(
                                                    job.explanation.install
                                                        .label,
                                                ),
                                            })
                                }}
                            </SubmitButton>
                            <span
                                v-if="installing === 'installing'"
                                class="text-xs/4 text-(--ds-text-muted)"
                            >
                                {{ ' ' + $t('Usually a minute or two.') + ' ' }}
                            </span>
                        </div>
                        <div
                            v-if="job.explanation.command"
                            class="flex items-center gap-2 rounded-lg bg-(--ds-code) py-1.5 pr-1.5 pl-3"
                        >
                            <code
                                class="min-w-0 grow truncate font-ui-mono text-xs text-(--ds-text)"
                                >{{ job.explanation.command }}</code
                            >
                            <AppButton size="sm" @click="copyInstall">
                                {{ copiedInstall ? $t('Copied') : $t('Copy') }}
                            </AppButton>
                        </div>
                        <p
                            v-if="job.explanation.alternative"
                            class="text-xs/4 text-(--ds-text-muted)"
                        >
                            {{ job.explanation.alternative }}
                        </p>
                        <p
                            v-if="job.error.message"
                            class="font-ui-mono text-[11px]/4.5 text-(--ds-text-muted)"
                        >
                            {{ job.error.message }}
                        </p>
                    </div>
                    <p
                        v-else-if="job.error.next_step"
                        class="text-[13px]/5 text-(--ds-text-secondary)"
                    >
                        {{ job.error.next_step }}
                    </p>
                    <pre
                        v-if="job.error.output_tail?.length"
                        class="max-h-48 overflow-auto rounded-lg bg-(--ds-code) px-3 py-2 font-ui-mono text-[11px]/4.5 whitespace-pre-wrap text-(--ds-text-muted)"
                        >{{ job.error.output_tail.join('\n') }}</pre>
                </div>

                <div
                    v-if="job.kind === 'deploy' && succeeded && job.url"
                    class="flex items-center gap-3 rounded-[10px] border border-status-live/30 bg-status-live/8 py-2.5 pr-2.5 pl-3.5 text-[13px]/5"
                >
                    <span class="flex min-w-0 flex-1 flex-col">
                        <span class="text-(--ds-text-muted)">{{
                            $t('It answers at')
                        }}</span>
                        <a
                            :href="job.url"
                            target="_blank"
                            rel="noopener"
                            class="truncate font-ui-mono text-(--ds-text) hover:underline hover:underline-offset-4"
                            >{{ job.url.replace(/^https?:\/\//, '') }}</a
                        >
                    </span>
                    <DashButton
                        size="sm"
                        variant="primary"
                        :icon="ArrowUpRight"
                        external
                        :href="job.url"
                        :label="$t('Open')"
                    />
                </div>

                <p
                    v-if="job.state === 'succeeded' && job.result"
                    class="text-[13px]/5 text-(--ds-text-muted)"
                >
                    {{ ' ' + $t('Running as') }}
                    <span class="font-ui-mono text-(--ds-text)">{{
                        job.result.container
                    }}</span>
                    <template v-if="job.result.port">
                        {{ ' ' + $t('on port') }}
                        <span class="font-ui-mono text-(--ds-text)">{{
                            job.result.port
                        }}</span>
                    </template>
                </p>

                <p
                    v-if="failed && !job.retryable && canManage"
                    class="text-[13px]/5 text-(--ds-text-muted)"
                >
                    {{
                        ' ' +
                        $t(
                            'This deploy was sent before ServerOS kept deploy settings, so it can’t be retried from here.',
                        )
                    }}
                    <button
                        type="button"
                        class="cursor-pointer font-medium text-(--ds-blue) hover:underline hover:underline-offset-4"
                        @click="emit('openLibrary')"
                    >
                        {{ ' ' + $t('Deploy it again from the library') + ' ' }}
                    </button>
                </p>

                <InputError :message="error ?? undefined" />
            </div>

            <form
                class="flex items-center justify-end gap-2 border-t border-(--ds-border) px-4 py-3"
                @submit.prevent="retry"
            >
                <span
                    class="mr-auto hidden font-ui-mono text-[11px] text-(--ds-text-faint) sm:inline"
                    :title="job.id"
                >
                    {{ job.id.slice(0, 8) }}
                </span>
                <AppButton
                    v-if="canStopWaiting"
                    size="sm"
                    variant="quiet"
                    :disabled="busy !== null"
                    @click="stopWaiting"
                >
                    {{ busy === 'stop' ? $t('Stopping…') : $t('Stop waiting') }}
                </AppButton>
                <a
                    v-if="failed && canManage && agentsPreview"
                    :href="fixWithAgentUrl(job.id)"
                    :class="appButtonClasses('secondary', 'sm')"
                >
                    {{ $t('Fix with an agent') }}
                </a>
                <Link
                    v-if="appUrl"
                    :href="appUrl"
                    :class="appButtonClasses('secondary', 'sm')"
                >
                    {{
                        canManage && failed
                            ? $t('Change or remove')
                            : $t('Open')
                    }}
                </Link>
                <AppButton size="sm" variant="quiet" @click="open = false">
                    {{ ' ' + $t('Close') + ' ' }}
                </AppButton>
                <SubmitButton
                    v-if="canRetry"
                    :label="retryLabel"
                    busy-label="Queuing…"
                    :processing="busy === 'retry'"
                    :disabled="busy === 'stop'"
                />
            </form>
        </DialogContent>
    </Dialog>
</template>
