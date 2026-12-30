<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, ref, watch } from 'vue';
import {
    redeployApp,
    seconds,
    sendJson,
    shortSha,
    triggerLabel,
} from '@/components/apps/appTypes';
import DeployProgress from '@/components/apps/DeployProgress.vue';
import DashButton from '@/components/dash/DashButton.vue';
import StatusBadge from '@/components/dash/StatusBadge.vue';
import DeployLog from '@/components/deployments/DeployLog.vue';
import {
    hasFailed,
    isGoing,
    reason,
} from '@/components/deployments/deployments';
import type { Deployment } from '@/components/deployments/deployments';
import ServiceLogo from '@/components/machines/ServiceLogo.vue';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetTitle,
} from '@/components/ui/sheet';
import { deployBadge, deployUrl } from '@/lib/deployment';
import { describe, errorMessage } from '@/lib/errors';
import { onWorkspace } from '@/lib/workspaceRoute';
import appsRoutes from '@/routes/workspace/apps';
import machinesRoutes from '@/routes/workspace/machines';

/** One deploy beside the list: how it went, why it failed, its log, and what to do about it. */
const props = defineProps<{
    workspaceSlug: string;
    row: Deployment | null;
    /** It's its app's newest deploy, so sending it again puts nothing older back. */
    newest: boolean;
    canManage: boolean;
    /** Its machine can be sent a deploy now. */
    reachable: boolean;
    /** Its app still needs fixing, so it can be marked as done. */
    failing: boolean;
    dismissing: boolean;
}>();

const open = defineModel<boolean>('open', { required: true });
const emit = defineEmits<{
    started: [jobId: string];
    changed: [];
    dismiss: [done: boolean];
}>();

const log = ref<string[] | null>(null);
const logError = ref<string | null>(null);
const error = ref<string | null>(null);
const sending = ref<'again' | 'latest' | 'stop' | null>(null);
const copied = ref(false);
let timer: ReturnType<typeof setTimeout> | undefined;

const jobRoute = computed(() => ({
    workspace: props.workspaceSlug,
    machine: props.row?.machine.id ?? 0,
    job: props.row?.id ?? '',
}));

/** Where it's got to, from the log's own checks: sooner than the list hears of it. */
const fresh = ref<Pick<
    Deployment,
    'id' | 'state' | 'phase' | 'progress'
> | null>(null);
const now = computed(() =>
    props.row && fresh.value?.id === props.row.id && isGoing(props.row)
        ? { ...props.row, ...fresh.value }
        : props.row,
);
// One that worked while someone watched stays a moment with every step ticked.
const justDone = ref<string | null>(null);
let doneTimer: ReturnType<typeof setTimeout> | undefined;
watch(
    () => [now.value?.id, now.value?.state] as const,
    ([id, state], [idBefore, before]) => {
        if (
            open.value &&
            id &&
            id === idBefore &&
            state === 'succeeded' &&
            ['queued', 'running'].includes(before ?? '')
        ) {
            clearTimeout(doneTimer);
            justDone.value = id;
            doneTimer = setTimeout(() => (justDone.value = null), 4000);
        }
    },
);
onBeforeUnmount(() => clearTimeout(doneTimer));
/** An app's deploy has steps to show; a serverless build only a bar. */
const stepped = computed(
    () =>
        !!now.value &&
        ['deploy', 'rollback'].includes(now.value.kind) &&
        (isGoing(now.value) || justDone.value === now.value.id),
);

