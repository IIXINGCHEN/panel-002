<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, onMounted, ref, useTemplateRef } from 'vue';
import AgentComposer from '@/components/agents/AgentComposer.vue';
import AgentStatus from '@/components/agents/AgentStatus.vue';
import { ago, taskPhrase, taskStatus } from '@/components/agents/agentTasks';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import AiProviders from '@/components/workspace/settings/AiProviders.vue';
import type { AiProvider } from '@/components/workspace/settings/AiProviders.vue';
import { docsUrl } from '@/lib/docs';
import { onWorkspace } from '@/lib/workspaceRoute';
import agentsRoutes from '@/routes/workspace/agents';
import machinesRoutes from '@/routes/workspace/machines';
import settingsRoutes from '@/routes/workspace/settings';
import type { Box } from '@/components/agents/AgentComposer.vue';
import type {
    Hosting,
    StartContext,
    TaskRow,
} from '@/components/agents/agentTasks';
import PlanLock from '@/components/workspace/PlanLock.vue';
import type { Workspace, WorkspaceAccess } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    tasks: TaskRow[];
    boxes: Box[];
    planAllows: boolean;
    twoFactor: boolean;
    context: StartContext | null;
    hosting?: Hosting | null;
}>();

const page = usePage<{
    workspaceAccess: WorkspaceAccess | null;
    docsUrl: string;
    aiKeys?: {
        providers: AiProvider[];
        agentUses: string;
        canManage: boolean;
    };
}>();
const docsBase = computed(() => page.props.docsUrl);
const keysOpen = ref(false);
const canManage = computed(
    () =>
        page.props.workspaceAccess?.permissions.includes('manage-machines') ??
        false,
);

const composer = useTemplateRef<InstanceType<typeof AgentComposer>>('composer');

// Ways in for a first task; each fills the prompt to finish in your words.
const starters = [
    { label: trans('Fix a bug'), prompt: trans('Fix this bug: ') },
    {
        label: trans('Add tests'),
        prompt: trans('Add tests for '),
    },
    {
        label: trans('Find security problems'),
        prompt: trans(
            'Review this repository for security problems. Change nothing. List the most important first, each with the file and line and why it matters.',
        ),
    },
    {
        label: trans('Update dependencies'),
        prompt: trans(
            'Update dependencies with patch and minor releases only, fix anything that breaks, and keep the change small.',
        ),
    },
    {
        label: trans('Explain the code'),
        prompt: trans('Explain how this works, and change nothing: '),
    },
];

const working = computed(
    () => props.tasks.filter((t) => t.status === 'running').length,
);

type Filter = 'all' | 'working' | 'review' | 'done' | 'failed';

const FILTERS: Record<Exclude<Filter, 'all'>, TaskRow['status'][]> = {
    working: ['running', 'queued', 'new'],
    review: ['review'],
    done: ['merged', 'done', 'stopped'],
    failed: ['failed'],
};

const filter = ref<Filter>('all');
const count = (key: Exclude<Filter, 'all'>): number =>
    props.tasks.filter((t) => FILTERS[key].includes(t.status)).length;
const pills = computed<FilterPill<Filter>[]>(() => [
    { value: 'all', label: trans('All'), count: props.tasks.length },
    { value: 'working', label: trans('Working'), count: count('working') },
    { value: 'review', label: trans('To review'), count: count('review') },
    { value: 'done', label: trans('Done'), count: count('done') },
    { value: 'failed', label: trans('Failed'), count: count('failed') },
]);

// What still needs someone first, then the newest.
const order = ['review', 'running', 'queued', 'failed'];
const rows = computed(() =>
    [...props.tasks]
        .filter(
            (t) =>
                filter.value === 'all' ||
                FILTERS[filter.value].includes(t.status),
        )
        .sort((a, b) => {
            const rank = (s: string) =>
                order.includes(s) ? order.indexOf(s) : order.length;

            return (
                rank(a.status) - rank(b.status) ||
                (b.updatedAt ?? '').localeCompare(a.updatedAt ?? '')
            );
        }),
);

