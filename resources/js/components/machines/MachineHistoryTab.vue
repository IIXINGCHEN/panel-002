<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed, ref, watch } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import { onWorkspace } from '@/lib/workspaceRoute';
import activityRoutes from '@/routes/workspace/activity';
import machinesRoutes from '@/routes/workspace/machines';

type Entry = {
    id: number;
    at: string;
    user: { name: string; avatar: string | null; support: boolean } | null;
    action: string;
    via: {
        source: string | null;
        client: string | null;
        workflow: string | null;
    };
    verb: string;
    subject: string | null;
    after: string | null;
    detail: string | null;
    mono: boolean;
    tone: 'neutral' | 'good' | 'warn' | 'bad';
    leads: boolean;
};

type Kind = 'all' | 'deploys' | 'updates' | 'changes' | 'access' | 'backups';

const props = defineProps<{
    workspaceSlug: string;
    machineId: number;
    machineName: string;
}>();

const kind = ref<Kind>('all');
const entries = ref<Entry[]>([]);
const hasMore = ref(false);
const keepDays = ref(365);
const canExport = ref(false);
const loading = ref(false);
const failed = ref(false);

const pills = computed<FilterPill<Kind>[]>(() => [
    { value: 'all', label: trans('All') },
    { value: 'deploys', label: trans('Deploys') },
    { value: 'updates', label: trans('Updates and security') },
    { value: 'changes', label: trans('Changes') },
    { value: 'access', label: trans('Access') },
    { value: 'backups', label: trans('Backups') },
]);

let seq = 0;

async function load(more = false): Promise<void> {
    const mine = ++seq;
    loading.value = true;
    failed.value = false;
    const before = more ? entries.value.at(-1)?.id : undefined;
    const url = onWorkspace(
        machinesRoutes.history(
            { workspace: props.workspaceSlug, machine: props.machineId },
            {
                query: {
                    kind: kind.value === 'all' ? undefined : kind.value,
                    before,
                },
            },
        ),
    ).url;

    try {
        const response = await fetch(url, {
            headers: { Accept: 'application/json' },
            credentials: 'same-origin',
        });
        if (!response.ok) throw new Error(String(response.status));
        const data = (await response.json()) as {
            entries: Entry[];
            hasMore: boolean;
            keepDays: number;
            canExport: boolean;
        };
        if (mine !== seq) return;
        entries.value = more
            ? [...entries.value, ...data.entries]
            : data.entries;
        hasMore.value = data.hasMore;
        keepDays.value = data.keepDays;
        canExport.value = data.canExport;
    } catch {
        if (mine === seq) failed.value = true;
    } finally {
        if (mine === seq) loading.value = false;
    }
}

watch(kind, () => load(), { immediate: true });

// A year of this machine, the way an auditor asks for it.
const exportUrl = computed(() => {
    const from = new Date(Date.now() - keepDays.value * 86_400_000)
        .toISOString()
        .slice(0, 10);

    return onWorkspace(
        activityRoutes.export(props.workspaceSlug, {
            query: { machine: props.machineId, from },
        }),
    ).url;
});

const days = computed(() => {
    const today = new Date().toDateString();
    const yesterday = new Date(Date.now() - 86_400_000).toDateString();
    const thisYear = new Date().getFullYear();
    const out: { key: string; label: string; entries: Entry[] }[] = [];

    for (const entry of entries.value) {
        const date = new Date(entry.at);
        const key = date.toDateString();
        let day = out.at(-1);
        if (!day || day.key !== key) {
            day = {
                key,
                label:
                    key === today
                        ? trans('Today')
                        : key === yesterday
                          ? trans('Yesterday')
                          : date.toLocaleDateString(undefined, {
                                weekday: 'long',
                                day: 'numeric',
                                month: 'long',
                                year:
                                    date.getFullYear() === thisYear
                                        ? undefined
                                        : 'numeric',
                            }),
                entries: [],
            };
            out.push(day);
        }
        day.entries.push(entry);
    }

    return out;
});

const TONES: Record<Entry['tone'], string> = {
    good: 'bg-status-live',
    warn: 'bg-status-pending',
    bad: 'bg-status-down',
    neutral: 'bg-fg-faint',
};

function who(entry: Entry): string {
    return entry.user?.name ?? 'ServerOS';
}

