<script setup lang="ts">
import { CircleCheck, TriangleAlert } from '@lucide/vue';
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import { day } from './evidence';
import type { EvidenceControl, EvidenceGap, EvidenceSummary } from './evidence';

const { controls, summary, gaps, unprotected, framework } = defineProps<{
    controls: EvidenceControl[];
    summary: EvidenceSummary;
    gaps: EvidenceGap[];
    unprotected: number;
    framework: string;
}>();

type Finding = { text: string; gaps: EvidenceGap[] };

// What the record holds for each control, in a line. Not a judgement that the control is met.
const findings = computed<Record<string, Finding>>(() => {
    const { patches, access, changes, backups } = summary;
    const people: Finding = {
        text:
            access.members === 1
                ? trans('1 member and their role')
                : trans(':count members and their roles', {
                      count: String(access.members),
                  }),
        gaps: [],
    };
    const signIns: Finding = {
        text:
            unprotected === 0
                ? trans('Everyone uses two-factor or single sign-on')
                : trans(':count without two-factor', {
                      count: String(unprotected),
                  }),
        gaps: ['twoFactor'],
    };
    const review: Finding = {
        text: access.lastReview
            ? trans('Reviewed :date by :name', {
                  date: day(access.lastReview.at),
                  name: access.lastReview.by,
              })
            : trans('No review yet'),
        gaps: ['review'],
    };
    const patching: Finding = {
        text: trans(':fixed fixed, :open open, :overdue past target', {
            fixed: String(patches.fixed),
            open: String(patches.open),
            overdue: String(patches.overdue),
        }),
        gaps: ['overdue'],
    };
    const recorded: Finding = {
        text:
            changes.total === 1
                ? trans('1 change recorded')
                : trans(':count changes recorded', {
                      count: changes.total.toLocaleString(),
                  }),
        gaps: [],
    };
    const covered: Finding = {
        text: trans(':covered of :machines machines backed up', {
            covered: String(backups.covered),
            machines: String(backups.machines),
        }),
        gaps: ['backups'],
    };

    return {
        'CC6.1': signIns,
        'CC6.2': {
            text:
                access.changes === 1
                    ? trans('1 change to who has access')
                    : trans(':count changes to who has access', {
                          count: String(access.changes),
                      }),
            gaps: [],
        },
        'CC6.3': review,
        'CC7.1': patching,
        'CC8.1': recorded,
        'A1.2': covered,
        'A1.3': {
            text:
                backups.restores === 1
                    ? trans('1 restore')
                    : backups.restores === 0
                      ? trans('No restores yet')
                      : trans(':count restores', {
                            count: String(backups.restores),
                        }),
            gaps: ['restores'],
        },
        'A.5.15': people,
        'A.5.18': review,
        'A.8.2': people,
        'A.8.5': signIns,
        'A.8.8': patching,
        'A.8.13': covered,
        'A.8.15': recorded,
        'A.8.32': recorded,
    };
});

const rows = computed(() =>
    controls.map((control) => {
        const finding = findings.value[control.id];

        return {
            ...control,
            text: finding?.text ?? '',
            gap: finding?.gaps.some((gap) => gaps.includes(gap)) ?? false,
        };
    }),
);

const grid =
    'grid grid-cols-[72px_minmax(0,1.1fr)_minmax(0,1fr)_minmax(0,1.1fr)] items-center gap-x-4 px-4 @max-3xl:grid-cols-[56px_minmax(0,1fr)] @max-3xl:gap-y-1';
</script>

<template>
    <DashTray
        icon="table-fill"
        :title="$t(':framework controls', { framework })"
        :meta="$t('and what your record shows for each')"
    >
        <div
            role="table"
            :aria-label="$t(':framework controls', { framework })"
        >
            <div
                role="row"
                :class="grid"
                class="h-9 border-b-[0.5px] border-edge-row text-[12px]/4 text-fg-muted @max-3xl:hidden!"
            >
                <span role="columnheader">{{ $t('Control') }}</span>
                <span role="columnheader">{{ $t('What it’s about') }}</span>
                <span role="columnheader">{{ $t('Your record') }}</span>
                <span role="columnheader">{{ $t('Files') }}</span>
            </div>
            <div
                v-for="row in rows"
                :key="row.id"
                role="row"
                :class="grid"
                class="min-h-12 border-edge-row py-2.5 not-last:border-b-[0.5px]"
                :title="$t(row.shows)"
            >
                <span
                    role="cell"
                    class="font-ui-mono text-[12px]/5 text-fg-tertiary"
                    >{{ row.id }}</span
                >
                <span
                    role="cell"
                    class="text-[13px]/5 font-medium tracking-[-0.005em] text-fg-primary"
                    >{{ $t(row.name) }}</span
                >
                <span
                    role="cell"
                    class="flex min-w-0 items-center gap-1.5 text-[13px]/5 text-fg-secondary @max-3xl:col-start-2"
                >
                    <component
                        :is="row.gap ? TriangleAlert : CircleCheck"
                        class="size-3.5 shrink-0"
                        :class="
                            row.gap ? 'text-status-pending' : 'text-status-live'
                        "
                        :stroke-width="2.3"
                        aria-hidden="true"
                    />
                    <span class="min-w-0">{{ row.text }}</span>
                </span>
                <span
                    role="cell"
                    class="font-ui-mono text-[12px]/5 text-fg-muted @max-3xl:col-start-2"
                    >{{ row.files.join(', ') }}</span
                >
            </div>
        </div>
    </DashTray>
</template>