// The composer stays shut until these are in place. Say which one, with the way to do it:
// a greyed-out box with nothing to press reads as broken.
const blocker = computed<{
    text: string;
    action: string;
    href: string;
} | null>(() => {
    if (!canManage.value || (!props.planAllows && !props.hosting)) return null;
    if (!props.twoFactor)
        return {
            text: trans(
                'Agents can change your code and servers, so starting one needs two-factor sign-in on your account.',
            ),
            action: trans('Turn on two-factor'),
            href: onWorkspace(settingsRoutes.security(props.workspace.slug))
                .url,
        };
    if (!props.boxes.length && !props.hosting)
        return {
            text: trans(
                'Agents run on your own machines. Connect one, then set it up for agents here.',
            ),
            action: trans('Connect a machine'),
            href: onWorkspace(machinesRoutes.index(props.workspace.slug)).url,
        };

    return null;
});

function taskHref(id: number): string {
    return onWorkspace(
        agentsRoutes.show({ workspace: props.workspace.slug, task: id }),
    ).url;
}

const busy = computed(
    () => working.value > 0 || props.tasks.some((t) => t.status === 'queued'),
);

let poll: ReturnType<typeof setInterval> | undefined;
onMounted(() => {
    poll = setInterval(() => {
        if (busy.value && document.visibilityState === 'visible') {
            router.reload({ only: ['tasks'] });
        }
    }, 3000);
});
onBeforeUnmount(() => clearInterval(poll));
</script>