function time(at: string): string {
    return new Date(at).toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function via(entry: Entry): string | null {
    return (
        entry.via.workflow ??
        entry.via.client ??
        (entry.via.source === 'mcp'
            ? 'MCP'
            : entry.via.source === 'api'
              ? 'API'
              : null)
    );
}
</script>

<template>
    <section
        class="flex flex-col gap-4 px-6 py-4 max-sm:px-4"
        :aria-label="$t('History')"
    >
        <div class="flex flex-wrap items-center gap-x-4 gap-y-2.5">
            <div class="min-w-0 [scrollbar-width:none] overflow-x-auto">
                <FilterPills
                    v-model="kind"
                    :options="pills"
                    :label="$t('Show')"
                />
            </div>
            <span class="grow" />
            <span class="text-[12.5px]/4 text-fg-muted">{{
                keepDays >= 365
                    ? $t('Kept for a year')
                    : $t('Kept for :days days', { days: String(keepDays) })
            }}</span>
            <DashButton
                v-if="canExport"
                :label="$t('Export CSV')"
                icon="download"
                :href="exportUrl"
                download
            />
        </div>

        <div
            v-if="failed"
            class="dash-card px-[18px] py-6 text-center text-[13px]/5 text-fg-muted"
        >
            {{ $t('The history didn’t load.') }}
            <button
                type="button"
                class="cursor-pointer text-fg-secondary underline underline-offset-2"
                @click="load()"
            >
                {{ $t('Try again') }}
            </button>
        </div>

        <div
            v-else-if="!loading && entries.length === 0"
            class="dash-box flex flex-col items-center gap-1 rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-6 py-10 text-center"
        >
            <p class="text-[13.5px]/5 font-medium text-fg-primary">
                {{
                    kind === 'all'
                        ? $t('Nothing on :machine yet', {
                              machine: machineName,
                          })
                        : $t('Nothing like this on :machine yet', {
                              machine: machineName,
                          })
                }}
            </p>
            <p class="max-w-sm text-[13px]/5 text-fg-muted">
                {{
                    $t(
                        'Deploys, updates, changes, access and backups on this machine show here as they happen.',
                    )
                }}
            </p>
        </div>

        <div v-else class="flex flex-col gap-5">
            <section
                v-for="day in days"
                :key="day.key"
                class="flex flex-col gap-2"
            >
                <h3
                    class="text-[12px]/4 font-medium tracking-[-0.005em] text-fg-muted"
                >
                    {{ day.label }}
                </h3>
                <ol
                    class="dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                >
                    <li
                        v-for="entry in day.entries"
                        :key="entry.id"
                        class="flex gap-3 px-4 py-3 not-last:border-b-[0.5px] not-last:border-edge-row"
                    >
                        <time
                            :datetime="entry.at"
                            class="w-11 shrink-0 pt-px font-ui-mono text-[11.5px]/5 text-fg-muted tabular-nums"
                            >{{ time(entry.at) }}</time
                        >
                        <span
                            class="mt-[7px] size-1.5 shrink-0 rounded-full"
                            :class="TONES[entry.tone]"
                            aria-hidden="true"
                        />
                        <div class="flex min-w-0 flex-1 flex-col gap-0.5">
                            <p
                                class="text-[13px]/5 tracking-[-0.005em] text-fg-secondary"
                            >
                                <template v-if="entry.leads">
                                    <span class="font-medium text-fg-primary">{{
                                        entry.subject
                                    }}</span>
                                    {{ ' ' + entry.verb }}
                                </template>
                                <template v-else>
                                    <span class="font-medium text-fg-primary">{{
                                        who(entry)
                                    }}</span>
                                    {{ ' ' + entry.verb }}
                                    <span
                                        v-if="entry.subject"
                                        class="text-fg-primary"
                                        >{{ ' ' + entry.subject }}</span
                                    >
                                </template>
                                <template v-if="entry.after">{{
                                    ' ' + entry.after
                                }}</template>
                                <span
                                    v-if="via(entry)"
                                    class="ml-1.5 inline-flex h-[18px] items-center rounded-[5px] bg-black/[0.05] px-1.5 align-[1px] text-[11px]/4 text-fg-tertiary dark:bg-white/[0.07]"
                                    >{{ via(entry) }}</span
                                >
                            </p>
                            <p
                                v-if="entry.detail"
                                class="text-[12px]/[18px] break-words text-fg-muted"
                                :class="{ 'font-ui-mono': entry.mono }"
                            >
                                {{ entry.detail }}
                            </p>
                        </div>
                    </li>
                </ol>
            </section>

            <DashButton
                v-if="hasMore"
                class="self-center"
                :label="$t('Show older')"
                :loading="loading"
                :disabled="loading"
                @click="load(true)"
            />
        </div>
    </section>
</template>
