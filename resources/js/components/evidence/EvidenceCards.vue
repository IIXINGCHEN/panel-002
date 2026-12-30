<script setup lang="ts">
import { trans } from 'laravel-vue-i18n';
import { computed } from 'vue';
import DashTray from '@/components/dash/DashTray.vue';
import GaugeDial from '@/components/dash/GaugeDial.vue';
import type { FilledIconName } from '@/components/icons/filledIcons';
import StatGrid from '@/components/summary/StatGrid.vue';
import type { Stat } from '@/components/summary/StatGrid.vue';
import { day } from './evidence';
import type { EvidenceSummary } from './evidence';

const { summary } = defineProps<{ summary: EvidenceSummary }>();

type Card = {
    key: string;
    icon: FilledIconName;
    title: string;
    meta?: string;
    dial: {
        of: number;
        total: number;
        label: string;
        tone: 'green' | 'sky' | 'amber';
    };
    stats: [Stat, Stat, Stat, Stat];
};

const cards = computed<Card[]>(() => {
    const { patches, access, backups } = summary;

    return [
        {
            key: 'patches',
            icon: 'update-fill',
            title: trans('Security fixes'),
            dial: {
                of: patches.fixed,
                total: patches.fixed + patches.open,
                label: trans('Fixed'),
                tone: 'sky',
            },
            stats: [
                { label: trans('Still open'), value: patches.open },
                {
                    label: trans('Past target'),
                    value: patches.overdue,
                    tone: patches.overdue > 0 ? 'text-status-down' : undefined,
                },
                {
                    label: trans('On target'),
                    value: patches.onTarget ?? '–',
                    unit: patches.onTarget === null ? undefined : '%',
                    title: trans('Fixes made within your targets'),
                },
                {
                    label: trans('Update runs'),
                    value: patches.updates.toLocaleString(),
                },
            ],
        },
        {
            key: 'access',
            icon: 'lock-fill',
            title: trans('Access'),
            meta: access.lastReview
                ? trans('reviewed :date', { date: day(access.lastReview.at) })
                : trans('not reviewed'),
            dial: {
                of: access.twoFactor,
                total: access.members,
                label: trans('Two-factor'),
                tone: access.twoFactor < access.members ? 'amber' : 'green',
            },
            stats: [
                { label: trans('Single sign-on'), value: access.sso },
                {
                    label: trans('Keys'),
                    value: access.keys,
                    title: trans('API and MCP keys'),
                },
                {
                    label: trans('SSH access'),
                    value: access.ssh,
                    title: trans('SSH access on machines'),
                },
                {
                    label: trans('Role changes'),
                    value: access.changes,
                },
            ],
        },
        {
            key: 'backups',
            icon: 'upload-fill',
            title: trans('Backups'),
            dial: {
                of: backups.covered,
                total: backups.machines,
                label: trans('Covered'),
                tone: 'green',
            },
            stats: [
                {
                    label: trans('Backups run'),
                    value: backups.runs.toLocaleString(),
                },
                {
                    label: trans('Failed'),
                    value: backups.failed,
                    tone: backups.failed > 0 ? 'text-status-down' : undefined,
                },
                { label: trans('Restores'), value: backups.restores },
                {
                    label: trans('Failed restores'),
                    value: backups.restoresFailed,
                    tone:
                        backups.restoresFailed > 0
                            ? 'text-status-down'
                            : undefined,
                },
            ],
        },
    ];
});
</script>

<template>
    <div class="grid grid-cols-1 gap-3 @3xl:grid-cols-3">
        <DashTray
            v-for="card in cards"
            :key="card.key"
            :icon="card.icon"
            :title="card.title"
            :meta="card.meta"
            panel-class="justify-center px-[18px] py-3.5"
        >
            <div class="flex items-center gap-[18px]">
                <GaugeDial
                    :size="112"
                    :value="
                        card.dial.total
                            ? (100 * card.dial.of) / card.dial.total
                            : 0
                    "
                    :readout="
                        $t(':covered of :total', {
                            covered: String(card.dial.of),
                            total: String(card.dial.total),
                        })
                    "
                    :label="card.dial.label"
                    :tone="card.dial.tone"
                />
                <StatGrid :stats="card.stats" />
            </div>
        </DashTray>
    </div>
</template>