async function load(): Promise<void> {
    clearTimeout(timer);
    const id = props.row?.id;
    if (!open.value || !id) return;
    try {
        const answer = await sendJson(
            onWorkspace(machinesRoutes.jobs.show(jobRoute.value)).url,
            'GET',
        );
        if (props.row?.id !== id) return;
        if (!answer.ok) {
            logError.value = describe(answer.status, answer.body);

            return;
        }
        const failure = answer.body.error as { output_tail?: string[] } | null;
        // A blank line comes as null.
        const lines = ((answer.body.log as (string | null)[] | null) ?? []).map(
            (line) => line ?? '',
        );
        for (const line of failure?.output_tail ?? []) {
            if (line && !lines.includes(line)) lines.push(line);
        }
        log.value = lines;
        const { state, phase, progress } = answer.body as Pick<
            Deployment,
            'state' | 'phase' | 'progress'
        >;
        fresh.value = {
            id,
            state: answer.body.stale === true ? 'stale' : state,
            phase,
            progress,
        };
        if (isGoing(props.row) && !isGoing(now.value ?? props.row)) {
            emit('changed');
        }
        logError.value = null;
    } catch (cause) {
        if (props.row?.id !== id) return;
        logError.value = errorMessage(cause);
    }
    if (props.row && isGoing(props.row)) timer = setTimeout(load, 2000);
}

watch(
    () => [open.value, props.row?.id] as const,
    ([isOpen, id], before) => {
        clearTimeout(timer);
        if (!isOpen) return;
        if (id !== before?.[1]) log.value = null;
        logError.value = null;
        error.value = null;
        void load();
    },
    { immediate: true },
);
// Its last lines arrive with the state that ends it.
watch(
    () => props.row?.state,
    () => void load(),
);
onBeforeUnmount(() => clearTimeout(timer));

const when = computed(() =>
    props.row?.createdAt
        ? new Date(props.row.createdAt).toLocaleString(undefined, {
              day: 'numeric',
              month: 'short',
              hour: '2-digit',
              minute: '2-digit',
          })
        : null,
);
/** Who or what sent it: "Dylan", "Push", "Dylan, Assistant". */
const sentBy = computed(() => {
    const row = props.row;
    if (!row) return null;
    const how =
        row.trigger === 'dashboard' && row.kind !== 'rollback'
            ? null
            : triggerLabel(row.trigger, row.kind);

    return [row.by, how].filter(Boolean).join(', ');
});

const appUrl = computed(() =>
    props.row?.serviceKey
        ? deployUrl(
              props.workspaceSlug,
              props.row.machine.id,
              props.row.serviceKey,
          ).replace(/\/deploys$/, '')
        : null,
);
const canSend = computed(
    () =>
        props.canManage &&
        props.newest &&
        !!props.row &&
        !props.row.removed &&
        !isGoing(props.row),
);
const canStop = computed(
    () =>
        props.canManage &&
        !!props.row &&
        (isGoing(props.row) || props.row.state === 'stale'),
);

const canDismiss = computed(
    () =>
        props.canManage &&
        (props.failing || (props.newest && !!props.row?.dismissed)),
);

async function send(what: 'again' | 'latest' | 'stop'): Promise<void> {
    const row = props.row;
    if (!row || sending.value) return;
    sending.value = what;
    error.value = null;
    try {
        if (what === 'latest') {
            const answer = await redeployApp(
                onWorkspace(
                    appsRoutes.redeploy({
                        workspace: props.workspaceSlug,
                        machine: row.machine.id,
                        service: row.service,
                    }),
                ).url,
                {},
            );
            if (answer.ok) emit('started', answer.jobId);
            else {
                error.value =
                    Object.values(answer.errors)[0] ??
                    describe(answer.status, answer.body);
            }

            return;
        }
        const route =
            what === 'again'
                ? machinesRoutes.jobs.retry(jobRoute.value)
                : machinesRoutes.jobs.abandon(jobRoute.value);
        const answer = await sendJson(onWorkspace(route).url, 'POST');
        if (!answer.ok) error.value = describe(answer.status, answer.body);
        else if (what === 'again') emit('started', String(answer.body.jobId));
        else emit('changed');
    } catch (cause) {
        error.value = errorMessage(cause);
    } finally {
        sending.value = null;
    }
}

