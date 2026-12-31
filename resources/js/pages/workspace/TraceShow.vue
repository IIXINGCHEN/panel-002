<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, ref } from 'vue';
import AskMurphy from '@/components/assistant/AskMurphy.vue';
import BrandLogo from '@/components/dash/BrandLogo.vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashTray from '@/components/dash/DashTray.vue';
import FilledIcon from '@/components/icons/FilledIcon.vue';
import { dayAndTime, lasting } from '@/components/monitors/monitors';
import type { TraceSpan } from '@/components/telemetry/telemetry';
import { appColour, took } from '@/components/telemetry/telemetry';
import TraceWaterfall from '@/components/telemetry/TraceWaterfall.vue';
import { onWorkspace, workspacePath } from '@/lib/workspaceRoute';
import monitorsRoutes from '@/routes/workspace/monitors';
import tracesRoutes from '@/routes/workspace/traces';
import type { Workspace } from '@/types';

const props = defineProps<{
    workspace: Workspace;
    ai: boolean;
    trace: {
        id: string;
        service: string;
        name: string;
        at: number;
        ms: number;
        error: boolean;
        machines: { id: number; name: string; provider: string | null }[];
        services: string[];
        spans: TraceSpan[];
        repeats: {
            name: string;
            service: string;
            count: number;
            ms: number;
        }[];
        logs: {
            id: number;
            at: number;
            service: string;
            level: string | null;
            message: string;
            exact: boolean;
        }[];
        deploys: {
            service: string;
            kind: string;
            commit: string | null;
            machineId: number;
            machine: string | null;
            at: string | null;
        }[];
    };
}>();

const copied = ref(false);
const startedAt = computed(() => new Date(props.trace.at).toISOString());

/** What each app spent on its own, without the time it waited for a step inside it. */
const shares = computed(() => {
    const stack: TraceSpan[] = [];
    const own = new Map<string, number>();
    const add = (service: string, ms: number): void => {
        own.set(service, (own.get(service) ?? 0) + ms);
    };
    for (const span of props.trace.spans) {
        stack.length = Math.min(stack.length, span.depth);
        const parent = stack[span.depth - 1];
        add(span.service, span.ms);
        if (parent) {
            const inside = Math.min(
                span.ms,
                Math.max(0, parent.from + parent.ms - span.from),
            );
            add(parent.service, -inside);
        }
        stack[span.depth] = span;
    }
    const total = [...own.values()].reduce(
        (sum, ms) => sum + Math.max(0, ms),
        0,
    );

    return [...own.entries()]
        .map(([service, ms]) => ({
            service,
            ms: Math.max(0, ms),
            share: total > 0 ? (Math.max(0, ms) / total) * 100 : 0,
        }))
        .sort((a, b) => b.ms - a.ms);
});

const figures = computed(() => [
    { label: trans('Took'), value: took(props.trace.ms) },
    {
        label: trans('Status'),
        value: props.trace.error ? trans('Failed') : trans('OK'),
        tone: props.trace.error ? 'text-status-down' : undefined,
    },
    { label: trans('Started'), value: dayAndTime(startedAt.value) },
    { label: trans('Steps'), value: String(props.trace.spans.length) },
]);

const levelTone: Record<string, string> = {
    error: 'text-status-down',
    fatal: 'text-status-down',
    warn: 'text-status-pending',
    warning: 'text-status-pending',
};

function logTime(at: number): string {
    return new Date(at).toLocaleTimeString([], {
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
        fractionalSecondDigits: 3,
        hour12: false,
    });
}

async function copyId(): Promise<void> {
    copied.value = true;
    setTimeout(() => (copied.value = false), 1500);
    await navigator.clipboard.writeText(props.trace.id);
}
</script>