<template>
    <Head :title="$t('Agents')" />

    <DashHeader :crumbs="[{ label: $t('Agents') }]">
        <template #actions>
            <DashButton
                icon="docs-fill"
                :label="$t('What agents can do')"
                :href="docsUrl(docsBase, '/guides/agents')"
                external
                class="max-sm:hidden!"
            />
            <DashButton
                v-if="page.props.aiKeys"
                icon="key-fill"
                :label="$t('AI keys')"
                aria-haspopup="dialog"
                @click="keysOpen = true"
            />
        </template>
    </DashHeader>

    <div
        class="mx-auto flex w-full max-w-[880px] min-w-0 flex-col gap-10 px-5 pt-8 pb-12 sm:px-8"
    >
        <section
            class="flex min-w-0 flex-col gap-3"
            :aria-label="$t('New task')"
        >
            <p class="text-[13px]/5 text-fg-tertiary">
                {{
                    hosting
                        ? $t(
                              'Claude Code, Codex or OpenCode, on your machines or ours. Each agent hands back a pull request.',
                          )
                        : $t(
                              'Claude Code, Codex or OpenCode on your own machines. Each agent hands back a pull request.',
                          )
                }}
            </p>
            <div
                v-if="blocker"
                class="dash-box flex flex-wrap items-center gap-x-4 gap-y-2 rounded-[10px] border-[0.5px] border-edge-card bg-surface-card px-3.5 py-2.5"
                role="status"
            >
                <FilledIcon
                    name="lock-fill"
                    :size="14"
                    class="shrink-0 text-fg-muted"
                />
                <p
                    class="min-w-0 flex-1 basis-64 text-[13px]/5 text-fg-secondary"
                >
                    {{ blocker.text }}
                </p>
                <DashButton
                    variant="primary"
                    :label="blocker.action"
                    :href="blocker.href"
                />
            </div>
            <PlanLock
                :locked="!planAllows && !hosting"
                feature="Agents"
                plan="pro"
                :description="
                    $t(
                        'Run coding agents on the machines you already pay for, side by side, with a pull request at the end.',
                    )
                "
            >
                <AgentComposer
                    ref="composer"
                    class="w-full"
                    :boxes="boxes"
                    :two-factor="twoFactor"
                    :plan-allows="planAllows"
                    :can-manage="canManage"
                    :context="context"
                    :hosting="hosting"
                />
            </PlanLock>
            <div
                v-if="!context && canManage"
                class="-ml-2 flex flex-wrap gap-0.5"
            >
                <button
                    v-for="s in starters"
                    :key="s.label"
                    type="button"
                    class="flex h-7 cursor-pointer items-center rounded-[7px] px-2 text-[12.5px]/4 text-fg-tertiary transition-colors hover:bg-surface-hover hover:text-fg-primary focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-(--ds-ring)"
                    @click="composer?.suggest(s.prompt)"
                >
                    {{ s.label }}
                </button>
            </div>
        </section>

        <section class="flex min-w-0 flex-col gap-3" :aria-label="$t('Tasks')">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h2
                    class="flex items-center gap-2 text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('Tasks') }}
                    <span
                        v-if="working"
                        class="size-1.5 animate-pulse rounded-full bg-status-live motion-reduce:animate-none"
                        :title="$t('Working')"
                        aria-hidden="true"
                    />
                </h2>
                <FilterPills
                    v-if="tasks.length"
                    v-model="filter"
                    :options="pills"
                    :label="$t('Show')"
                />
            </div>

            <ul
                v-if="rows.length"
                class="dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
            >
                <li
                    v-for="task in rows"
                    :key="task.id"
                    class="border-edge-row not-last:border-b-[0.5px]"
                >
                    <Link
                        :href="taskHref(task.id)"
                        prefetch
                        class="group flex min-h-[56px] min-w-0 items-center gap-4 px-4 py-2.5 transition-colors hover:bg-surface-hover focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-(--ds-ring)"
                    >
                        <span class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <span
                                class="truncate text-[13.5px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                                >{{ task.title }}</span
                            >
                            <span
                                class="truncate font-ui-mono text-[11.5px]/4 text-fg-muted"
                                >{{ task.repo ?? task.machine.name }}</span
                            >
                        </span>
                        <span
                            class="w-28 shrink-0 truncate text-[12.5px]/4 text-fg-tertiary max-md:hidden"
                            >{{ task.agentName }}</span
                        >
                        <AgentStatus
                            class="w-36 shrink-0 text-[12.5px]/4 text-fg-secondary"
                            :label="taskPhrase(task)"
                            :tone="taskStatus(task.status).tone"
                            :busy="task.status === 'running'"
                        />
                        <span
                            class="w-16 shrink-0 text-right text-[12px]/4 whitespace-nowrap text-fg-muted tabular-nums max-sm:hidden"
                            >{{ ago(task.updatedAt) }}</span
                        >
                    </Link>
                </li>
            </ul>
            <p
                v-else
                class="rounded-[12px] border-[0.5px] border-dashed border-edge-strong px-4 py-10 text-center text-[13px]/5 text-fg-muted"
            >
                {{
                    tasks.length
                        ? $t('Nothing matches.')
                        : $t('Your tasks show here.')
                }}
            </p>
        </section>
    </div>

    <Dialog v-model:open="keysOpen">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-(--ds-text) sm:max-w-xl"
        >
            <div class="flex flex-col gap-1 px-5 pt-5 pb-4">
                <DialogTitle class="text-base/6 font-semibold">{{
                    $t('AI keys')
                }}</DialogTitle>
                <DialogDescription
                    class="text-[13px]/5 text-pretty text-(--ds-text-muted)"
                >
                    {{
                        $t(
                            'Agents use your own Anthropic or OpenAI key, so model usage is billed to you, not marked up. Keys are stored encrypted and only handed to the runs that need them.',
                        )
                    }}
                </DialogDescription>
            </div>
            <div class="max-h-[70vh] overflow-y-auto px-5 pb-5">
                <AiProviders
                    v-if="page.props.aiKeys"
                    v-bind="page.props.aiKeys"
                />
            </div>
        </DialogContent>
    </Dialog>
</template>
