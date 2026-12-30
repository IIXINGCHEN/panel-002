<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import ActivityTabs from '@/components/workspace/ActivityTabs.vue';
import DashUnitField from '@/components/dash/DashUnitField.vue';
import FilterPills from '@/components/dash/FilterPills.vue';
import type { FilterPill } from '@/components/dash/FilterPills.vue';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogTitle,
} from '@/components/ui/dialog';
import {
    licenseSettingsPath,
    useSelfHosted,
} from '@/composables/useSelfHosted';
import { useUpgradeLink } from '@/composables/useUpgradeLink';
import { onWorkspace } from '@/lib/workspaceRoute';
import activityRoutes from '@/routes/workspace/activity';
import evidenceRoutes from '@/routes/workspace/evidence';
import reviewRoutes from '@/routes/workspace/evidence/reviews';
import targetRoutes from '@/routes/workspace/evidence/targets';
import type { Workspace } from '@/types';

type Period = 'quarter' | 'half' | 'year' | 'custom';
type Severity = {
    severity: string;
    target: number | null;
    fixed: number;
    median: number | null;
    onTarget: number | null;
    open: number;
    overdue: number;
};
type Summary = {
    patches: {
        fixed: number;
        open: number;
        overdue: number;
        updates: number;
        severities: Severity[];
    };
    access: {
        members: number;
        twoFactor: number;
        sso: number;
        keys: number;
        ssh: number;
        changes: number;
        reviews: number;
        lastReview: {
            at: string;
            by: string;
            kept: number;
            removed: number;
        } | null;
    };
    changes: {
        total: number;
        byPeople: number;
        deploys: number;
        deploysFailed: number;
    };
    backups: {
        runs: number;
        failed: number;
        restores: number;
        restoresFailed: number;
        covered: number;
        machines: number;
    };
};
type AccessItem = {
    key: string;
    kind: 'member' | 'service' | 'key' | 'ssh';
    name: string;
    detail: string | null;
    since: string | null;
    lastUsed: string | null;
    twoFactor: boolean | null;
    sso: boolean | null;
};
type Review = {
    id: number;
    at: string;
    by: string;
    kept: number;
    removed: number;
    note: string | null;
};
type Control = { id: string; name: string; shows: string; files: string[] };

const props = defineProps<{
    workspace: Workspace;
    available: boolean;
    period: Period;
    framework: string;
    frameworks: { value: string; label: string }[];
    from: string;
    to: string;
    /** The first and last days a pack can cover, as 2026-12-28. */
    earliest: string;
    today: string;
    targets: Record<string, number>;
    controls: Control[];
    summary: Summary | null;
    access: AccessItem[];
    reviews: Review[];
}>();

const upgrade = useUpgradeLink();
const selfHosted = useSelfHosted();

const period = ref<Period>(props.period);
const framework = ref(props.framework);

const periods = computed<FilterPill<Period>[]>(() => [
    { value: 'quarter', label: trans('Last 3 months') },
    { value: 'half', label: trans('Last 6 months') },
    { value: 'year', label: trans('Last 12 months') },
    { value: 'custom', label: trans('Custom dates') },
]);
const frameworkPills = computed<FilterPill<string>[]>(() =>
    props.frameworks.map((f) => ({ value: f.value, label: f.label })),
);

// Custom dates start as the days on screen. They're UTC days, like the times in the pack.
const dates = reactive({
    from: props.from.slice(0, 10),
    to: props.to.slice(0, 10),
});
const query = computed(() => ({
    period: props.period,
    framework: props.framework,
    ...(props.period === 'custom'
        ? { from: props.from.slice(0, 10), to: props.to.slice(0, 10) }
        : {}),
}));

function choose(): void {
    if (period.value === 'custom' && (!dates.from || !dates.to)) return;
    router.get(
        onWorkspace(
            evidenceRoutes.index(props.workspace.slug, {
                query: {
                    period: period.value,
                    framework: framework.value,
                    ...(period.value === 'custom' ? dates : {}),
                },
            }),
        ).url,
        {},
        {
            preserveScroll: true,
            preserveState: true,
            replace: true,
            // The server keeps the dates inside the record, so show what it used.
            onSuccess: () => {
                dates.from = props.from.slice(0, 10);
                dates.to = props.to.slice(0, 10);
            },
        },
    );
}