<template>
    <Head :title="trace.name" />

    <DashHeader
        :crumbs="[
            {
                label: $t('Monitors'),
                href: onWorkspace(monitorsRoutes.index(workspace.slug)).url,
            },
            {
                label: $t('Traces'),
                href: onWorkspace(tracesRoutes.index(workspace.slug)).url,
            },
            { label: trace.name },
        ]"
    >
        <template #actions>
            <AskMurphy
                v-if="ai"
                :label="$t('Explain')"
                :prompt="
                    trace.error
                        ? $t(
                              'Explain this trace: what failed, why, and how do I fix it?',
                          )
                        : $t(
                              'Explain this trace: where did the time go, and is there anything to fix?',
                          )
                "
            />
            <DashButton
                :label="copied ? $t('Copied') : $t('Copy trace ID')"
                @click="copyId"
            />
        </template>
    </DashHeader>

    <div class="flex flex-col gap-3 px-5 py-4">
        <DashTray icon="activity-fill" :title="trace.service">
            <template #meta>
                <span class="flex min-w-0 items-center gap-3">
                    <Link
                        v-for="machine in trace.machines"
                        :key="machine.id"
                        :href="workspacePath(`/machines/${machine.id}`)"
                        class="flex min-w-0 items-center gap-1.5 hover:text-fg-primary"
                    >
                        <BrandLogo :name="machine.provider" />
                        <span class="truncate">{{ machine.name }}</span>
                    </Link>
                </span>
            </template>
            <dl class="grid grid-cols-2 gap-y-1 px-1 pb-3 sm:grid-cols-4">
                <div
                    v-for="figure in figures"
                    :key="figure.label"
                    class="flex min-w-0 flex-col gap-0.5 px-3 pt-3"
                >
                    <dt class="text-[12px]/4 text-fg-tertiary">
                        {{ figure.label }}
                    </dt>
                    <dd
                        class="truncate text-[17px]/6 font-medium tracking-[-0.015em] tabular-nums"
                        :class="figure.tone ?? 'text-fg-primary'"
                    >
                        {{ figure.value }}
                    </dd>
                </div>
            </dl>
            <div
                v-if="shares.length > 1"
                class="flex flex-col gap-2.5 border-t-[0.5px] border-edge px-4 py-3.5"
            >
                <span class="flex h-2 gap-0.5" aria-hidden="true">
                    <span
                        v-for="part in shares"
                        :key="part.service"
                        class="min-w-[3px] rounded-[2px]"
                        :style="{
                            flex: `${Math.max(part.share, 0.1)} 1 0%`,
                            background: appColour(trace.services, part.service),
                        }"
                    />
                </span>
                <span class="flex flex-wrap gap-x-5 gap-y-1 text-[12px]/4">
                    <span
                        v-for="part in shares"
                        :key="part.service"
                        class="flex items-center gap-1.5"
                    >
                        <span
                            class="size-2 rounded-[2px]"
                            :style="{
                                background: appColour(
                                    trace.services,
                                    part.service,
                                ),
                            }"
                            aria-hidden="true"
                        />
                        <span class="text-fg-secondary">{{
                            part.service
                        }}</span>
                        <span class="text-fg-muted tabular-nums">{{
                            took(part.ms)
                        }}</span>
                    </span>
                </span>
            </div>
        </DashTray>

        <ul
            v-if="trace.repeats.length || trace.deploys.length"
            class="flex flex-col gap-1.5 px-1 py-1 text-[13px]/5 text-fg-secondary"
        >
            <li
                v-for="repeat in trace.repeats"
                :key="repeat.name + repeat.service"
                class="flex items-start gap-2.5"
            >
                <FilledIcon
                    name="database-fill"
                    class="mt-0.5 shrink-0 text-status-pending"
                />
                <span class="min-w-0 text-pretty">{{
                    $t(
                        ':app ran “:step” :count times, :time in all. One query for all of them would be quicker.',
                        {
                            app: repeat.service,
                            step: repeat.name,
                            count: String(repeat.count),
                            time: took(repeat.ms),
                        },
                    )
                }}</span>
            </li>
            <li
                v-for="deploy in trace.deploys"
                :key="deploy.service + deploy.machineId"
                class="flex items-start gap-2.5"
            >
                <FilledIcon
                    name="branch-fill"
                    class="mt-0.5 shrink-0 text-fg-muted"
                />
                <span class="min-w-0 text-pretty">
                    {{
                        deploy.kind === 'rollback'
                            ? $t(':app was rolled back :time before this', {
                                  app: deploy.service,
                                  time: lasting(
                                      deploy.at ?? startedAt,
                                      trace.at,
                                  ),
                              })
                            : $t(':app was deployed :time before this', {
                                  app: deploy.service,
                                  time: lasting(
                                      deploy.at ?? startedAt,
                                      trace.at,
                                  ),
                              })
                    }}
                    <Link
                        v-if="deploy.commit"
                        :href="
                            workspacePath(
                                `/machines/${deploy.machineId}/services/${deploy.service}`,
                            )
                        "
                        class="font-ui-mono text-[12px] text-fg-muted hover:text-fg-primary"
                        >{{ deploy.commit }}</Link
                    >
                </span>
            </li>
        </ul>

        <DashTray
            icon="layers-fill"
            :title="$t('Steps')"
            guide="/guides/traces#reading-them"
            :guide-label="$t('How to read this')"
        >
            <TraceWaterfall
                :key="trace.id"
                :spans="trace.spans"
                :services="trace.services"
                :total="trace.ms"
            />
        </DashTray>

        <DashTray
            icon="docs-fill"
            :title="$t('Logs')"
            :meta="$t('what these apps wrote while it ran')"
        >
            <p
                v-if="trace.logs.length === 0"
                class="px-4 py-3.5 text-[13px]/5 text-fg-muted"
            >
                {{ $t('Nothing was logged at that moment.') }}
            </p>
            <div v-else class="max-h-[420px] overflow-auto py-1.5">
                <div
                    v-for="line in trace.logs"
                    :key="line.id"
                    class="flex gap-3 px-4 py-0.5 font-ui-mono text-[12px]/[18px]"
                    :class="{ 'bg-surface-hover': line.exact }"
                >
                    <span class="shrink-0 text-fg-faint tabular-nums">{{
                        logTime(line.at)
                    }}</span>
                    <span
                        v-if="trace.services.length > 1"
                        class="w-24 shrink-0 truncate text-fg-muted"
                        >{{ line.service }}</span
                    >
                    <span
                        class="min-w-0 break-words whitespace-pre-wrap"
                        :class="
                            levelTone[line.level ?? ''] ?? 'text-fg-secondary'
                        "
                        >{{ line.message }}</span
                    >
                </div>
            </div>
        </DashTray>
    </div>
</template>