function copy(command: string): void {
    void navigator.clipboard.writeText(command).then(() => {
        copied.value = true;
        window.setTimeout(() => (copied.value = false), 1500);
    });
}
</script>

<template>
    <Sheet v-model:open="open">
        <SheetContent
            side="right"
            class="workspace-panel ds-modal inset-y-2 right-2 h-auto w-[calc(100%-1rem)] gap-0 overflow-hidden rounded-[14px] p-0 font-ui text-fg-primary sm:max-w-[640px]"
        >
            <template v-if="row">
                <header class="flex items-start gap-3 pt-5 pr-12 pl-5">
                    <ServiceLogo
                        :name="row.service"
                        :image="row.logo ?? row.image"
                        :icon-url="row.icon"
                        class="size-10!"
                    />
                    <div class="min-w-0 flex-1">
                        <div class="flex min-w-0 items-center gap-2.5">
                            <SheetTitle
                                class="truncate text-[15px]/5 font-semibold tracking-[-0.01em]"
                                >{{ row.name }}</SheetTitle
                            >
                            <StatusBadge
                                v-bind="deployBadge(now ?? row)"
                                class="h-5!"
                                :label="
                                    row.live
                                        ? $t('Live')
                                        : deployBadge(now ?? row).label
                                "
                            />
                        </div>
                        <SheetDescription
                            class="truncate text-[13px]/5 text-fg-muted"
                        >
                            {{
                                [
                                    row.machine.name,
                                    when,
                                    row.durationSecs === null
                                        ? null
                                        : seconds(row.durationSecs),
                                    (row.repo ?? row.image) ? null : sentBy,
                                ]
                                    .filter(Boolean)
                                    .join(' · ')
                            }}
                        </SheetDescription>
                    </div>
                </header>

                <div
                    v-if="
                        hasFailed(row) ||
                        isGoing(row) ||
                        stepped ||
                        row.repo ||
                        row.image
                    "
                    class="flex max-h-[55%] shrink-0 flex-col gap-4 overflow-y-auto px-5 pt-5 pb-5 text-[13.5px]/[21px]"
                >
                    <div v-if="hasFailed(row)">
                        <h3 class="font-medium text-pretty break-words">
                            {{
                                reason(row) ??
                                $t('The machine didn’t say why. Its log may.')
                            }}
                        </h3>
                        <p
                            v-if="row.explanation"
                            class="mt-1 text-pretty text-fg-tertiary"
                        >
                            {{ row.explanation.fix }}
                        </p>
                        <button
                            v-if="row.explanation?.command"
                            type="button"
                            class="mt-3 flex w-full min-w-0 cursor-pointer items-center gap-3 rounded-[8px] bg-[rgb(127_135_180/0.1)] px-3 py-2 text-left hover:bg-[rgb(127_135_180/0.16)] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-(--ds-ring)"
                            @click="copy(row.explanation.command)"
                        >
                            <code
                                class="min-w-0 flex-1 truncate font-ui-mono text-[12.5px]/5"
                                >{{ row.explanation.command }}</code
                            >
                            <span class="text-[12.5px]/5 text-fg-tertiary">{{
                                copied ? $t('Copied') : $t('Copy')
                            }}</span>
                        </button>
                    </div>
                    <DeployProgress
                        v-else-if="stepped && now"
                        :key="row.id"
                        bare
                        class="-mt-5"
                        :row="now"
                        :name="row.name"
                        :branch="row.branch"
                        :machine="row.machine.name"
                        :line="null"
                    />
                    <div
                        v-else-if="isGoing(row)"
                        class="h-1 shrink-0 overflow-hidden rounded-full bg-[rgb(127_135_180/0.18)]"
                        role="progressbar"
                        :aria-valuenow="row.progress ?? 0"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        :aria-label="deployBadge(now ?? row).label"
                    >
                        <div
                            class="h-full rounded-full bg-[#4c5ee6] transition-[width] duration-500 ease-out motion-reduce:transition-none"
                            :style="{ width: `${row.progress ?? 4}%` }"
                        />
                    </div>

                    <p
                        v-if="row.repo ?? row.image"
                        class="flex min-w-0 gap-1.5 text-[13px]/5 text-fg-muted"
                    >
                        <span class="truncate">{{
                            row.repo ?? row.image
                        }}</span>
                        <component
                            :is="row.commitUrl ? 'a' : 'span'"
                            v-if="row.commit"
                            :href="row.commitUrl ?? undefined"
                            target="_blank"
                            rel="noopener"
                            class="shrink-0 font-ui-mono text-[12.5px]/5 text-fg-secondary"
                            :class="{
                                'hover:text-fg-primary hover:underline hover:underline-offset-3':
                                    row.commitUrl,
                            }"
                            >{{ shortSha(row.commit) }}</component
                        >
                        <span aria-hidden="true">·</span>
                        <span class="shrink-0">{{ sentBy }}</span>
                    </p>
                </div>

                <DeployLog
                    v-if="log?.length && !logError"
                    :key="row.id"
                    :lines="log"
                    class="border-t border-edge"
                    :class="{
                        'mt-5': !(
                            hasFailed(row) ||
                            isGoing(row) ||
                            row.repo ||
                            row.image
                        ),
                    }"
                />
                <p
                    v-else
                    class="flex-1 border-t border-edge px-5 py-4 text-[13px]/5"
                    :class="logError ? 'text-status-down' : 'text-fg-muted'"
                    :role="logError ? 'alert' : undefined"
                >
                    {{
                        logError ??
                        (log === null
                            ? $t('Loading…')
                            : isGoing(row)
                              ? $t('Waiting for the machine to start it…')
                              : $t('The machine sent no log for this one.'))
                    }}
                </p>

                <footer
                    v-if="appUrl || canSend || canStop || canDismiss"
                    class="flex flex-wrap items-center gap-2 border-t border-edge px-5 py-3.5 max-sm:*:grow"
                >
                    <p
                        class="min-w-0 flex-1 text-[13px]/5 max-sm:basis-full"
                        :class="[
                            error ? 'text-status-down' : 'text-fg-muted',
                            {
                                'max-sm:hidden':
                                    !error && !(canSend && !reachable),
                            },
                        ]"
                        :role="error ? 'alert' : undefined"
                    >
                        <template v-if="error">{{ error }}</template>
                        <template v-else-if="canSend && !reachable">{{
                            $t('Its machine is offline')
                        }}</template>
                    </p>
                    <DashButton
                        v-if="canDismiss"
                        :label="
                            failing
                                ? $t('Mark as done')
                                : $t('Put back in Needs fixing')
                        "
                        :disabled="dismissing"
                        @click="emit('dismiss', failing)"
                    />
                    <DashButton
                        v-if="appUrl"
                        :label="$t('Open app')"
                        @click="router.visit(appUrl)"
                    />
                    <DashButton
                        v-if="canStop"
                        :label="$t('Stop waiting')"
                        :title="
                            $t(
                                'ServerOS asks the machine to cancel it, and stops waiting for it.',
                            )
                        "
                        :loading="sending === 'stop'"
                        @click="send('stop')"
                    />
                    <template v-if="canSend && reachable">
                        <DashButton
                            v-if="row.retryable"
                            :variant="row.fromGit ? 'secondary' : 'primary'"
                            :label="
                                hasFailed(row)
                                    ? $t('Try again')
                                    : $t('Deploy again')
                            "
                            :disabled="sending !== null"
                            :loading="sending === 'again'"
                            @click="send('again')"
                        />
                        <DashButton
                            v-if="row.fromGit"
                            variant="primary"
                            :label="$t('Deploy latest commit')"
                            :disabled="sending !== null"
                            :loading="sending === 'latest'"
                            @click="send('latest')"
                        />
                    </template>
                </footer>
            </template>
        </SheetContent>
    </Sheet>
</template>
