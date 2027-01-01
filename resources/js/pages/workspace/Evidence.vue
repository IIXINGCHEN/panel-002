<script setup lang="ts">
import { Head, router, useForm } from '@inertiajs/vue3';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref } from 'vue';
import DashButton from '@/components/dash/DashButton.vue';
import DashHeader from '@/components/dash/DashHeader.vue';
import DashRobot from '@/components/dash/DashRobot.vue';
import DashTray from '@/components/dash/DashTray.vue';
import TableFrame from '@/components/dash/TableFrame.vue';
import GuideButton from '@/components/docs/GuideButton.vue';
import ActivityTabs from '@/components/workspace/ActivityTabs.vue';
import EvidenceCards from '@/components/evidence/EvidenceCards.vue';
import EvidenceControls from '@/components/evidence/EvidenceControls.vue';
import EvidenceGaps from '@/components/evidence/EvidenceGaps.vue';
import { day, evidenceGaps } from '@/components/evidence/evidence';
import type {
    EvidenceControl,
    EvidenceSummary,
} from '@/components/evidence/evidence';
import { useDashboardDesign } from '@/composables/useDashboardDesign';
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
    controls: EvidenceControl[];
    summary: EvidenceSummary | null;
    access: AccessItem[];
    reviews: Review[];
}>();

const upgrade = useUpgradeLink();
const selfHosted = useSelfHosted();
const { isNew } = useDashboardDesign();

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

const range = computed(() =>
    trans(':from to :to', {
        from: day(props.from, 'UTC'),
        to: day(props.to, 'UTC'),
    }),
);