const downloadUrl = computed(
    () =>
        onWorkspace(
            evidenceRoutes.download(props.workspace.slug, {
                query: query.value,
            }),
        ).url,
);
const activityUrl = computed(
    () => onWorkspace(activityRoutes.index(props.workspace.slug)).url,
);

function day(at: string): string {
    return new Date(at).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
    });
}

function utcDay(at: string): string {
    return new Date(at).toLocaleDateString(undefined, {
        day: 'numeric',
        month: 'short',
        year: 'numeric',
        timeZone: 'UTC',
    });
}

const range = computed(() =>
    trans(':from to :to', { from: utcDay(props.from), to: utcDay(props.to) }),
);

const dateField =
    'h-[31px] cursor-text rounded-[8px] border-[0.5px] border-edge-control bg-surface-control px-2 font-ui text-[12.5px]/4 text-fg-secondary outline-none focus-visible:outline-2 focus-visible:outline-(--ds-ring) dark:[color-scheme:dark]';

const SEVERITIES = ['critical', 'high', 'medium', 'low'] as const;
const settingTargets = ref(false);
const targetForm = useForm<Record<(typeof SEVERITIES)[number], number>>({
    critical: 0,
    high: 0,
    medium: 0,
    low: 0,
});

function editTargets(): void {
    for (const severity of SEVERITIES) {
        targetForm[severity] = props.targets[severity];
    }
    targetForm.clearErrors();
    settingTargets.value = true;
}

function saveTargets(): void {
    targetForm.put(onWorkspace(targetRoutes.update(props.workspace.slug)).url, {
        preserveScroll: true,
        onSuccess: () => (settingTargets.value = false),
    });
}

const FILES: Record<string, string> = {
    'summary.html':
        'The summary to read or print, with each control and its files',
    'patches.csv':
        'Every vulnerability fixed: when it was found, when it was fixed, and how many days that took',
    'open-vulnerabilities.csv':
        'What was still open at the end of the period, and what was past its target',
    'access.csv':
        'Members, roles, two-factor and single sign-on, keys and SSH access',
    'access-reviews.csv':
        'Each review, with every person and key marked keep or remove',
    'changes.csv':
        'Every change in the period: who, what, where, when and from which address',
    'deploys.csv': 'Every deploy and rollback, and how each one ended',
    'sign-ins.csv': 'Each sign-in: who, how, two-factor and country',
    'backups.csv': 'Every backup and restore, and how each one ended',
    'manifest.json': 'A SHA-256 hash of every file, so a change later shows',
};

// The review: every person and key starts as keep, and you mark what should go.
const reviewing = ref(false);
const saving = ref(false);
const note = ref('');
const decisions = reactive<
    Record<string, { decision: 'keep' | 'remove'; note: string }>
>({});

function startReview(): void {
    for (const item of props.access) {
        decisions[item.key] = { decision: 'keep', note: '' };
    }
    note.value = '';
    reviewing.value = true;
}

const groups = computed(() =>
    (
        [
            ['member', trans('Members')],
            ['service', trans('Service accounts')],
            ['key', trans('API and MCP keys')],
            ['ssh', trans('SSH access on machines')],
        ] as const
    )
        .map(([kind, label]) => ({
            kind,
            label,
            items: props.access.filter((i) => i.kind === kind),
        }))
        .filter((g) => g.items.length > 0),
);

const toRemove = computed(
    () =>
        Object.values(decisions).filter((d) => d.decision === 'remove').length,
);

const keepOrRemove = computed<FilterPill<'keep' | 'remove'>[]>(() => [
    { value: 'keep', label: trans('Keep') },
    { value: 'remove', label: trans('Remove') },
]);

function saveReview(): void {
    saving.value = true;
    router.post(
        onWorkspace(reviewRoutes.store(props.workspace.slug)).url,
        { decisions, note: note.value || null },
        {
            preserveScroll: true,
            onSuccess: () => (reviewing.value = false),
            onFinish: () => (saving.value = false),
        },
    );
}

const SEVERITY_TONE: Record<string, string> = {
    critical: 'bg-status-down',
    high: 'bg-status-pending',
    medium: 'bg-dash-blue',
    low: 'bg-fg-faint',
    unknown: 'bg-fg-faint',
};

function since(item: AccessItem): string {
    return [
        item.since ? trans('since :date', { date: day(item.since) }) : null,
        item.lastUsed
            ? trans('last used :date', { date: day(item.lastUsed) })
            : null,
    ]
        .filter(Boolean)
        .join(' · ');
}
</script>

<template>
    <Head :title="$t('Evidence')" />

    <DashHeader
        :crumbs="[
            { label: $t('Activity'), href: activityUrl },
            { label: $t('Evidence') },
        ]"
    >
        <template v-if="available" #actions>
            <DashButton
                variant="primary"
                icon="download"
                :label="$t('Download pack')"
                :href="downloadUrl"
                download
            />
        </template>
    </DashHeader>

    <ActivityTabs active="evidence" />

    <div
        class="mx-auto flex w-full max-w-[1040px] flex-col gap-7 px-6 py-7 max-sm:px-4"
    >
        <div class="flex flex-col gap-1.5">
            <h1
                class="text-[22px]/7 font-medium tracking-[-0.02em] text-fg-primary"
            >
                {{ $t('Evidence for your audit') }}
            </h1>
            <p
                class="max-w-[620px] text-[13.5px]/[21px] text-pretty text-fg-tertiary"
            >
                {{
                    $t(
                        'A pack for SOC 2 or ISO 27001, made from what ServerOS already records: how fast security fixes went on, who has access and the reviews of it, every change and deploy, and your backups.',
                    )
                }}
            </p>
        </div>

        <div
            v-if="!available"
            class="dash-box flex flex-col items-start gap-3 rounded-[14px] border-[0.5px] border-edge-card bg-surface-card px-6 py-6"
        >
            <p class="text-[14px]/5 font-medium text-fg-primary">
                {{
                    selfHosted
                        ? $t('Evidence packs need a ServerOS license')
                        : $t('Evidence packs are part of paid workspaces')
                }}
            </p>
            <p class="max-w-[560px] text-[13px]/5 text-fg-tertiary">
                {{
                    $t(
                        'The record they’re made from is kept for every workspace, so a pack covers the whole year once you turn them on. Each machine’s History tab and the activity export work without them.',
                    )
                }}
            </p>
            <DashButton
                v-if="selfHosted"
                variant="primary"
                :label="$t('Add a license')"
                :href="licenseSettingsPath()"
            />
            <DashButton
                v-else-if="upgrade"
                variant="primary"
                :label="upgrade.label"
                :href="upgrade.href"
            />
        </div>

        <template v-else-if="summary">
            <div class="flex flex-wrap items-center gap-x-3 gap-y-2.5">
                <div class="max-w-full [scrollbar-width:none] overflow-x-auto">
                    <FilterPills
                        v-model="period"
                        :options="periods"
                        :label="$t('Period')"
                        @update:model-value="choose"
                    />
                </div>
                <FilterPills
                    v-model="framework"
                    :options="frameworkPills"
                    :label="$t('Framework')"
                    @update:model-value="choose"
                />
                <div
                    v-if="period === 'custom'"
                    class="flex items-center gap-1.5"
                >
                    <label class="sr-only" for="evidence-from">{{
                        $t('From')
                    }}</label>
                    <input
                        id="evidence-from"
                        v-model="dates.from"
                        type="date"
                        :class="dateField"
                        :min="earliest"
                        :max="dates.to || today"
                        @change="choose"
                    />
                    <span class="text-[12.5px]/4 text-fg-muted">{{
                        $t('to')
                    }}</span>
                    <label class="sr-only" for="evidence-to">{{
                        $t('To')
                    }}</label>
                    <input
                        id="evidence-to"
                        v-model="dates.to"
                        type="date"
                        :class="dateField"
                        :min="dates.from || earliest"
                        :max="today"
                        @change="choose"
                    />
                </div>
                <span class="grow" />
                <span class="text-[12.5px]/4 text-fg-muted tabular-nums">{{
                    period === 'custom'
                        ? $t('The record is kept for a year, back to :date', {
                              date: utcDay(earliest),
                          })
                        : range
                }}</span>
            </div>

            <div
                class="grid grid-cols-4 gap-3 max-lg:grid-cols-2 max-sm:grid-cols-1"
            >
                <div
                    v-for="tile in [
                        {
                            label: $t('Vulnerabilities fixed'),
                            value: summary.patches.fixed,
                            line: $t(':open open, :overdue past target', {
                                open: String(summary.patches.open),
                                overdue: String(summary.patches.overdue),
                            }),
                            warn: summary.patches.overdue > 0,
                        },
                        {
                            label: $t('Members'),
                            value: summary.access.members,
                            line: $t(
                                ':twoFactor with two-factor, :sso with SSO',
                                {
                                    twoFactor: String(summary.access.twoFactor),
                                    sso: String(summary.access.sso),
                                },
                            ),
                            warn:
                                summary.access.twoFactor <
                                summary.access.members,
                        },
                        {
                            label: $t('Deploys'),
                            value: summary.changes.deploys,
                            line: $t(':failed failed, :total changes in all', {
                                failed: String(summary.changes.deploysFailed),
                                total: summary.changes.total.toLocaleString(),
                            }),
                            warn: false,
                        },
                        {
                            label: $t('Backups'),
                            value: summary.backups.runs,
                            line: $t(
                                ':covered of :machines machines, :restores restores',
                                {
                                    covered: String(summary.backups.covered),
                                    machines: String(summary.backups.machines),
                                    restores: String(summary.backups.restores),
                                },
                            ),
                            warn:
                                summary.backups.covered <
                                summary.backups.machines,
                        },
                    ]"
                    :key="tile.label"
                    class="dash-box flex flex-col gap-1 rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-4 py-3.5"
                >
                    <span class="text-[12.5px]/4 text-fg-muted">{{
                        tile.label
                    }}</span>
                    <span
                        class="text-[24px]/8 font-medium tracking-[-0.02em] text-fg-primary tabular-nums"
                        >{{ tile.value.toLocaleString() }}</span
                    >
                    <span
                        class="text-[12.5px]/4"
                        :class="
                            tile.warn
                                ? 'text-status-pending'
                                : 'text-fg-tertiary'
                        "
                        >{{ tile.line }}</span
                    >
                </div>
            </div>

            <section class="flex flex-col gap-3">
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <h2
                        class="text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >
                        {{ $t('How fast security fixes went on') }}
                    </h2>
                    <div class="flex items-center gap-3">
                        <span class="text-[12.5px]/4 text-fg-muted">{{
                            $t(':count update runs finished', {
                                count: summary.patches.updates.toLocaleString(),
                            })
                        }}</span>
                        <DashButton
                            :label="$t('Change targets')"
                            @click="editTargets"
                        />
                    </div>
                </div>
                <div
                    v-if="summary.patches.severities.length === 0"
                    class="dash-box rounded-[12px] border-[0.5px] border-edge-card bg-surface-card px-5 py-6 text-[13px]/5 text-fg-muted"
                >
                    {{
                        $t(
                            'No known vulnerabilities were found or fixed in this period.',
                        )
                    }}
                </div>
                <div
                    v-else
                    class="dash-box overflow-x-auto rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                >
                    <table class="w-full min-w-[620px] text-[13px]/5">
                        <thead>
                            <tr class="text-[12px]/4 text-fg-muted">
                                <th class="px-4 py-2.5 text-left font-medium">
                                    {{ $t('Severity') }}
                                </th>
                                <th
                                    v-for="head in [
                                        $t('Target'),
                                        $t('Fixed'),
                                        $t('Median days'),
                                        $t('On target'),
                                        $t('Still open'),
                                        $t('Past target'),
                                    ]"
                                    :key="head"
                                    class="px-4 py-2.5 text-right font-medium"
                                >
                                    {{ head }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr
                                v-for="row in summary.patches.severities"
                                :key="row.severity"
                                class="border-t-[0.5px] border-edge-row text-fg-secondary tabular-nums"
                            >
                                <td class="px-4 py-2.5">
                                    <span
                                        class="flex items-center gap-2 capitalize"
                                    >
                                        <span
                                            class="size-1.5 rounded-full"
                                            :class="SEVERITY_TONE[row.severity]"
                                        />
                                        {{ $t(row.severity) }}
                                    </span>
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    {{
                                        row.target === null
                                            ? '–'
                                            : $t(':days days', {
                                                  days: String(row.target),
                                              })
                                    }}
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    {{ row.fixed }}
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    {{ row.median ?? '–' }}
                                </td>
                                <td
                                    class="px-4 py-2.5 text-right"
                                    :class="
                                        row.onTarget === null
                                            ? ''
                                            : row.onTarget >= 90
                                              ? 'text-status-live'
                                              : 'text-status-pending'
                                    "
                                >
                                    {{
                                        row.onTarget === null
                                            ? '–'
                                            : `${row.onTarget}%`
                                    }}
                                </td>
                                <td class="px-4 py-2.5 text-right">
                                    {{ row.open }}
                                </td>
                                <td
                                    class="px-4 py-2.5 text-right"
                                    :class="{
                                        'text-status-down': row.overdue > 0,
                                    }"
                                >
                                    {{ row.overdue }}
                                </td>
                            </tr>
                        </tbody>
                    </table>
                </div>
            </section>

            <section class="flex flex-col gap-3">
                <h2
                    class="text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                >
                    {{ $t('Access reviews') }}
                </h2>
                <div
                    class="dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                >
                    <div
                        class="flex flex-wrap items-center gap-x-4 gap-y-3 px-5 py-4"
                    >
                        <div
                            class="flex min-w-0 flex-1 basis-72 flex-col gap-0.5"
                        >
                            <p class="text-[13.5px]/5 text-fg-primary">
                                {{
                                    summary.access.lastReview
                                        ? $t('Last reviewed :date by :name', {
                                              date: day(
                                                  summary.access.lastReview.at,
                                              ),
                                              name: summary.access.lastReview
                                                  .by,
                                          })
                                        : $t('No access review in this period')
                                }}
                            </p>
                            <p class="text-[12.5px]/[18px] text-fg-tertiary">
                                {{
                                    $t(
                                        'Go through everyone and everything with access, :count in all, and mark each one keep or remove. Auditors ask for one every quarter.',
                                        {
                                            count: String(
                                                summary.access.members +
                                                    summary.access.keys +
                                                    summary.access.ssh,
                                            ),
                                        },
                                    )
                                }}
                            </p>
                        </div>
                        <DashButton
                            :label="$t('Start an access review')"
                            @click="startReview"
                        />
                    </div>
                    <ol
                        v-if="reviews.length"
                        class="border-t-[0.5px] border-edge-row"
                    >
                        <li
                            v-for="review in reviews"
                            :key="review.id"
                            class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 px-5 py-2.5 text-[13px]/5 not-last:border-b-[0.5px] not-last:border-edge-row"
                        >
                            <span
                                class="w-28 shrink-0 text-fg-muted tabular-nums"
                                >{{ day(review.at) }}</span
                            >
                            <span class="text-fg-secondary">{{
                                review.by
                            }}</span>
                            <span class="text-fg-muted">{{
                                $t(':kept kept, :removed to remove', {
                                    kept: String(review.kept),
                                    removed: String(review.removed),
                                })
                            }}</span>
                            <span
                                v-if="review.note"
                                class="basis-full text-[12.5px]/[18px] text-fg-tertiary"
                                >{{ review.note }}</span
                            >
                        </li>
                    </ol>
                </div>
            </section>

            <section class="grid grid-cols-2 gap-6 max-lg:grid-cols-1">
                <div class="flex flex-col gap-3">
                    <h2
                        class="text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >
                        {{
                            $t(':framework controls', {
                                framework:
                                    frameworks.find(
                                        (f) => f.value === framework,
                                    )?.label ?? '',
                            })
                        }}
                    </h2>
                    <ol
                        class="dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                    >
                        <li
                            v-for="control in controls"
                            :key="control.id"
                            class="flex gap-3 px-4 py-3 not-last:border-b-[0.5px] not-last:border-edge-row"
                        >
                            <span
                                class="w-14 shrink-0 font-ui-mono text-[12px]/5 text-fg-secondary"
                                >{{ control.id }}</span
                            >
                            <div class="flex min-w-0 flex-col gap-1">
                                <span class="text-[13px]/5 text-fg-primary">{{
                                    $t(control.name)
                                }}</span>
                                <span class="flex flex-wrap gap-1">
                                    <code
                                        v-for="file in control.files"
                                        :key="file"
                                        class="rounded-[5px] bg-black/[0.05] px-1.5 font-ui-mono text-[11.5px]/[18px] text-fg-tertiary dark:bg-white/[0.07]"
                                        >{{ file }}</code
                                    >
                                </span>
                            </div>
                        </li>
                    </ol>
                </div>
                <div class="flex flex-col gap-3">
                    <h2
                        class="text-[14px]/5 font-medium tracking-[-0.01em] text-fg-primary"
                    >
                        {{ $t('In the pack') }}
                    </h2>
                    <ol
                        class="dash-box flex flex-col overflow-hidden rounded-[12px] border-[0.5px] border-edge-card bg-surface-card"
                    >
                        <li
                            v-for="(text, file) in FILES"
                            :key="file"
                            class="flex flex-col gap-0.5 px-4 py-2.5 not-last:border-b-[0.5px] not-last:border-edge-row"
                        >
                            <code
                                class="font-ui-mono text-[12px]/[18px] text-fg-primary"
                                >{{ file }}</code
                            >
                            <span
                                class="text-[12.5px]/[18px] text-fg-tertiary"
                                >{{ $t(text) }}</span
                            >
                        </li>
                    </ol>
                    <p class="text-[12px]/[18px] text-fg-muted">
                        {{
                            $t(
                                'Fix targets: critical :critical days, high :high, medium :medium, low :low. The pack is evidence for your auditor; it doesn’t certify anything on its own.',
                                {
                                    critical: String(targets.critical),
                                    high: String(targets.high),
                                    medium: String(targets.medium),
                                    low: String(targets.low),
                                },
                            )
                        }}
                    </p>
                </div>
            </section>
        </template>
    </div>

    <Dialog v-model:open="reviewing">
        <DialogContent
            class="workspace-panel ds-modal flex max-h-[calc(100dvh-48px)] flex-col gap-0 p-0 font-ui text-foreground sm:max-w-[640px]"
        >
            <div class="flex flex-col gap-1.5 px-6 pt-6 pb-4">
                <DialogTitle
                    class="text-[16px]/6 font-medium tracking-[-0.01em]"
                >
                    {{ $t('Access review') }}
                </DialogTitle>
                <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                    {{
                        $t(
                            'Everyone and every key starts as keep. Mark what should go, and say why if it helps. Saving records the review; take the access away on its own page after.',
                        )
                    }}
                </DialogDescription>
            </div>

            <div
                class="flex min-h-0 flex-col gap-5 overflow-y-auto border-y-[0.5px] border-edge-row px-6 py-4"
            >
                <section
                    v-for="group in groups"
                    :key="group.kind"
                    class="flex flex-col gap-2"
                >
                    <h3 class="text-[12px]/4 font-medium text-fg-muted">
                        {{ group.label }}
                    </h3>
                    <ul class="flex flex-col">
                        <li
                            v-for="item in group.items"
                            :key="item.key"
                            class="flex flex-col gap-2 py-2.5 not-last:border-b-[0.5px] not-last:border-edge-row"
                        >
                            <div class="flex items-center gap-3">
                                <div class="flex min-w-0 flex-1 flex-col">
                                    <span
                                        class="truncate text-[13px]/5 text-fg-primary"
                                        >{{ item.name }}</span
                                    >
                                    <span
                                        class="truncate text-[12px]/4 text-fg-muted"
                                        >{{
                                            [item.detail, since(item)]
                                                .filter(Boolean)
                                                .join(' · ')
                                        }}</span
                                    >
                                    <span
                                        v-if="item.kind === 'member'"
                                        class="mt-0.5 flex gap-1.5 text-[11.5px]/4"
                                    >
                                        <span
                                            :class="
                                                item.twoFactor
                                                    ? 'text-status-live'
                                                    : 'text-status-pending'
                                            "
                                            >{{
                                                item.twoFactor
                                                    ? $t('Two-factor on')
                                                    : $t('No two-factor')
                                            }}</span
                                        >
                                        <span
                                            v-if="item.sso"
                                            class="text-fg-tertiary"
                                            >· {{ $t('Single sign-on') }}</span
                                        >
                                    </span>
                                </div>
                                <FilterPills
                                    v-if="decisions[item.key]"
                                    v-model="decisions[item.key].decision"
                                    :options="keepOrRemove"
                                    :label="item.name"
                                />
                            </div>
                            <input
                                v-if="
                                    decisions[item.key]?.decision === 'remove'
                                "
                                v-model="decisions[item.key].note"
                                type="text"
                                maxlength="300"
                                :placeholder="
                                    $t('Why, for the record (optional)')
                                "
                                class="dash-field w-full text-[13px] text-fg-primary outline-none placeholder:text-fg-faint"
                            />
                        </li>
                    </ul>
                </section>
                <label class="flex flex-col gap-1.5">
                    <span class="text-[12px]/4 font-medium text-fg-muted">{{
                        $t('Note on the whole review (optional)')
                    }}</span>
                    <textarea
                        v-model="note"
                        rows="2"
                        maxlength="1000"
                        class="dash-field h-auto! min-h-[60px] w-full resize-none py-2 text-[13px]/5 text-fg-primary outline-none placeholder:text-fg-faint"
                    />
                </label>
            </div>

            <div class="flex items-center justify-between gap-3 px-6 py-4">
                <span class="text-[12.5px]/4 text-fg-muted">{{
                    toRemove === 0
                        ? $t('All kept')
                        : $t(':count to remove', { count: String(toRemove) })
                }}</span>
                <div class="flex gap-2">
                    <DashButton
                        :label="$t('Cancel')"
                        :disabled="saving"
                        @click="reviewing = false"
                    />
                    <DashButton
                        variant="primary"
                        :label="$t('Save review')"
                        :loading="saving"
                        :disabled="saving"
                        @click="saveReview"
                    />
                </div>
            </div>
        </DialogContent>
    </Dialog>

    <Dialog v-model:open="settingTargets">
        <DialogContent
            class="workspace-panel ds-modal gap-0 p-0 font-ui text-foreground sm:max-w-[440px]"
        >
            <form novalidate @submit.prevent="saveTargets">
                <div class="flex flex-col gap-1.5 px-6 pt-6 pb-5">
                    <DialogTitle
                        class="text-[16px]/6 font-medium tracking-[-0.01em]"
                    >
                        {{ $t('Fix targets') }}
                    </DialogTitle>
                    <DialogDescription class="text-[13px]/5 text-fg-tertiary">
                        {{
                            $t(
                                'How long your own policy gives a security fix. Fixes you’ve already made are measured against these too.',
                            )
                        }}
                    </DialogDescription>
                </div>
                <div class="flex flex-col gap-3 px-6 pb-6">
                    <div v-for="severity in SEVERITIES" :key="severity">
                        <div class="flex items-center justify-between gap-4">
                            <label
                                :for="`target-${severity}`"
                                class="text-[13px]/5 text-fg-secondary capitalize"
                                >{{ $t(severity) }}</label
                            >
                            <DashUnitField
                                :id="`target-${severity}`"
                                v-model.number="targetForm[severity]"
                                type="number"
                                min="1"
                                max="365"
                                inputmode="numeric"
                                :unit="$t('days')"
                                :aria-invalid="!!targetForm.errors[severity]"
                            />
                        </div>
                        <p
                            v-if="targetForm.errors[severity]"
                            role="alert"
                            class="mt-1 text-right text-[12px]/4 text-status-down"
                        >
                            {{ $t('Choose between 1 and 365 days.') }}
                        </p>
                    </div>
                </div>
                <div
                    class="flex justify-end gap-2 border-t-[0.5px] border-edge-row px-6 py-4"
                >
                    <DashButton
                        type="button"
                        :label="$t('Cancel')"
                        :disabled="targetForm.processing"
                        @click="settingTargets = false"
                    />
                    <DashButton
                        type="submit"
                        variant="primary"
                        :label="$t('Save targets')"
                        :loading="targetForm.processing"
                        :disabled="targetForm.processing"
                    />
                </div>
            </form>
        </DialogContent>
    </Dialog>
</template>