// Members who sign in with a password alone.
const unprotected = computed(
    () =>
        props.access.filter(
            (i) => i.kind === 'member' && !i.twoFactor && !i.sso,
        ).length,
);
const gaps = computed(() =>
    props.summary ? evidenceGaps(props.summary, unprotected.value) : [],
);
const frameworkName = computed(
    () =>
        props.frameworks.find((f) => f.value === props.framework)?.label ?? '',
);
const standing = computed(() => {
    const count = gaps.value.length;

    return count === 0
        ? trans('Nothing is missing. It’s ready to send.')
        : count === 1
          ? trans('1 thing to sort out before you send it.')
          : trans(':count things to sort out before you send it.', {
                count: String(count),
            });
});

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
        :crumbs="
            isNew
                ? [{ label: $t('Evidence') }]
                : [
                      { label: $t('Activity'), href: activityUrl },
                      { label: $t('Evidence') },
                  ]
        "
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

    <ActivityTabs v-if="!isNew" active="evidence" />

    <div class="@container flex min-w-0 flex-col gap-6 px-4 pt-6 pb-10 sm:px-5">
        <div
            class="flex min-w-0 flex-wrap items-center justify-between gap-x-10 gap-y-4"
        >
            <div class="flex min-w-0 items-center gap-3.5">
                <DashRobot :name="gaps.length ? 'helmet' : 'cap'" :size="52" />
                <div class="flex min-w-0 flex-col gap-1">
                    <h1
                        class="text-[20px]/7 font-medium tracking-[-0.015em] text-fg-primary"
                    >
                        {{ $t('Evidence for your audit') }}
                    </h1>
                    <p
                        class="text-[13px]/5 tracking-[-0.005em] text-pretty text-fg-tertiary"
                    >
                        {{
                            summary
                                ? $t('What ServerOS recorded, :range.', {
                                      range,
                                  })
                                : $t(
                                      'A pack for SOC 2 or ISO 27001, made from what ServerOS already records.',
                                  )
                        }}
                        {{ summary ? standing : '' }}
                    </p>
                </div>
            </div>
            <div
                v-if="summary"
                class="flex max-w-full min-w-0 flex-wrap items-center gap-2"
            >
                <FilterPills
                    v-model="framework"
                    :options="frameworkPills"
                    :label="$t('Framework')"
                    @update:model-value="choose"
                />
                <div class="max-w-full [scrollbar-width:none] overflow-x-auto">
                    <FilterPills
                        v-model="period"
                        :options="periods"
                        :label="$t('Period')"
                        @update:model-value="choose"
                    />
                </div>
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
            </div>
        </div>

        <DashTray
            v-if="!available"
            icon="lock-fill"
            :title="$t('Evidence')"
            panel-class="px-5 py-5"
        >
            <div class="flex flex-col items-start gap-3">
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
                <div class="flex flex-wrap items-center gap-2">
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
                    <GuideButton
                        to="/guides/evidence"
                        :label="$t('What’s a pack?')"
                    />
                </div>
            </div>
        </DashTray>

        <template v-else-if="summary">
            <EvidenceCards :summary="summary" />

            <EvidenceGaps
                v-if="gaps.length"
                :gaps="gaps"
                :summary="summary"
                :unprotected="unprotected"
                :to-review="access.length"
                @review="startReview"
            />

            <EvidenceControls
                :controls="controls"
                :summary="summary"
                :gaps="gaps"
                :unprotected="unprotected"
                :framework="frameworkName"
            />

            <DashTray
                v-if="summary.patches.severities.length"
                icon="update-fill"
                :title="$t('How fast security fixes went on')"
                guide="/guides/evidence#see-how-fast-security-fixes-went-on"
                :guide-label="$t('What do these mean?')"
                wrap
            >
                <template #actions>
                    <DashButton
                        size="sm"
                        :label="$t('Change targets')"
                        @click="editTargets"
                    />
                </template>
                <TableFrame>
                    <table class="w-full min-w-[560px] text-[13px]/5">
                        <thead>
                            <tr class="h-9 text-[12px]/4 text-fg-muted">
                                <th class="px-4 text-left font-normal">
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
                                    class="px-4 text-right font-normal"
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
                </TableFrame>
            </DashTray>

            <DashTray
                v-if="reviews.length"
                icon="user-fill"
                :title="$t('Access reviews')"
                guide="/guides/evidence#review-who-has-access"
                :guide-label="$t('What’s a review?')"
            >
                <template #actions>
                    <DashButton
                        size="sm"
                        :label="$t('Start a review')"
                        @click="startReview"
                    />
                </template>
                <ol>
                    <li
                        v-for="review in reviews"
                        :key="review.id"
                        class="flex flex-wrap items-baseline gap-x-3 gap-y-0.5 px-4 py-3 text-[13px]/5 not-last:border-b-[0.5px] not-last:border-edge-row"
                    >
                        <span
                            class="w-28 shrink-0 text-fg-muted tabular-nums"
                            >{{ day(review.at) }}</span
                        >
                        <span class="text-fg-secondary">{{ review.by }}</span>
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
            </DashTray>

            <DashTray
                icon="zip-fill"
                :title="$t('In the pack')"
                guide="/guides/evidence#whats-in-the-pack"
                :guide-label="$t('What’s in each file?')"
                :meta="
                    $t(':count files', {
                        count: String(Object.keys(FILES).length),
                    })
                "
            >
                <ol class="grid grid-cols-1 @3xl:grid-cols-2">
                    <li
                        v-for="(text, file) in FILES"
                        :key="file"
                        class="flex flex-col gap-0.5 border-edge-row px-4 py-3 not-last:border-b-[0.5px] @3xl:odd:border-r-[0.5px] @3xl:nth-last-2:border-b-0"
                    >
                        <span
                            class="font-ui-mono text-[12px]/[18px] text-fg-primary"
                            >{{ file }}</span
                        >
                        <span
                            class="text-[12.5px]/[18px] text-pretty text-fg-tertiary"
                            >{{ $t(text) }}</span
                        >
                    </li>
                </ol>
            </DashTray>

            <p class="text-[12px]/[18px] text-fg-muted">
                {{
                    $t(
                        'The pack is evidence for your auditor to read. It doesn’t certify anything on its own.',
                    )
                }}
            </p>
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
